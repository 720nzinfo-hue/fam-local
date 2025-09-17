<?php
if (!defined('ABSPATH')) exit;

/**
 * connectors.php (lossless-optimized, final)
 * - 入参统一转字符串；resolve_relative 修复 '+' → '.'。
 * - 强化去重顺序：email → 域名 → 规范化电话(phone_norm/表达式) → 公司key(company_key)+国家兜底。
 * - persist=true 时同步 UPSERT 到 fam_leads（选最佳邮箱）。
 * - 仅在 fam_leads 存在相应列时写入（自动探测列），无侵入。
 */

/* --------------------------- Safe helpers --------------------------- */
if (!function_exists('fam_str')) {
  function fam_str($v) {
    if (is_array($v) || is_object($v)) {
      $v = wp_json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return (string)$v;
  }
}
if (!function_exists('fam_safe_text')) {
  function fam_safe_text($v) {
    return sanitize_text_field(fam_str($v));
  }
}

/** =====================================================================
 * 基础：HTTP 抓取
 * ===================================================================== */
if (!function_exists('fam_fetch_url')) {
  function fam_fetch_url($url, $timeout=25, $max_bytes=800000) {
    $url = esc_url_raw(fam_str($url));
    $args = [
      'timeout'     => (int)$timeout,
      'redirection' => 7,
      'headers'     => [
        'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 FAM-Leads/1.1',
        'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language' => 'en-US,en;q=0.8,zh-CN;q=0.7'
      ]
    ];
    $res = wp_remote_get($url, $args);
    if (is_wp_error($res)) throw new Exception('HTTP error: ' . $res->get_error_message());
    $code = wp_remote_retrieve_response_code($res);
    $body = (string) wp_remote_retrieve_body($res);
    if ($code !== 200) throw new Exception('HTTP status ' . $code);
    if (strlen($body) > $max_bytes) $body = substr($body, 0, $max_bytes);
    return $body;
  }
}

/** 取裸域名（去 www.） */
if (!function_exists('fam_bare_host')) {
  function fam_bare_host($url) {
    $p = wp_parse_url(fam_str($url));
    if (empty($p['host'])) return '';
    return strtolower(preg_replace('/^www\./i', '', $p['host']));
  }
}

/** 拼接相对链接 */
if (!function_exists('fam_url_join')) {
  function fam_url_join($base, $rel) {
    $base = fam_str($base); $rel = fam_str($rel);
    if ($rel === '') return $base;
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $bp = wp_parse_url($base);
    if (!$bp || empty($bp['scheme']) || empty($bp['host'])) return $rel;
    $root = $bp['scheme'] . '://' . $bp['host'] . (empty($bp['port']) ? '' : (':'.$bp['port']));
    if (substr($rel, 0, 1) === '/') return $root . $rel;
    $path = isset($bp['path']) ? $bp['path'] : '/';
    $path = preg_replace('#/[^/]*$#', '/', $path);
    return $root . $path . $rel;
  }
}

/** 猜测常见联系页 */
if (!function_exists('fam_discover_contact_pages')) {
  function fam_discover_contact_pages($base) {
    $base = fam_str($base);
    $urls = [];
    $candidates = ['/contact','/contact-us','/contacts','/about','/about-us','/support','/customer-service'];
    foreach ($candidates as $c) $urls[] = fam_url_join($base, $c);

    try {
      $html = fam_fetch_url($base);
      if ($html && preg_match_all('#<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $a) {
          $href = trim(fam_str($a[1]));
          $txt  = strtolower(strip_tags($a[2]));
          if (!$href) continue;
          if (preg_match('#contact|contact-us|contacts|about|support|get in touch#i', $href.' '.$txt)) {
            $urls[] = fam_url_join($base, $href);
          }
        }
      }
    } catch (Exception $e) { /* 忽略 */ }

    return array_values(array_unique($urls));
  }
}

/** =====================================================================
 * 抽取：邮箱 / 电话 / 联系人
 * ===================================================================== */
if (!function_exists('fam_extract_emails_from_html')) {
  function fam_extract_emails_from_html($html) {
    $html = fam_str($html);
    $out = [];

    if (preg_match_all('#mailto:([a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,})#i', $html, $m1)) {
      foreach ($m1[1] as $em) {
        $em = sanitize_email(fam_str($em));
        if ($em) $out[] = $em;
      }
    }
    $norm = preg_replace(['/\[at\]|\(at\)|\{at\}/i','/\[dot\]|\(dot\)|\{dot\}/i'], ['@','.'], $html);
    if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $norm, $m2)) {
      foreach ($m2[0] as $em) {
        $em = sanitize_email(fam_str($em));
        if ($em) $out[] = $em;
      }
    }
    if (preg_match_all('/data-cfemail="([0-9a-fA-F]+)"/', $html, $m3)) {
      foreach ($m3[1] as $hex) {
        $hex = fam_str($hex);
        $key = hexdec(substr($hex, 0, 2));
        $dec = '';
        for ($i = 2; $i < strlen($hex); $i += 2) $dec .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
        $em = sanitize_email($dec);
        if ($em) $out[] = $em;
      }
    }
    if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $html, $m4)) {
      foreach ($m4[0] as $em) {
        $em = sanitize_email(fam_str($em));
        if ($em) $out[] = $em;
      }
    }

    $out = array_values(array_unique(array_filter($out)));
    $out = array_values(array_filter($out, function($em){ return (bool) filter_var($em, FILTER_VALIDATE_EMAIL); }));
    return $out;
  }
}

