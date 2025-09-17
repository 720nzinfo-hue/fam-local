<?php
if (!defined('ABSPATH')) exit;

/**
 * jobs.php (lossless-optimized + smart dedupe/merge)
 * - After each source writes a lead, we consolidate duplicates:
 *   same website host OR same company_name (case-insensitive) -> keep the most complete one.
 * - Field-safe: only writes columns that exist in fam_leads.
 * - Email/phone quality ranking to pick the best.
 */

/* =============================== Common helpers =============================== */

if (!function_exists('fam_jobs_normalize_error')) {
    function fam_jobs_normalize_error($e, $limit = 1000) {
        if (is_wp_error($e)) {
            $e = $e->get_error_code() . ': ' . $e->get_error_message();
        } elseif ($e instanceof Throwable) {
            $e = $e->getMessage();
        } elseif (is_array($e) || is_object($e)) {
            $e = wp_json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $e = (string)$e;
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($e, 'UTF-8') > $limit) $e = mb_substr($e, 0, $limit, 'UTF-8');
        } else {
            if (strlen($e) > $limit) $e = substr($e, 0, $limit);
        }
        return sanitize_text_field($e);
    }
}

/* Back-compat thin wrappers (no-op for external callers) */
if (!function_exists('fam_enqueue_job')) {
    function fam_enqueue_job($type, $payload = array(), $priority = 0, $max_retries = null, $timeout_sec = null) {
        global $wpdb;
        $table = $wpdb->prefix . 'fam_jobs';
        if (!is_array($payload)) $payload = array();
        $data = array(
            'job_type'    => sanitize_text_field($type),
            'payload'     => wp_json_encode($payload),
            'status'      => 'queued',
            'priority'    => (int)$priority,
            'attempts'    => 0,
            'max_retries' => isset($max_retries) ? (int)$max_retries : null,
            'timeout_sec' => isset($timeout_sec) ? (int)$timeout_sec : null,
            'created_at'  => current_time('mysql', 1),
            'updated_at'  => current_time('mysql', 1),
        );
        $ok = $wpdb->insert($table, $data);
        return $ok ? (int)$wpdb->insert_id : false;
    }
}
if (!function_exists('fam_take_next_job')) {
    function fam_take_next_job($types = array(), $maxRetries = 3) {
        if (class_exists('FAM_Leads_Jobs')) {
            \FAM_Leads_Jobs::run_worker_once(1);
        }
        return null;
    }
}
if (!function_exists('fam_complete_job')) {
    function fam_complete_job($id, $note = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'fam_jobs';
        $wpdb->update($table, array(
            'status'      => 'succeeded',
            'last_error'  => fam_jobs_normalize_error($note, 300),
            'lease_owner' => NULL,
            'lease_until' => NULL,
            'finished_at' => current_time('mysql', 1),
            'updated_at'  => current_time('mysql', 1),
        ), array('id' => (int)$id));
        return true;
    }
}
if (!function_exists('fam_fail_job')) {
    function fam_fail_job($id, $error) {
        global $wpdb;
        $table = $wpdb->prefix . 'fam_jobs';
        $row = $wpdb->get_row($wpdb->prepare("SELECT attempts, max_retries FROM $table WHERE id=%d", $id));
        $attempts = $row ? (int)$row->attempts + 1 : 1;
        $maxr     = ($row && $row->max_retries !== NULL) ? (int)$row->max_retries : 4;

        if (class_exists('FAM_Leads_Jobs')) {
            $delay = \FAM_Leads_Jobs::backoff(max(0,$attempts-1));
            $not_before = gmdate('Y-m-d H:i:s', time() + $delay);
        } else {
            $not_before = gmdate('Y-m-d H:i:s', time() + 60);
        }
        $status = $attempts <= $maxr ? 'queued' : 'failed';
        $wpdb->update($table, array(
            'status'      => $status,
            'attempts'    => $attempts,
            'lease_owner' => NULL,
            'lease_until' => ($status==='queued' ? $not_before : NULL),
            'last_error'  => fam_jobs_normalize_error($error, 1000),
            'finished_at' => ($status==='failed' ? current_time('mysql', 1) : NULL),
            'updated_at'  => current_time('mysql', 1),
        ), array('id' => (int)$id));
        return true;
    }
}
if (!function_exists('fam_mark_done')) {
    function fam_mark_done($id, $note = '') { return fam_complete_job($id, $note); }
}

/* =============================== Dedupe/merge helpers =============================== */