if (!function_exists('fam_extract_phones_from_html')) {
  function fam_extract_phones_from_html($html) {
    $html = fam_str($html);
    $out = [];
    if (preg_match_all('/tel:([\\+0-9][0-9\\-\\s\\(\\)]{6,}[0-9])/', $html, $m1)) {
      foreach ($m1[1] as $p) {
        $p = preg_replace('/\\s+/', ' ', trim(fam_str($p)));
        if (!in_array($p, $out, true)) $out[] = $p;
      }
    }
    if (preg_match_all('/\\+?\\s*\\d[\\d\\-\\s\\(\\)]{6,}\\d/', $html, $m2)) {
      foreach ($m2[0] as $p) {
        $p = preg_replace('/[^\\d\\+\\-\\(\\)\\s]/', '', fam_str($p));
        $p = preg_replace('/\\s+/', ' ', trim($p));
        $digits = preg_replace('/\\D+/', '', $p);
        if (strlen($digits) < 7) continue;
        if (!in_array($p, $out, true)) $out[] = $p;
      }
    }
    return array_slice($out, 0, 2);
  }
}

if (!function_exists('fam_extract_contact_name')) {
  function fam_extract_contact_name($html) {
    $html = fam_str($html);
    if (preg_match('#<meta[^>]+name=["\']author["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)) {
      $name = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
      if ($name) return $name;
    }
    if (preg_match('/(?:Contact|Attn|联系人)\s*[:：]\s*([A-Z][a-z]+(?:\s+[A-Z][a-z]+){0,2})/u', wp_strip_all_tags($html), $m2)) {
      return trim($m2[1]);
    }
    return '';
  }
}

/** =====================================================================
 * 数据写入：upsert 融合（探测列）
 * ===================================================================== */
if (!function_exists('fam__leads_table_cols')) {
  function fam__leads_table_cols() {
    global $wpdb;
    static $cols = null;
    if ($cols !== null) return $cols;
    $table = $wpdb->prefix . 'fam_leads';
    $cols = array_fill_keys($wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0) ?: array(), true);
    return $cols;
  }
}
if (!function_exists('fam__leads_filter_cols')) {
  function fam__leads_filter_cols($arr) {
    $cols = fam__leads_table_cols();
    $out = array();
    foreach ((array)$arr as $k=>$v) if (isset($cols[$k])) $out[$k] = $v;
    return $out;
  }
}
if (!function_exists('fam_norm_phone')) {
  function fam_norm_phone($p) {
    $digits = preg_replace('/\D+/', '', fam_str($p));
    return $digits ?: '';
  }
}
if (!function_exists('fam_norm_company')) {
  function fam_norm_company($name) {
    $s = strtolower(trim(preg_replace('/\s+/', ' ', (string)$name)));
    $s = preg_replace('/\s*\|\s*.+$/', '', $s);
    $s = preg_replace('/\s*[-–—]\s*.+$/', '', $s);
    $s = preg_replace('/\b(ltd|limited|co\.?|inc\.?|pty|gmbh|srl|s\.a\.|llc|plc)\b\.?/i', '', $s);
    $s = trim(preg_replace('/\s+/', ' ', $s));
    return $s;
  }
}