/** 是否删除被合并的重复行（如不想删，改成 false） */
if (!defined('FAM_DEDUPE_DELETE')) define('FAM_DEDUPE_DELETE', true);

/** 读取 fam_leads 列 */
if (!function_exists('fam__leads_cols')) {
    function fam__leads_cols() {
        global $wpdb;
        static $cols = null;
        if ($cols !== null) return $cols;
        $table = $wpdb->prefix.'fam_leads';
        $cols = array_fill_keys($wpdb->get_col("SHOW COLUMNS FROM `$table`", 0) ?: array(), true);
        return $cols;
    }
}
/** 过滤仅保留 fam_leads 存在的列 */
if (!function_exists('fam__leads_filter')) {
    function fam__leads_filter($arr) {
        $cols = fam__leads_cols(); $out = array();
        foreach ((array)$arr as $k=>$v) if (isset($cols[$k])) $out[$k] = $v;
        return $out;
    }
}
/** 规范化 host */
if (!function_exists('fam__bare_host')) {
    function fam__bare_host($url) {
        $h = parse_url((string)$url, PHP_URL_HOST);
        if (!$h) return '';
        return strtolower(preg_replace('/^www\./i','', $h));
    }
}
/** 规范化电话 */
if (!function_exists('fam__norm_phone')) {
    function fam__norm_phone($p){ $d=preg_replace('/\D+/','',(string)$p); return $d?:''; }
}
/** 公共邮箱域判断 */
if (!function_exists('fam__is_public_domain')) {
    function fam__is_public_domain($email) {
        $domain = strtolower(substr((string)$email, (int)strpos((string)$email,'@')+1));
        if ($domain === '') return true;
        $pub = array('gmail.com','yahoo.com','hotmail.com','outlook.com','live.com','icloud.com','aol.com','qq.com','163.com','proton.me');
        return in_array($domain, $pub, true);
    }
}
/** 评分：信息越全越高；公司域邮箱>公共域；电话位数越多越好 */
if (!function_exists('fam__lead_score')) {
    function fam__lead_score($r) {
        $s = 0.0;
        $em = isset($r->email) ? trim((string)$r->email) : '';
        if ($em && is_email($em)) $s += (fam__is_public_domain($em) ? 2.0 : 4.0);
        $ph = isset($r->phone) ? (string)$r->phone : '';
        if ($ph) $s += min(3.0, strlen(fam__norm_phone($ph)) * 0.2);
        if (!empty($r->website))      $s += 1.5;
        if (!empty($r->company_name)) $s += 1.0;
        if (!empty($r->contact_name)) $s += 0.6;
        if (!empty($r->country))      $s += 0.4;
        if (!empty($r->industry))     $s += 0.3;
        if (!empty($r->notes))        $s += 0.2;
        return $s;
    }
}
/** 从候选中选“最佳”行（分数最高，分数相同时 id 最小） */
if (!function_exists('fam__pick_best_row')) {
    function fam__pick_best_row($rows) {
        $best = null; $bestScore = -1;
        foreach ($rows as $r) {
            $sc = fam__lead_score($r);
            if ($sc > $bestScore || ($sc==$bestScore && (int)$r->id < (int)($best->id ?? PHP_INT_MAX))) {
                $best = $r; $bestScore = $sc;
            }
        }
        return $best;
    }
}
/** 合并字段：只补空不覆盖；邮箱/电话挑更优；notes 合并去重 */
if (!function_exists('fam__merge_values')) {
    function fam__merge_values($base, $cand) {
        $res = (array)$base;

        // email：优先公司域；否则保留现有，若为空再用候选
        $be = trim((string)($res['email'] ?? ''));
        $ce = trim((string)($cand['email'] ?? ''));
        if ($ce && is_email($ce)) {
            if (!$be) $res['email'] = $ce;
            else if (is_email($be) && fam__is_public_domain($be) && !fam__is_public_domain($ce)) $res['email'] = $ce;
        }

        // phone：位数更多者胜
        $bp = trim((string)($res['phone'] ?? ''));
        $cp = trim((string)($cand['phone'] ?? ''));
        if ($cp) {
            $bn = strlen(fam__norm_phone($bp)); $cn = strlen(fam__norm_phone($cp));
            if (!$bp || $cn > $bn) $res['phone'] = $cp;
        }

        // 其它字段“补空不覆盖”
        foreach (array('company_name','contact_name','website','country','industry','source','source_url') as $k) {
            if (empty($res[$k]) && !empty($cand[$k])) $res[$k] = $cand[$k];
        }

        // notes 合并
        $bn = trim((string)($res['notes'] ?? ''));
        $cn = trim((string)($cand['notes'] ?? ''));
        if ($cn) {
            if (!$bn) $res['notes'] = $cn;
            elseif (stripos($bn, $cn) === false) $res['notes'] = $bn.' | '.$cn;
        }

        // phone_norm
        if (isset(fam__leads_cols()['phone_norm'])) {
            $res['phone_norm'] = fam__norm_phone($res['phone'] ?? '');
        }
        return $res;
    }
}
/**
 * 归并重复：同一官网域 或 同一公司名（忽略大小写）。
 * - 选一条“最佳”作为保留行，其他的字段补齐到保留行后删除（或仅更新为保留行，不删）
 */