/** ✅ 强化去重：email → 域名 → phone_norm → company_key+国家兜底 */
if (!function_exists('fam_upsert_lead_merge')) {
  function fam_upsert_lead_merge($data) {
    global $wpdb;
    $table = $wpdb->prefix . 'fam_leads';

    $email    = sanitize_email((string)($data['email'] ?? ''));
    $website  = esc_url_raw((string)($data['website'] ?? ''));
    $country  = fam_safe_text($data['country'] ?? '');
    $industry = fam_safe_text($data['industry'] ?? '');
    $notes    = sanitize_textarea_field((string)($data['notes'] ?? ''));
    $cname    = fam_safe_text($data['contact_name'] ?? '');
    $company  = fam_safe_text($data['company_name'] ?? '');
    $phone    = fam_safe_text($data['phone'] ?? '');
    $source   = fam_safe_text($data['source'] ?? 'crawl');
    $srcUrl   = esc_url_raw((string)($data['source_url'] ?? ''));

    if (!$company && $website) {
      $host = parse_url($website, PHP_URL_HOST);
      if ($host) {
        $h = preg_replace('/^www\./i','', $host);
        $parts = explode('.', $h);
        $company = (count($parts) >= 2) ? ucfirst($parts[count($parts)-2]) : ucfirst($h);
      }
    }

    $hostBare = '';
    if ($website) {
      $p = wp_parse_url($website);
      if (!empty($p['host'])) $hostBare = strtolower(preg_replace('/^www\./i','',$p['host']));
    }

    $phone_norm  = fam_norm_phone($phone);
    $company_key = $company ? fam_norm_company($company) : '';

    $cols = fam__leads_table_cols();

    /* 1) email 强键 */
    if ($email) {
      $id = (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$table}` WHERE email=%s LIMIT 1", $email));
      if ($id) {
        $set = array(
          'updated_at'   => current_time('mysql'),
          'company_name' => $company,
          'contact_name' => $cname,
          'phone'        => $phone,
          'website'      => $website,
          'country'      => $country,
          'industry'     => $industry,
          'notes'        => $notes,
          'source'       => $source,
          'source_url'   => $srcUrl,
        );
        if (isset($cols['phone_norm'])   && $phone_norm)   $set['phone_norm']   = $phone_norm;
        if (isset($cols['company_key'])  && $company_key)  $set['company_key']  = $company_key;
        $set = fam__leads_filter_cols($set);
        if ($set) $wpdb->update($table, $set, array('id'=>$id));
        if (!empty($wpdb->last_error) && defined('WP_DEBUG') && WP_DEBUG) error_log('[fam-leads] update(by email) DB error: '.$wpdb->last_error);
        return $id;
      }
    }

    /* 2) 域名合并 */
    if ($hostBare) {
      $row = $wpdb->get_row($wpdb->prepare(
        "SELECT id,email,company_name,contact_name,phone,website,country,industry,notes
         FROM `{$table}`
         WHERE REPLACE(REPLACE(REPLACE(LOWER(website),'https://',''),'http://',''),'www.','') = %s
         ORDER BY id ASC LIMIT 1", $hostBare
      ));
      if ($row) {
        $set = array('updated_at' => current_time('mysql'));
        if (empty($row->email) && $email) $set['email'] = $email;
        if ($company  && empty($row->company_name))  $set['company_name'] = $company;
        if ($cname    && empty($row->contact_name))  $set['contact_name'] = $cname;
        if ($phone    && empty($row->phone))         $set['phone']        = $phone;
        if ($website  && empty($row->website))       $set['website']      = $website;
        if ($country  && empty($row->country))       $set['country']      = $country;
        if ($industry && empty($row->industry))      $set['industry']     = $industry;
        if ($notes)                                   $set['notes']        = (string)$row->notes !== '' ? $row->notes : $notes;
        if ($srcUrl)                                  $set['source_url']   = $srcUrl;
        if (isset($cols['phone_norm']) && $phone_norm && empty($row->phone)) $set['phone_norm'] = $phone_norm;
        if (isset($cols['company_key']) && $company_key) $set['company_key'] = $company_key;

        $set = fam__leads_filter_cols($set);
        if ($set && count($set) > 1) $wpdb->update($table, $set, array('id'=>$row->id));
        if (!empty($wpdb->last_error) && defined('WP_DEBUG') && WP_DEBUG) error_log('[fam-leads] update(by host) DB error: '.$wpdb->last_error);
        return (int)$row->id;
      }
    }

    /* 2.5) phone_norm 合并 */
    if ($phone_norm) {
      if (isset($cols['phone_norm'])) {
        $row = $wpdb->get_row($wpdb->prepare(
          "SELECT id,company_name,contact_name,phone,website,country,industry,notes FROM `{$table}` WHERE phone_norm=%s LIMIT 1",
          $phone_norm
        ));
      } else {
        $expr = "REPLACE(REPLACE(REPLACE(REPLACE(IFNULL(phone,''),' ',''),'-',''),'(',''),')','')";
        $row = $wpdb->get_row($wpdb->prepare(
          "SELECT id,company_name,contact_name,phone,website,country,industry,notes
           FROM `{$table}` WHERE $expr = %s LIMIT 1", $phone_norm
        ));
      }
      if ($row) {
        $set = array('updated_at'=>current_time('mysql'));
        if ($company  && empty($row->company_name))  $set['company_name'] = $company;
        if ($cname    && empty($row->contact_name))  $set['contact_name'] = $cname;
        if ($email    && empty($row->email))         $set['email']        = $email;
        if ($website  && empty($row->website))       $set['website']      = $website;
        if ($country  && empty($row->country))       $set['country']      = $country;
        if ($industry && empty($row->industry))      $set['industry']     = $industry;
        if ($notes)                                   $set['notes']        = (string)$row->notes !== '' ? $row->notes : $notes;
        if ($srcUrl)                                  $set['source_url']   = $srcUrl;
        if (isset($cols['phone_norm']))              $set['phone_norm']   = $phone_norm;
        if (isset($cols['company_key']) && $company_key) $set['company_key'] = $company_key;

        $set = fam__leads_filter_cols($set);
        if ($set && count($set) > 1) $wpdb->update($table, $set, array('id'=>$row->id));
        if (!empty($wpdb->last_error) && defined('WP_DEBUG') && WP_DEBUG) error_log('[fam-leads] update(by phone) DB error: '.$wpdb->last_error);
        return (int)$row->id;
      }
    }

    /* 2.8) 公司+国家兜底（使用 company_key 优先） */
    if ($company && !$email && !$hostBare && !$phone_norm) {
      if (isset($cols['company_key'])) {
        $ck  = fam_norm_company($company);
        $row = $wpdb->get_row($wpdb->prepare(
          "SELECT id,website,notes FROM `{$table}` WHERE company_key=%s AND (country=%s OR %s='') LIMIT 1",
          $ck, $country, $country
        ));
      } else {
        $like = '%'. $wpdb->esc_like($company) .'%';
        $row = $wpdb->get_row($wpdb->prepare(
          "SELECT id,company_name,website,notes FROM `{$table}`
           WHERE (LOWER(company_name)=LOWER(%s) OR company_name LIKE %s)
             AND (country=%s OR %s='') LIMIT 1",
          $company, $like, $country, $country
        ));
      }
      if ($row) {
        $set = array('updated_at'=>current_time('mysql'));
        if ($website && empty($row->website)) $set['website'] = $website;
        if ($notes)   $set['notes']   = (string)$row->notes !== '' ? $row->notes : $notes;
        if ($srcUrl)  $set['source_url'] = $srcUrl;
        if (isset($cols['company_key']) && $company_key) $set['company_key'] = $company_key;
        $set = fam__leads_filter_cols($set);
        if ($set && count($set) > 1) $wpdb->update($table, $set, array('id'=>$row->id));
        return (int)$row->id;
      }
    }

    /* 3) 插入新行 */
    $ins = array(
      'company_name' => $company,
      'contact_name' => $cname,
      'email'        => $email,
      'phone'        => $phone,
      'website'      => $website,
      'country'      => $country,
      'industry'     => $industry,
      'notes'        => $notes,
      'source'       => $source,
      'source_url'   => $srcUrl,
      'created_at'   => current_time('mysql'),
      'updated_at'   => current_time('mysql'),
    );
    if (isset($cols['phone_norm'])  && $phone_norm)   $ins['phone_norm']  = $phone_norm;
    if (isset($cols['company_key']) && $company_key)  $ins['company_key'] = $company_key;
    if (isset($cols['status'])      && empty($ins['status']))   $ins['status']   = 'new';
    if (isset($cols['consent'])     && empty($ins['consent']))  $ins['consent']  = 'unknown';
    if (isset($cols['unsub_token']) && empty($ins['unsub_token'])) {
      $seed = $email ?: ($website ?: $company ?: microtime(true));
      $ins['unsub_token'] = wp_hash($seed . '|' . mt_rand());
    }

    $ins = fam__leads_filter_cols($ins);
    if (!$ins) {
      if (defined('WP_DEBUG') && WP_DEBUG) error_log('[fam-leads] insert skipped: no matching columns.');
      return 0;
    }

    $wpdb->insert($table, $ins);
    if (!empty($wpdb->last_error) && defined('WP_DEBUG') && WP_DEBUG) {
      error_log('[fam-leads] insert DB error: '.$wpdb->last_error.'; data='.print_r($ins, true));
    }
    return (int)$wpdb->insert_id;
  }
}

/** =====================================================================
 * 核心：crawl_site 任务（保留逻辑）
 * ===================================================================== */
if (!function_exists('fam_run_crawl_job') && function_exists('fam_job_crawl_site')) {
  function fam_run_crawl_job($payload) { return fam_job_crawl_site($payload); }
}

if (!function_exists('fam_job_crawl_site')) {
  function fam_job_crawl_site($payload) {
    $url      = esc_url_raw(fam_str($payload['url'] ?? ''));
    $country  = fam_safe_text($payload['country'] ?? '');
    $industry = fam_safe_text($payload['industry'] ?? '');
    $keyword  = fam_safe_text($payload['keyword'] ?? '');
    if (!$url) throw new Exception('crawl_site: empty url');

    $website = $url;
    $host    = fam_bare_host($website);
    $emails  = [];
    $phones  = [];
    $cname   = '';
    $notes   = '';

    $htmlMain = '';
    try { $htmlMain = fam_fetch_url($website); }
    catch (Exception $e) { $notes .= 'main_error:' . $e->getMessage() . '; '; }

    if ($htmlMain) {
      $emails = array_merge($emails, fam_extract_emails_from_html($htmlMain));
      $phones = array_merge($phones, fam_extract_phones_from_html($htmlMain));
      $cname  = $cname ?: fam_extract_contact_name($htmlMain);
    }

    $contactPages = fam_discover_contact_pages($website);
    foreach ($contactPages as $c) {
      try {
        $h = fam_fetch_url($c);
        $emails = array_merge($emails, fam_extract_emails_from_html($h));
        $phones = array_merge($phones, fam_extract_phones_from_html($h));
        if (!$cname) $cname = fam_extract_contact_name($h);
      } catch (Exception $e) { $notes .= 'contact_error:' . $e->getMessage() . '; '; }
    }

    $emails = array_values(array_unique($emails));
    $phones = array_values(array_unique($phones));

    if ($host && $emails) {
      $sameDomain = []; $other = [];
      foreach ($emails as $em) {
        $eh = strtolower(preg_replace('/^www\./i', '', substr(strrchr($em, '@'), 1)));
        if (($eh && str_contains($host, $eh)) || ($eh && str_contains($eh, $host))) $sameDomain[] = $em;
        else $other[] = $em;
      }
      $emails = array_merge($sameDomain, $other);
    }

    if ($emails) {
      foreach ($emails as $em) {
        fam_upsert_lead_merge([
          'company_name' => '',
          'contact_name' => $cname,
          'email'        => $em,
          'phone'        => $phones ? $phones[0] : '',
          'website'      => $website,
          'country'      => $country,
          'industry'     => $industry,
          'notes'        => $notes,
          'source'       => 'crawl',
          'source_url'   => $url
        ]);
      }
    } else {
      fam_upsert_lead_merge([
        'company_name' => '',
        'contact_name' => $cname,
        'email'        => '',
        'phone'        => $phones ? $phones[0] : '',
        'website'      => $website,
        'country'      => $country,
        'industry'     => $industry,
        'notes'        => $notes,
        'source'       => 'crawl',
        'source_url'   => $url
      ]);
    }

    return true;
  }
}

/* ==========================================================================
 * FAM Leads - Connectors class
 * ========================================================================== */
if (!class_exists('FAM_Leads_Connectors')) {
class FAM_Leads_Connectors {
  public static function opts() {
    return array(
      'ua'           => get_option('fam_leads_user_agent', defined('FAM_LEADS_DEFAULT_UA')?FAM_LEADS_DEFAULT_UA:'FAM-LeadsBot/1.4'),
      'timeout'      => (int) get_option('fam_leads_http_timeout', defined('FAM_LEADS_DEFAULT_HTTP_TIMEOUT')?FAM_LEADS_DEFAULT_HTTP_TIMEOUT:10),
      'redirection'  => (int) get_option('fam_leads_http_redirection', defined('FAM_LEADS_DEFAULT_HTTP_REDIRECT')?FAM_LEADS_DEFAULT_HTTP_REDIRECT:5),
      'max_pages'    => (int) get_option('fam_leads_max_pages_per_site', defined('FAM_LEADS_MAX_PAGES_PER_SITE')?FAM_LEADS_MAX_PAGES_PER_SITE:8),
      'whitelist'    => array_filter(array_map('trim', explode(',', fam_str(get_option('fam_leads_email_domain_whitelist',''))))),
      'blacklist'    => array_filter(array_map('trim', explode(',', fam_str(get_option('fam_leads_email_domain_blacklist',''))))),
    );
  }

  public static function http_get($url, $args = array()) {
    $url = esc_url_raw(fam_str($url));
    $o = self::opts();
    $args = wp_parse_args($args, array(
      'timeout'     => max(5, (int)$o['timeout']),
      'redirection' => max(0, (int)$o['redirection']),
      'headers'     => array(
        'User-Agent'      => $o['ua'],
        'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Encoding' => 'gzip, deflate, br',
      )
    ));
    $res = wp_remote_get($url, $args);
    if (is_wp_error($res)) {
      return array('status'=>0, 'headers'=>array(), 'body'=>'', 'url'=>$url, 'error'=>$res->get_error_message());
    }
    $code = wp_remote_retrieve_response_code($res);
    $body = wp_remote_retrieve_body($res);
    $headers = wp_remote_retrieve_headers($res);
    $final = isset($res['http_response']) && method_exists($res['http_response'], 'get_response_object')
           ? $res['http_response']->get_response_object()->url
           : $url;
    return array('status'=>$code, 'headers'=>$headers, 'body'=>$body, 'url'=>$final);
  }

  public static function robots_allows($url) {
    $parts = wp_parse_url(fam_str($url));
    if (empty($parts['scheme']) || empty($parts['host'])) return true;
    $robots = $parts['scheme'].'://'.$parts['host'].'/robots.txt';
    $res = self::http_get($robots, array('redirection'=>1));
    if (empty($res['body']) || !is_string($res['body'])) return true;
    $ua = fam_str(get_option('fam_leads_user_agent', defined('FAM_LEADS_DEFAULT_UA')?FAM_LEADS_DEFAULT_UA:'FAM-LeadsBot/1.4'));
    $ua = strtolower($ua);
    $lines = preg_split('/\r?\n/', $res['body']);
    $applies = false; $rules = array();
    foreach ($lines as $ln) {
      $ln = trim($ln);
      if ($ln === '' || strpos($ln, '#') === 0) continue;
      if (stripos($ln, 'User-agent:') === 0) {
        $agent = strtolower(trim(substr($ln, 11)));
        $applies = ($agent === '*' || ($ua && strpos($ua, $agent) !== false));
      } elseif ($applies && stripos($ln, 'Disallow:') === 0) {
        $path = trim(substr($ln, 9));
        $rules[] = $path;
      }
    }
    $path = isset($parts['path']) ? $parts['path'] : '/';
    foreach ($rules as $r) {
      if ($r === '') continue;
      if (strpos($path, $r) === 0) return false;
    }
    return true;
  }

  public static function meta_robots_allows($html) {
    if (!$html) return true;
    if (preg_match('~<meta[^>]+name=["\']robots["\'][^>]+content=["\']([^"\']+)["\']~i', fam_str($html), $m)) {
      $content = strtolower($m[1]);
      if (strpos($content, 'noindex') !== false && strpos($content, 'nofollow') !== false) return false;
    }
    return true;
  }

  public static function candidate_links($html, $base_url) {
    $res = array();
    if (!$html) return $res;
    $keywords = array(
      'contact','contacts','about','team','impressum','legal','privacy','support','help','kontakt',
      'über uns','ueber uns','chi siamo','sobre','acerca','informazioni','contatti',
      '联系我们','关于','团队','隐私','法律','supporto','soporte','assistencia'
    );
    $pattern = '~<a[^>]+href=["\']([^"\']+)["\'][^>]*>(.*?)</a>~is';
    if (preg_match_all($pattern, fam_str($html), $matches, PREG_SET_ORDER)) {
      foreach ($matches as $m) {
        $href = trim(html_entity_decode($m[1]));
        $text = strtolower(strip_tags($m[2]));
        $abs  = self::abs_url($href, $base_url);
        if (!$abs) continue;
        foreach ($keywords as $kw) {
          if (strpos($text, $kw) !== false || stripos($abs, $kw) !== false) {
            $res[$abs] = true;
            break;
          }
        }
      }
    }
    return array_keys($res);
  }

  public static function abs_url($href, $base) {
    $href = fam_str($href); $base = fam_str($base);
    if ($href === '') return null;
    if (preg_match('~^(mailto:|tel:|javascript:)~i', $href)) return null;
    $u = wp_parse_url($href);
    if (!empty($u['scheme'])) return $href;
    return self::resolve_relative($base, $href);
  }

  public static function resolve_relative($base, $rel) {
    $base = fam_str($base); $rel = fam_str($rel);
    $p = wp_parse_url($base);
    if (!$p || empty($p['scheme']) || empty($p['host'])) return null;
    $scheme = $p['scheme'].'://';
    $host   = $p['host'];
    $port   = isset($p['port']) ? ':'.$p['port'] : '';
    $path   = isset($p['path']) ? $p['path'] : '/';
    if (substr($rel,0,1) === '/') return $scheme.$host.$port.$rel;
    $dir  = preg_replace('~/[^/]*$~','/',$path);
    $full = $scheme.$host.$port.$dir.$rel; // 修复
    $full = preg_replace('~/\./~','/',$full);
    while (strpos($full, '../') !== false) $full = preg_replace('~[^/]+/\.\./~','',$full,1);
    return $full;
  }

  public static function normalize_obfuscated($text) {
    $text = fam_str($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $replacements = array(
      '/\s*(?:\(|\[)?\s*at\s*(?:\)|\])?\s*/i' => '@',
      '/\s*\[?\s*@\s*\]?\s*/i'               => '@',
      '/#\s*/'                               => '@',
      '/\s*(?:dot|\.)\s*/i'                  => '.',
    );
    foreach ($replacements as $r => $v) $text = preg_replace($r, $v, $text);
    return $text;
  }

  public static function extract_emails_from_html($html) {
    $html = fam_str($html);
    $hits = array();
    if (preg_match_all('~href=["\']mailto:([^"\']+)["\']~i', $html, $m)) {
      foreach ($m[1] as $raw) {
        $raw = preg_replace('~\?.*$~','', fam_str($raw));
        $hits[] = array('email'=>$raw, 'source_type'=>'mailto');
      }
    }
    $text = wp_strip_all_tags($html);
    $text = preg_replace('/\s+/',' ', $text);
    $email_re = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';
    if (preg_match_all($email_re, $text, $m2)) {
      foreach ($m2[0] as $e) $hits[] = array('email'=>$e, 'source_type'=>'text');
    }
    $norm = self::normalize_obfuscated($text);
    if ($norm !== $text && preg_match_all($email_re, $norm, $m3)) {
      foreach ($m3[0] as $e) $hits[] = array('email'=>$e, 'source_type'=>'obfuscated');
    }
    return $hits;
  }

  public static function email_allowed_and_score($email, $root_domain, $opts=array()) {
    $email = strtolower(trim(fam_str($email)));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return array(false, 0.0);
    list(, $domain) = array_pad(explode('@', $email, 2), 2, '');
    $domain = strtolower($domain);

    $wl = isset($opts['whitelist']) ? $opts['whitelist'] : array();
    $bl = isset($opts['blacklist']) ? $opts['blacklist'] : array();

    foreach ($bl as $b) if ($b && substr($domain, -strlen($b)) === $b) return array(false, 0.0);
    $local = substr($email, 0, strpos($email,'@'));
    foreach (array('noreply','no-reply','do-not-reply','donotreply') as $bad) {
      if ($local !== false && strpos($local, $bad) !== false) return array(false, 0.0);
    }

    $allow_b2c = false;
    $public_domains = array('gmail.com','yahoo.com','outlook.com','hotmail.com','live.com','163.com','qq.com','proton.me','icloud.com');
    if (in_array($domain, $public_domains, true) && !$allow_b2c) {
      $ok = false;
      foreach ($wl as $w) if ($w && substr($domain, -strlen($w)) === $w) { $ok = true; break; }
      if (!$ok) return array(false, 0.0);
    }

    $score = 0.5;
    if ($root_domain && (substr($domain, -strlen($root_domain)) === $root_domain)) $score += 0.3;
    return array(true, min(1.0, $score));
  }

  public static function score_bump($source_type, $url) {
    $path = strtolower(parse_url(fam_str($url), PHP_URL_PATH) ?: '/');
    $bump = 0.0;
    if ($source_type === 'mailto')     $bump += 0.45;
    if ($source_type === 'text')       $bump += 0.30;
    if ($source_type === 'obfuscated') $bump += 0.20;
    if (preg_match('~/(contact|about|impressum|privacy|support|kontakt|联系我们|关于)~i', $path)) $bump += 0.15;
    return $bump;
  }

  public static function looks_like_antibot($html, $headers) {
    $h = array();
    if (is_array($headers)) {
      foreach ($headers as $k=>$v) $h[strtolower($k)] = is_array($v)? implode(',', $v) : $v;
    }
    if (isset($h['server']) && stripos($h['server'], 'cloudflare') !== false) return true;
    if (isset($h['cf-ray'])) return true;
    if (isset($h['cf-chl-bypass'])) return true;
    if (preg_match('~(captcha|cloudflare|attention required|are you a human)~i', fam_str($html))) return true;
    return false;
  }

  public static function whois_emails($domain) {
    $out = array();
    $domain = fam_str($domain);
    if (!$domain) return $out;
    $text = '';
    if (function_exists('shell_exec')) {
      try { $text = @shell_exec('whois '.escapeshellarg($domain).' 2>/dev/null'); } catch (\Throwable $e) { $text = ''; }
    }
    if (!$text && class_exists('phpWhois')) {
      try {
        $w = new \phpWhois();
        $r = $w->lookup($domain, false);
        $text = is_array($r) ? print_r($r, true) : (string)$r;
      } catch (\Throwable $e) {}
    }
    if (!$text) return $out;
    $text = self::normalize_obfuscated($text);
    if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m)) {
      foreach (array_unique($m[0]) as $e) $out[] = array('email'=>$e, 'source_type'=>'whois');
    }
    return $out;
  }

  public static function social_emails($urls) {
    $hits = array();
    foreach ($urls as $u) {
      $u = fam_str($u);
      if (!preg_match('~(linkedin\.com|facebook\.com)~i', $u)) continue;
      $res = self::http_get($u);
      if (!empty($res['body']) && preg_match_all('~mailto:([^"\']+)~i', $res['body'], $m)) {
        foreach ($m[1] as $e) $hits[] = array('email'=>$e, 'source_type'=>'social');
      }
    }
    return $hits;
  }

  public static function root_domain($host) {
    $host = fam_str($host);
    if (!$host) return '';
    $parts = array_reverse(explode('.', strtolower($host)));
    if (count($parts) >= 3 && in_array($parts[1], array('co','com','net','org'))) {
      return $parts[2].'.'.$parts[1].'.'.$parts[0];
    }
    if (count($parts) >= 2) return $parts[1].'.'.$parts[0];
    return $host;
  }

  public static function crawl_site_emails($start_url, $args=array()) {
    $o = self::opts();
    $max_pages = isset($args['max_pages']) ? (int)$args['max_pages'] : (int)$o['max_pages'];
    $job_id    = isset($args['job_id']) ? (int)$args['job_id'] : 0;

    $start_url = esc_url_raw(fam_str($start_url));
    if (!$start_url) return array('emails'=>array(), 'log'=>array('invalid start url'), 'soft_failed'=>false);

    $host = parse_url($start_url, PHP_URL_HOST);
    $root = self::root_domain($host);

    $visited = array();
    $queue   = array($start_url);
    $emails  = array();
    $log     = array();
    $html    = '';

    while (!empty($queue) && count($visited) < $max_pages) {
      if (!empty($job_id) && class_exists('FAM_Leads_Jobs')) {
        static $last_hb = 0;
        if (time() - $last_hb >= 35) { \FAM_Leads_Jobs::renew_lease($job_id); $last_hb = time(); }
      }
      $url = array_shift($queue);
      if (isset($visited[$url])) continue;
      $visited[$url] = true;

      if (!self::robots_allows($url)) { $log[] = "robots disallow: $url"; continue; }

      $res = self::http_get($url);
      if (!empty($res['error'])) { $log[] = "GET error: $url => ".$res['error']; continue; }
      if ($res['status'] >= 400) { $log[] = "HTTP ".$res['status'].": $url"; continue; }

      $html = (string)$res['body'];
      if (!$html) { $log[] = "empty body: $url"; continue; }

      if (!self::meta_robots_allows($html)) { $log[] = "meta robots forbid: $url"; continue; }
      if (self::looks_like_antibot($html, $res['headers'])) {
        $log[] = "anti-bot detected: $url";
        return array('emails'=>array(), 'log'=>$log, 'soft_failed'=>true);
      }

      foreach (self::extract_emails_from_html($html) as $hit) {
        $email = strtolower($hit['email']);
        list($allow, $base_score) = self::email_allowed_and_score($email, $root, $o);
        if (!$allow) continue;
        $conf = min(1.0, $base_score + self::score_bump($hit['source_type'], $url));
        $emails[$email] = array(
          'email'       => $email,
          'domain'      => $root,
          'source_page' => $url,
          'source_type' => $hit['source_type'],
          'confidence'  => round($conf, 3),
        );
      }

      foreach (self::candidate_links($html, $res['url']) as $u2) {
        if (!isset($visited[$u2]) && count($visited) + count($queue) < $max_pages) $queue[] = $u2;
      }
    }

    $social = array();
    if (!empty($html)) {
      if (preg_match_all('~https?://(?:www\.)?(linkedin\.com|facebook\.com)[^"\']+~i', $html, $sm)) {
        $social = array_unique($sm[0]);
      }
    }
    foreach (self::social_emails($social) as $hit) {
      $email = strtolower($hit['email']);
      list($allow, $base_score) = self::email_allowed_and_score($email, $root, $o);
      if (!$allow) continue;
      $conf = min(1.0, $base_score + 0.1);
      $emails[$email] = array(
        'email'=>$email, 'domain'=>$root, 'source_page'=>'(social)', 'source_type'=>'social','confidence'=>round($conf,3)
      );
    }

    if (empty($emails)) {
      foreach (self::whois_emails($root) as $hit) {
        $email = strtolower($hit['email']);
        list($allow, $base_score) = self::email_allowed_and_score($email, $root, $o);
        if (!$allow) continue;
        $conf = min(1.0, $base_score - 0.2);
        $emails[$email] = array(
          'email'=>$email, 'domain'=>$root, 'source_page'=>'(whois)', 'source_type'=>'whois','confidence'=>round($conf,3)
        );
      }
    }

    $emails = array_values($emails);
    if (!empty($args['persist'])) self::persist_emails($emails, $job_id);
    return array('emails'=>$emails, 'log'=>$log, 'soft_failed'=>false);
  }

  public static function persist_emails($emails, $job_id=0) {
    if (empty($emails)) return;
    global $wpdb;
    $table = $wpdb->prefix.'fam_emails';
    $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if (!$exists) return;
    foreach ($emails as $e) {
      $wpdb->insert($table, array(
        'job_id'      => (int)$job_id,
        'domain'      => fam_safe_text($e['domain'] ?? ''),
        'email'       => sanitize_email(fam_str($e['email'] ?? '')),
        'source_page' => esc_url_raw(fam_str($e['source_page'] ?? '')),
        'source_type' => fam_safe_text($e['source_type'] ?? ''),
        'confidence'  => floatval($e['confidence'] ?? 0),
        'created_at'  => current_time('mysql', 1),
      ));
    }
  }
} // class
} // !class_exists

/* -------- Wrappers: persist=true 时同步 UPSERT 到 fam_leads -------- */
if (!function_exists('fam_leads_extract_emails_from_site')) {
  function fam_leads_extract_emails_from_site($url, $args=array()) {
    $url = esc_url_raw(fam_str($url));
    $ret = \FAM_Leads_Connectors::crawl_site_emails($url, $args); // persist=true 时已写入 fam_emails

    if (!empty($args['persist'])) {
      $country  = fam_safe_text($args['country'] ?? '');
      $industry = fam_safe_text($args['industry'] ?? '');
      $keyword  = fam_safe_text($args['keyword'] ?? '');
      $notes    = $keyword ? ('crawl: '.$keyword) : '';

      $best = ''; $bestScore = -1;
      if (!empty($ret['emails'])) {
        foreach ($ret['emails'] as $e) {
          $em = sanitize_email(fam_str($e['email'] ?? ''));
          $sc = floatval($e['confidence'] ?? 0);
          if ($em && $sc > $bestScore) { $best = $em; $bestScore = $sc; }
        }
      }

      fam_upsert_lead_merge(array(
        'company_name' => '',
        'contact_name' => '',
        'email'        => $best,
        'phone'        => '',
        'website'      => $url,
        'country'      => $country,
        'industry'     => $industry,
        'notes'        => $notes,
        'source'       => 'crawl',
        'source_url'   => $url,
      ));
    }
    return $ret;
  }
}

if (!function_exists('fam_parse_emails_from_html')) {
  function fam_parse_emails_from_html($html, $url='') {
    $hits = \FAM_Leads_Connectors::extract_emails_from_html($html);
    $root = \FAM_Leads_Connectors::root_domain(parse_url(fam_str($url), PHP_URL_HOST));
    $opts = \FAM_Leads_Connectors::opts();
    $out = array();
    foreach ($hits as $h) {
      $email = strtolower(fam_str($h['email']));
      list($allow, $base) = \FAM_Leads_Connectors::email_allowed_and_score($email, $root, $opts);
      if (!$allow) continue;
      $conf = min(1.0, $base + \FAM_Leads_Connectors::score_bump($h['source_type'], $url));
      $out[$email] = array(
        'email'=>$email,'domain'=>$root,'source_page'=>$url,'source_type'=>$h['source_type'],'confidence'=>round($conf,3)
      );
    }
    return array_values($out);
  }
}

/* Hook point */
add_filter('fam_leads/extract_emails_from_site', function($result, $url, $args){
  return \FAM_Leads_Connectors::crawl_site_emails($url, $args);
}, 10, 3);

?>