if (!function_exists('fam_leads_consolidate_duplicates')) {
    function fam_leads_consolidate_duplicates($company='', $website='') {
        global $wpdb;
        $table = $wpdb->prefix.'fam_leads';
        $cols  = fam__leads_cols();

        $host = $website ? fam__bare_host($website) : '';
        $cand = array();

        // 同域名候选
        if ($host) {
            $cand = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM `$table`
                 WHERE REPLACE(REPLACE(REPLACE(LOWER(IFNULL(website,'')),'https://',''),'http://',''),'www.','')=%s",
                 $host
            ));
        }

        // 同公司候选（忽略大小写）
        if (!$cand && $company) {
            $cand = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM `$table` WHERE LOWER(company_name)=LOWER(%s)",
                $company
            ));
        }

        if (!$cand || count($cand) <= 1) return; // 无需合并

        $best = fam__pick_best_row($cand);
        if (!$best) return;

        $bestArr = (array)$best;
        foreach ($cand as $r) {
            if ((int)$r->id === (int)$best->id) continue;

            $upd = fam__merge_values($bestArr, array(
                'company_name'=>$r->company_name,
                'contact_name'=>$r->contact_name,
                'email'       =>$r->email,
                'phone'       =>$r->phone,
                'website'     =>$r->website,
                'country'     =>$r->country,
                'industry'    =>$r->industry,
                'notes'       =>$r->notes,
                'source'      =>$r->source,
                'source_url'  =>$r->source_url,
            ));
            $bestArr = $upd; // 逐个累加

            // 删除或保留重复行
            if (FAM_DEDUPE_DELETE) {
                $wpdb->delete($table, array('id'=>(int)$r->id));
            }
        }

        // 写回保留行（只写存在的列）
        $upd = fam__leads_filter($bestArr);
        unset($upd['id']); // 避免修改主键
        $wpdb->update($table, $upd, array('id'=>(int)$best->id));
    }
}

/* =============================== Worker =============================== */

if (!class_exists('FAM_Leads_Jobs')):
class FAM_Leads_Jobs {

    protected static function table() { global $wpdb; return $wpdb->prefix . 'fam_jobs'; }
    public static function cfg() {
        return array(
            'concurrency' => (int) get_option('fam_leads_concurrency', 3),
            'lease_sec'   => (int) get_option('fam_leads_lease_seconds', 90),
            'max_retries' => (int) get_option('fam_leads_max_retries', 4),
            'timeout_sec' => (int) get_option('fam_leads_timeout_default', 60),
            'batch_size'  => (int) get_option('fam_leads_batch_size', 5),
        );
    }
    public static function backoff($attempt) {
        $seq = array(30,120,300,600,900,1800);
        return $seq[min($attempt, count($seq)-1)];
    }
    protected static function owner() {
        $h = function_exists('gethostname') ? gethostname() : php_uname('n');
        $p = function_exists('getmypid') ? getmypid() : mt_rand(1000,9999);
        return $h.':'.$p;
    }

    /** 续租 */
    public static function renew_lease($id) {
        global $wpdb;
        $lease = (int) self::cfg()['lease_sec'];
        $until = gmdate('Y-m-d H:i:s', time()+$lease);
        $wpdb->update(self::table(), array('lease_until'=>$until, 'updated_at'=>gmdate('Y-m-d H:i:s')), array('id'=>$id));
    }

    protected static function atomic_claim_id($id, $owner, $lease_until) {
        global $wpdb; $table = self::table();
        $sql = $wpdb->prepare(
            "UPDATE $table SET status='running', lease_owner=%s, lease_until=%s, started_at=IFNULL(started_at, UTC_TIMESTAMP()), updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND status='queued' AND (lease_until IS NULL OR lease_until<UTC_TIMESTAMP())",
            $owner, gmdate('Y-m-d H:i:s', $lease_until), $id
        );
        $wpdb->query($sql);
        if ($wpdb->rows_affected === 1) {
            return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", $id), ARRAY_A);
        }
        return null;
    }
    protected static function select_candidates($limit=10) {
        global $wpdb; $table = self::table();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table
             WHERE status='queued' AND (lease_until IS NULL OR lease_until<UTC_TIMESTAMP())
             ORDER BY priority DESC, id ASC
             LIMIT %d", $limit*6
        ), ARRAY_A);
    }
    protected static function running_counts() {
        global $wpdb; $table = self::table();
        $rows = $wpdb->get_results("SELECT job_type, COUNT(*) c FROM $table WHERE status='running' AND lease_until>UTC_TIMESTAMP() GROUP BY job_type", ARRAY_A);
        $out = array('total'=>0); foreach ($rows as $r){ $out['total']+=(int)$r['c']; $out[$r['job_type']] = (int)$r['c']; }
        return $out;
    }

    /** =================== 核心：处理一个 Job（含去重合并） =================== */
    protected static function process_job($job) {
        $payload = json_decode((string)$job['payload'], true);
        if (!is_array($payload)) $payload = array();
        $type = $job['job_type'];

        // 外部钩子优先
        try {
            $handled = apply_filters('fam_leads/job/handle', null, $job, $payload);
        } catch (Throwable $e) {
            return array('ok'=>false, 'error'=>fam_jobs_normalize_error($e), 'soft'=>false);
        }
        if ($handled === true) return array('ok'=>true);
        if (is_wp_error($handled)) return array('ok'=>false, 'error'=>$handled->get_error_message(), 'soft'=>false);

        try {
            // ---------- Google Maps / Serp ----------
            if ($type === 'serp_search' || $type === 'gmap_search') {
                if (!function_exists('fam_run_serp_job')) return array('ok'=>false, 'error'=>'serp module missing', 'soft'=>false);
                if ($type === 'gmap_search' && empty($payload['maps_first'])) $payload['maps_first'] = 1;
                fam_run_serp_job($payload);

                // 关键：按“公司/官网”做一次去重合并（粗粒度，基于关键字段）
                $company = $payload['company'] ?? ($payload['keyword'] ?? '');
                $website = $payload['website'] ?? '';
                fam_leads_consolidate_duplicates($company, $website);
                return array('ok'=>true);
            }

            // ---------- Crawl site ----------
            if ($type === 'crawl_site' && !empty($payload['url'])) {
                if (!function_exists('fam_leads_extract_emails_from_site')) return array('ok'=>false,'error'=>'crawler missing','soft'=>false);
                $ret = fam_leads_extract_emails_from_site($payload['url'], array(
                    'persist'   => true,
                    'job_id'    => (int)$job['id'],
                    'country'   => $payload['country'] ?? '',
                    'industry'  => $payload['industry'] ?? '',
                    'keyword'   => $payload['keyword'] ?? '',
                ));
                if (is_array($ret['emails'] ?? null)) {
                    $ret['emails'] = array_values(array_unique(array_filter($ret['emails'], 'is_email')));
                }
                // 去重合并（以官网为锚点）
                fam_leads_consolidate_duplicates('', $payload['url']);
                return array('ok'=>true);
            }

            // ---------- Facebook ----------
            if ($type === 'fb_search' && !empty($payload['keyword'])) {
                if (!function_exists('fam_fb_search_pages')) return array('ok'=>false,'error'=>'fb module missing','soft'=>false);
                $pages = fam_fb_search_pages($payload['keyword'], 40);
                foreach ($pages as $p) {
                    $company = sanitize_text_field((string)($p['name'] ?? ''));
                    $website = esc_url_raw((string)($p['website'] ?? ''));
                    $phone   = sanitize_text_field((string)($p['phone'] ?? ''));
                    $emails  = array();
                    if (!empty($p['emails']) && is_array($p['emails'])) {
                        foreach ($p['emails'] as $em) if (is_email($em)) $emails[] = $em;
                    }
                    $emails = array_values(array_unique($emails));

                    // 落库（多邮箱分别 upsert）
                    if ($emails) {
                        foreach ($emails as $em) {
                            fam_upsert_lead_merge(array(
                                'company_name'=>$company,
                                'website'     =>$website,
                                'phone'       =>$phone,
                                'email'       =>$em,
                                'country'     =>$payload['country'] ?? '',
                                'industry'    =>$payload['industry'] ?? '',
                                'notes'       =>'FB: '.$payload['keyword'],
                                'source'      =>'facebook',
                                'source_url'  =>esc_url_raw((string)($p['link'] ?? '')),
                            ));
                        }
                    } else {
                        fam_upsert_lead_merge(array(
                            'company_name'=>$company,
                            'website'     =>$website,
                            'phone'       =>$phone,
                            'email'       =>'',
                            'country'     =>$payload['country'] ?? '',
                            'industry'    =>$payload['industry'] ?? '',
                            'notes'       =>'FB: '.$payload['keyword'],
                            'source'      =>'facebook',
                            'source_url'  =>esc_url_raw((string)($p['link'] ?? '')),
                        ));
                    }

                    // 每条写入后立即合并去重（以官网优先，其次公司）
                    fam_leads_consolidate_duplicates($company, $website);
                }
                return array('ok'=>true);
            }

            return array('ok'=>false, 'error'=>'Unknown job type: '.$type, 'soft'=>false);

        } catch (Throwable $e) {
            $msg = (function_exists('fam_safe_text') ? fam_safe_text($e->getMessage()) : (string)$e->getMessage());
            return array('ok'=>false, 'error'=>$msg, 'soft'=>true);
        }
    }

    /* =================== run_worker_once（保持与你现用一致的单次调度） =================== */
    public static function run_worker_once($batch = null) {
        global $wpdb;
        $cfg = self::cfg();
        $lease = (int)$cfg['lease_sec'];
        $now = time();
        $batch = $batch ? (int)$batch : (int)$cfg['batch_size'];
        if ($batch < 1) $batch = 1;

        $running = self::running_counts();
        $global_avail = max(0, (int)$cfg['concurrency'] - (int)$running['total']);
        $take = min($batch, $global_avail);
        if ($take <= 0) return;

        $owner = self::owner();
        $lease_until_ts = $now + $lease;

        $claimed = array();
        $cands = self::select_candidates($take);
        foreach ($cands as $row) {
            if (count($claimed) >= $take) break;
            $got = self::atomic_claim_id((int)$row['id'], $owner, $lease_until_ts);
            if ($got) $claimed[] = $got;
        }

        foreach ($claimed as $job) {
            $jid = (int)$job['id'];
            try {
                $res = self::process_job($job);
            } catch (Throwable $e) {
                $res = array('ok'=>false,'error'=>fam_jobs_normalize_error($e),'soft'=>false);
            }
            if (!empty($res['ok'])) {
                // 成功
                $wpdb->update(self::table(), array(
                    'status'      => 'succeeded',
                    'lease_owner' => NULL,
                    'lease_until' => NULL,
                    'finished_at' => gmdate('Y-m-d H:i:s'),
                    'updated_at'  => gmdate('Y-m-d H:i:s'),
                    'last_error'  => ''
                ), array('id'=>$jid));
            } else {
                // 失败或软失败（回队列并退避）
                $soft = !empty($res['soft']);
                $err  = isset($res['error']) ? $res['error'] : 'unknown';
                $attempts = (int)$job['attempts'] + 1;
                $maxr = (int)($job['max_retries'] ?? $cfg['max_retries']);

                if ($soft || $attempts <= $maxr) {
                    $delay = self::backoff($attempts-1);
                    $not_before = gmdate('Y-m-d H:i:s', time() + $delay);
                    $wpdb->update(self::table(), array(
                        'status'      => 'queued',
                        'lease_owner' => NULL,
                        'lease_until' => $not_before,
                        'attempts'    => $attempts,
                        'last_error'  => fam_jobs_normalize_error($err, 1000),
                        'updated_at'  => gmdate('Y-m-d H:i:s'),
                    ), array('id'=>$jid));
                } else {
                    $wpdb->update(self::table(), array(
                        'status'      => 'failed',
                        'lease_owner' => NULL,
                        'lease_until' => NULL,
                        'attempts'    => $attempts,
                        'last_error'  => '[exhausted] '.fam_jobs_normalize_error($err,1000),
                        'finished_at' => gmdate('Y-m-d H:i:s'),
                        'updated_at'  => gmdate('Y-m-d H:i:s'),
                    ), array('id'=>$jid));
                }
            }
        }
    }
}
endif;
