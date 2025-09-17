<?php
if (!defined('ABSPATH')) exit;

/** =========================================================================
 *  serp.php (lossless-optimized + dedupe + FB public page fallback)
 *  - 统一 contact* 写入
 *  - URL 规范化/过滤社交域
 *  - Google Maps + SerpAPI 取官网/电话
 *  - Facebook: Graph 优先；缺失时抓取 mbasic/www 主页 + about，抽取官网/邮箱/电话
 *  - ✅ 去重：同一官网域 or 同一公司名（忽略 Ltd/Inc 等）→ 仅保留信息最全的一条；其余合并后删除
 * ======================================================================= */

/* -------------------------------- 基础/常量 -------------------------------- */

if (!defined('FAM_DEDUPE_DELETE')) define('FAM_DEDUPE_DELETE', true); // 合并后是否删除重复行

/* -------------------------------- 通用工具 -------------------------------- */

if (!function_exists('fam__leads_set_contact_any')) {
function fam__leads_set_contact_any($lead_id, $url) {
  if (!$lead_id || !$url) return;
  global $wpdb;
  $table = $wpdb->prefix . 'fam_leads';
  $cols  = $wpdb->get_col("SHOW COLUMNS FROM $table", 0);
  $targets = array();
  foreach (array('contact','contact_url','contact_page') as $c) {
    if (in_array($c, $cols, true)) $targets[] = $c;
  }
  if (!$targets) return;
  $set = array();
  foreach ($targets as $c) $set[$c] = esc_url_raw($url);
  $wpdb->update($table, $set, array('id' => (int)$lead_id));
}}

if (!function_exists('fam_fallback_company_from_url')) {
function fam_fallback_company_from_url($url) {
  $host = parse_url($url, PHP_URL_HOST);
  if (!$host) return 'Unknown';
  $h = preg_replace('/^www\./i', '', $host);
  $ps = explode('.', $h);
  return (count($ps) >= 2) ? ucfirst($ps[count($ps)-2]) : ucfirst($h);
}}

if (!function_exists('fam_norm_company')) {
function fam_norm_company($name) {
  $s = strtolower(trim(preg_replace('/\s+/', ' ', (string)$name)));
  $s = preg_replace('/\s*\|\s*.+$/', '', $s);
  $s = preg_replace('/\s*[-–—]\s*.+$/', '', $s);
  $s = preg_replace('/\b(ltd|limited|co\.?|inc\.?|pty|gmbh|srl|s\.a\.|llc|plc)\b\.?/i', '', $s);
  $s = trim(preg_replace('/\s+/', ' ', $s));
  return $s;
}}

if (!function_exists('fam_maybe_add_scheme')) {
function fam_maybe_add_scheme($url) {
  $url = trim((string)$url);
  if ($url === '') return '';
  if (preg_match('~^https?://~i', $url)) return $url;
  if (preg_match('~^[a-z0-9.-]+\.[a-z]{2,}(/.*)?$~i', $url)) return 'https://' . $url;
  return $url;
}}

if (!function_exists('fam_validate_site')) {
function fam_validate_site($url) {
  $url = fam_maybe_add_scheme($url);
  if ($url === '' || !preg_match('~^https?://~i', $url)) return '';
  $p = wp_parse_url($url);
  if (empty($p['host'])) return '';
  $host = strtolower($p['host']);
  $social = array(
    'facebook.com','m.facebook.com','l.facebook.com','mbasic.facebook.com',
    'messenger.com','m.me',
    'linkedin.com','instagram.com','twitter.com','x.com','t.me','youtube.com','goo.gl'
  );
  foreach($social as $b) if (substr($host,-strlen($b)) === $b) return '';
  return esc_url_raw($url);
}}

if (!function_exists('fam__bare_host')) {
function fam__bare_host($url) {
  $h = parse_url((string)$url, PHP_URL_HOST);
  if (!$h) return '';
  return strtolower(preg_replace('/^www\./i', '', $h));
}}

if (!function_exists('fam__norm_phone')) {
function fam__norm_phone($p){ $d=preg_replace('/\D+/','',(string)$p); return $d?:''; }
}

/* ---------------------------- 去重/合并工具集 ---------------------------- */

if (!function_exists('fam__leads_cols')) {
function fam__leads_cols() {
  global $wpdb;
  static $cols = null;
  if ($cols !== null) return $cols;
  $table = $wpdb->prefix.'fam_leads';
  $cols = array_fill_keys($wpdb->get_col("SHOW COLUMNS FROM `$table`", 0) ?: array(), true);
  return $cols;
}}

if (!function_exists('fam__leads_filter')) {
function fam__leads_filter($arr) {
  $cols = fam__leads_cols(); $out = array();
  foreach ((array)$arr as $k=>$v) if (isset($cols[$k])) $out[$k] = $v;
  return $out;
}}

if (!function_exists('fam__is_public_domain')) {
function fam__is_public_domain($email) {
  $domain = strtolower(substr((string)$email, (int)strpos((string)$email,'@')+1));
  if ($domain === '') return true;
  $pub = array('gmail.com','yahoo.com','hotmail.com','outlook.com','live.com','icloud.com','aol.com','qq.com','163.com','proton.me');
  return in_array($domain, $pub, true);
}}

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
}}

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
}}

if (!function_exists('fam__merge_values')) {
function fam__merge_values($base, $cand) {
  $cols = fam__leads_cols();
  $res  = (array)$base;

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

  foreach (array('company_name','contact_name','website','country','industry','source','source_url') as $k) {
    if (empty($res[$k]) && !empty($cand[$k])) $res[$k] = $cand[$k];
  }

  // notes 合并去重
  $bn = trim((string)($res['notes'] ?? ''));
  $cn = trim((string)($cand['notes'] ?? ''));
  if ($cn) {
    if (!$bn) $res['notes'] = $cn;
    elseif (stripos($bn, $cn) === false) $res['notes'] = $bn.' | '.$cn;
  }

  if (isset($cols['phone_norm'])) $res['phone_norm'] = fam__norm_phone($res['phone'] ?? '');
  return $res;
}}

/** ✅ 归并重复：同官网域 or 同公司名（忽略 Ltd/Inc 等），保留“最完整” */
if (!function_exists('fam_leads_consolidate_duplicates')) {
function fam_leads_consolidate_duplicates($company='', $website='') {
  global $wpdb;
  $table = $wpdb->prefix.'fam_leads';

  $host = $website ? fam__bare_host($website) : '';
  $rows = array();

  if ($host) {
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT * FROM `$table`
       WHERE REPLACE(REPLACE(REPLACE(LOWER(IFNULL(website,'')),'https://',''),'http://',''),'www.','')=%s",
      $host
    ));
  }
  if (!$rows && $company) {
    $norm = fam_norm_company($company);
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT * FROM `$table` WHERE LOWER(company_name)=LOWER(%s)", $company
    ));
    // 尝试对比归一化形式
    if ($rows && count($rows) > 1) {
      $rows = array_values(array_filter($rows, function($r) use ($norm){
        return fam_norm_company($r->company_name) === $norm;
      }));
    }
  }

  if (!$rows || count($rows) <= 1) return;

  $best = fam__pick_best_row($rows);
  if (!$best) return;

  $bestArr = (array)$best;
  foreach ($rows as $r) {
    if ((int)$r->id === (int)$best->id) continue;

    $bestArr = fam__merge_values($bestArr, array(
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

    if (FAM_DEDUPE_DELETE) $wpdb->delete($table, array('id'=>(int)$r->id));
  }

  $upd = fam__leads_filter($bestArr); unset($upd['id']);
  $wpdb->update($table, $upd, array('id'=>(int)$best->id));
}}

/* ------------------------------- FB 专用工具 ------------------------------- */

if (!function_exists('fam_fb_unwrap_outlink')) {
function fam_fb_unwrap_outlink($url) {
  $url = (string)$url;
  if (!$url) return '';
  if (preg_match('~l\.facebook\.com/l\.php\?~i', $url)) {
    $q = array();
    parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $q);
    if (!empty($q['u'])) {
      $u = urldecode($q['u']);
      if (preg_match('~^https?://~i', $u)) return $u;
    }
  }
  return $url;
}}

if (!function_exists('fam_fb_extract_phones_from_html')) {
function fam_fb_extract_phones_from_html($html){
  $out = array();
  if (preg_match_all('~href=["\']tel:([^"\']+)["\']~i', $html, $m)) {
    foreach ($m[1] as $p) {
      $p = preg_replace('/\s+/', ' ', trim($p));
      if ($p && !in_array($p,$out,true)) $out[] = $p;
    }
  }
  if (preg_match_all('/\+?\s*\d[\d\s\-\(\)]{6,}\d/', wp_strip_all_tags($html), $m2)) {
    foreach ($m2[0] as $p) {
      $clean = preg_replace('/\s+/', ' ', trim($p));
      $digits= preg_replace('/\D+/', '', $clean);
      if (strlen($digits) < 7) continue;
      if (!in_array($clean, $out, true)) $out[] = $clean;
    }
  }
  return array_slice($out, 0, 2);
}}

if (!function_exists('fam_pick_first_website_from_text')) {
function fam_pick_first_website_from_text($text) {
  $text = (string)$text;
  if ($text === '') return '';
  if (preg_match_all('~https?://[^\s,;"]+~i', $text, $m)) {
    foreach ($m[0] as $u) {
      $u = fam_fb_unwrap_outlink($u);
      $u = fam_validate_site($u);
      if ($u) return $u;
    }
  }
  if (preg_match_all('~\b[a-z0-9.-]+\.[a-z]{2,}\b~i', $text, $m2)) {
    foreach ($m2[0] as $u) {
      $u = fam_validate_site($u);
      if ($u) return $u;
    }
  }
  return '';
}}

/** Graph GET */
if (!function_exists('fam_fb_graph_get')) {
function fam_fb_graph_get($endpoint, $params=array()) {
  $token = sanitize_text_field((string)get_option('fam_facebook_token',''));
  if (!$token) throw new Exception('Facebook token not configured');
  $params['access_token'] = $token;
  $url = add_query_arg($params, 'https://graph.facebook.com/v19.0/'.ltrim($endpoint,'/'));
  $res = wp_remote_get($url, array('timeout'=>20, 'redirection'=>3));
  if (is_wp_error($res)) throw new Exception($res->get_error_message());
  $code = wp_remote_retrieve_response_code($res);
  $body = (string)wp_remote_retrieve_body($res);
  $json = json_decode($body, true);
  if ($code !== 200) {
    $msg = is_array($json) && isset($json['error']['message']) ? $json['error']['message'] : ('HTTP '.$code);
    throw new Exception('Graph: '.$msg);
  }
  return is_array($json) ? $json : array();
}}

/** Graph 搜索 page */
if (!function_exists('fam_fb_search_pages')) {
function fam_fb_search_pages($q, $limit=50) {
  try {
    $fields = 'id,name,link,category,website,phone,emails,location';
    $j = fam_fb_graph_get('search', array(
      'type'   => 'page',
      'q'      => $q,
      'fields' => $fields,
      'limit'  => max(5, min(100, (int)$limit)),
    ));
    return is_array($j['data'] ?? null) ? $j['data'] : array();
  } catch (\Throwable $e) {
    return array();
  }
}}

if (!function_exists('fam_fb_page_details')) {
function fam_fb_page_details($id) {
  try {
    $fields = 'id,name,link,category,website,phone,emails,location';
    $j = fam_fb_graph_get($id, array('fields'=>$fields));
    return is_array($j) ? $j : array();
  } catch (\Throwable $e) { return array(); }
}}

/** FB 抓取：about + 主页面（mbasic & www）抽取邮箱/电话/官网 */
if (!function_exists('fam_fb_extract_emails_from_about')) {
function fam_fb_extract_emails_from_about($page_link) {
  $page_link = trim((string)$page_link);
  if (!$page_link) return array('emails'=>array(), 'phones'=>array(), 'website'=>'');

  $candidates = array(
    preg_replace('~^https?://(www\.)?facebook\.com~i', 'https://mbasic.facebook.com', $page_link).'/about',
    rtrim($page_link,'/').'/about',
    preg_replace('~^https?://(www\.)?facebook\.com~i', 'https://mbasic.facebook.com', $page_link),
    rtrim($page_link,'/'),
  );

  $emails=array(); $phones=array(); $website='';

  foreach ($candidates as $about) {
    $res = wp_remote_get($about, array('timeout'=>15, 'redirection'=>3, 'headers'=>array('User-Agent'=>'Mozilla/5.0 FAM-Leads/FB')));
    if (is_wp_error($res) || wp_remote_retrieve_response_code($res)!==200) continue;
    $html = (string)wp_remote_retrieve_body($res);

    // 邮箱（优先 connectors 的解析器）
    if (function_exists('fam_parse_emails_from_html')) {
      $arr = fam_parse_emails_from_html($html, $about);
      foreach ($arr as $h) { $em = sanitize_email($h['email'] ?? ''); if ($em) $emails[] = $em; }
    } else {
      if (preg_match_all('#mailto:([a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,})#i', $html, $m)) {
        foreach ($m[1] as $em) { $em = sanitize_email($em); if ($em) $emails[] = $em; }
      }
      $txt = wp_strip_all_tags($html);
      $txt = str_ireplace(array('[at]','(at)','{at}',' at '),'@',$txt);
      $txt = str_ireplace(array('[dot]','(dot)','{dot}',' dot '),'.',$txt);
      if (preg_match_all('#([a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,})#i', $txt, $m2)) {
        foreach ($m2[1] as $em) { $em = sanitize_email($em); if ($em) $emails[] = $em; }
      }
    }

    // 电话
    $phones = array_merge($phones, fam_fb_extract_phones_from_html($html));

    // 取官网外链（解包 l.php?u=；跳过 facebook/messenger）
    if (preg_match_all('~<a[^>]+href=["\']([^"\']+)["\'][^>]*>~i', $html, $am)) {
      foreach ($am[1] as $href) {
        $href = fam_fb_unwrap_outlink($href);
        if (preg_match('~^https?://~i', $href) && strpos($href, 'facebook.com/') === false) {
          $u = fam_validate_site($href);
          if ($u) { $website = $website ?: $u; }
        }
      }
    }

    if ($website || $emails || $phones) break;
  }

  $emails = array_values(array_unique(array_filter($emails, function($e){ return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); })));
  $phones = array_values(array_unique($phones));
  $website= $website ? fam_validate_site($website) : '';

  return array('emails'=>$emails, 'phones'=>$phones, 'website'=>$website);
}}

/** SerpAPI 兜底：Google 搜索 FB 页 */
if (!function_exists('fam_fb_fallback_search_pages_via_serpapi')) {
function fam_fb_fallback_search_pages_via_serpapi($q, $limit=50) {
  $serp_key = sanitize_text_field((string) get_option('fam_serpapi_key', ''));
  if (!$serp_key) return array();
  $url = add_query_arg(array(
    'engine'  => 'google',
    'q'       => 'site:facebook.com ' . $q,
    'api_key' => $serp_key,
    'num'     => max(5, min(20, (int)$limit)),
    'hl'      => 'en'
  ), 'https://serpapi.com/search.json');

  $res = wp_remote_get($url, array('timeout'=>20, 'redirection'=>3));
  if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) return array();
  $j = json_decode((string) wp_remote_retrieve_body($res), true);
  $out = array();
  $org = is_array($j['organic_results'] ?? null) ? $j['organic_results'] : array();
  foreach ($org as $it) {
    $link = esc_url_raw((string)($it['link'] ?? ''));
    $title= sanitize_text_field((string)($it['title'] ?? ''));
    if ($link && strpos($link, 'facebook.com/') !== false) {
      $out[] = array('id'=>'', 'name'=>$title, 'link'=>$link);
    }
  }
  return $out;
}}

/* ------------------------------ Google Maps 任务 ------------------------------ */

if (!function_exists('fam_fetch_place_details_official')) {
function fam_fetch_place_details_official($g_key, $place_id) {
  if (!$g_key || !$place_id) return array();
  $fields = 'website,international_phone_number,url';
  $url = add_query_arg(array(
    'place_id' => $place_id,
    'fields'   => $fields,
    'key'      => $g_key
  ), 'https://maps.googleapis.com/maps/api/place/details/json');
  $res = wp_remote_get($url, array('timeout'=>15, 'redirection'=>3));
  if (is_wp_error($res)) return array();
  if (wp_remote_retrieve_response_code($res) !== 200) return array();
  $j = json_decode((string) wp_remote_retrieve_body($res), true);
  if (!is_array($j) || ($j['status'] ?? '') !== 'OK') return array();
  return (array) ($j['result'] ?? array());
}}

if (!function_exists('fam_fetch_place_details_via_serpapi')) {
function fam_fetch_place_details_via_serpapi($serp_key, $data_id = '', $place_id = '') {
  $base = 'https://serpapi.com/search.json';
  foreach (array(
    array('engine'=>'google_maps_place','data_id'=>$data_id),
    array('engine'=>'google_maps_place','place_id'=>$place_id),
    array('engine'=>'google_maps','data_id'=>$data_id),
    array('engine'=>'google_maps','place_id'=>$place_id),
  ) as $q) {
    if (empty($q['data_id']) && empty($q['place_id'])) continue;
    $q['api_key'] = $serp_key; $q['hl'] = 'en';
    $url = add_query_arg(array_filter($q), $base);
    $res = wp_remote_get($url, array('timeout'=>20, 'redirection'=>4));
    if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) === 200) {
      $j = json_decode((string) wp_remote_retrieve_body($res), true);
      if (is_array($j) && !empty($j['place_results'])) return (array)$j['place_results'];
    }
  }
  $g_key = get_option('fam_google_places_key', '');
  if ($g_key && $place_id) {
    $det = fam_fetch_place_details_official($g_key, $place_id);
    if ($det) return $det;
  }
  return array();
}}

if (!function_exists('fam_try_extract_website_from_place')) {
function fam_try_extract_website_from_place($p) {
  if (!is_array($p)) return '';
  if (!empty($p['website'])) return fam_validate_site($p['website']);
  if (!empty($p['website_link'])) return fam_validate_site($p['website_link']);
  if (!empty($p['link'])) {
    $ln = (string)$p['link'];
    if (preg_match('~^https?://(?!www\.google\.)~i', $ln)) return fam_validate_site($ln);
  }
  if (!empty($p['links']) && is_array($p['links'])) {
    foreach ($p['links'] as $lk) {
      if (!is_array($lk)) continue;
      $type = strtolower((string)($lk['type'] ?? ''));
      if ($type === 'website' && !empty($lk['link'])) return fam_validate_site($lk['link']);
    }
  }
  if (!empty($p['vendor_links']) && is_array($p['vendor_links'])) {
    foreach ($p['vendor_links'] as $lk) {
      $type = strtolower((string)($lk['type'] ?? ''));
      if ($type === 'website' && !empty($lk['link'])) return fam_validate_site($lk['link']);
    }
  }
  return '';
}}

/** Maps 主流程（serp_search / gmap_search） */
if (!function_exists('fam_run_serp_job')) {
function fam_run_serp_job($payload) {
  foreach (array('keyword','country','city','industry') as $k) if (isset($payload[$k])) $payload[$k] = sanitize_text_field((string)$payload[$k]);
  $serp_key = sanitize_text_field((string) get_option('fam_serpapi_key', ''));
  if (!$serp_key) throw new Exception('SerpAPI key not configured');
  $kw  = $payload['keyword'] ?? '';
  $cty = $payload['country'] ?? '';
  $city= $payload['city'] ?? '';
  if (!$kw) throw new Exception('Missing keyword');

  $q   = trim($city ? "$kw $city $cty" : "$kw $cty");
  $loc = trim($city ? "$city, $cty" : $cty);
  $url = add_query_arg(array('engine'=>'google_maps','q'=>$q,'location'=>$loc,'api_key'=>$serp_key,'hl'=>'en'), 'https://serpapi.com/search.json');

  $seen_hosts = array();
  $seen_company = array();
  $collected = 0; $max = (int) apply_filters('fam_serp_maps_basic_max_total', 120);

  while ($url && $collected < $max) {
    $res = wp_remote_get($url, array('timeout'=>25, 'redirection'=>4));
    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) break;
    $json = json_decode((string) wp_remote_retrieve_body($res), true);

    $places = array();
    if (!empty($json['local_results']))       $places = $json['local_results'];
    elseif (!empty($json['place_results']))   $places = is_array($json['place_results']) ? $json['place_results'] : array($json['place_results']);
    elseif (!empty($json['organic_results'])) $places = $json['organic_results'];
    if (!$places) break;

    foreach ($places as $p) {
      if ($collected >= $max) break;

      $company = sanitize_text_field((string)($p['title'] ?? $p['name'] ?? ''));
      $ck = $company ? fam_norm_company($company) : '';
      if ($ck && isset($seen_company[$ck])) continue;
      if ($ck) $seen_company[$ck] = true;

      $phone   = sanitize_text_field((string)($p['international_phone_number'] ?? $p['phone'] ?? ''));
      $website = fam_try_extract_website_from_place($p);

      if (!$website) {
        $det = fam_fetch_place_details_via_serpapi($serp_key, $p['data_id'] ?? '', $p['place_id'] ?? '');
        if (!empty($det['website'])) $website = fam_validate_site($det['website']);
        if (!$phone && !empty($det['international_phone_number'])) $phone = sanitize_text_field((string)$det['international_phone_number']);
      }

      if ($website) {
        $h = parse_url($website, PHP_URL_HOST);
        if ($h) { $h = strtolower(preg_replace('/^www\./i','',$h)); if (isset($seen_hosts[$h])) continue; $seen_hosts[$h] = true; }
      }

      if (!$company) $company = $website ? fam_fallback_company_from_url($website) : 'Unknown';
      if ($company==='' && $phone==='' && $website==='') continue;

      $lead_id = fam_upsert_lead_merge(array(
        'company_name' => $company,
        'phone'        => $phone,
        'website'      => $website,
        'country'      => $cty,
        'industry'     => $payload['industry'] ?? '',
        'notes'        => 'MAPS: '.$kw,
        'source'       => 'gmap',
        'source_url'   => esc_url_raw((string)($p['link'] ?? ''))
      ));
      if ($lead_id && $website) fam__leads_set_contact_any($lead_id, $website);

      // 尽量补邮箱
      if ($website && function_exists('fam_leads_extract_emails_from_site')) {
        $ret = fam_leads_extract_emails_from_site($website, array(
          'persist'   => false,
          'max_pages' => 4,
          'country'   => $cty,
          'industry'  => $payload['industry'] ?? '',
          'keyword'   => $kw
        ));
        if (is_array($ret) && !empty($ret['emails'])) {
          $emails = array();
          foreach ($ret['emails'] as $e) $emails[] = is_array($e) ? sanitize_email($e['email'] ?? '') : sanitize_email((string)$e);
          $emails = array_values(array_unique(array_filter($emails)));
          foreach ($emails as $em) {
            fam_upsert_lead_merge(array(
              'company_name' => $company,
              'email'        => $em,
              'website'      => $website,
              'country'      => $cty,
              'industry'     => $payload['industry'] ?? '',
              'notes'        => 'MAPS email: '.$kw,
              'source'       => 'gmap',
              'source_url'   => esc_url_raw((string)($p['link'] ?? $website))
            ));
          }
        }
      }

      // ✅ 每条写入后就做一次去重合并（同官网/同公司）
      fam_leads_consolidate_duplicates($company, $website);

      $collected++;
    }

    $url = !empty($json['serpapi_pagination']['next']) ? $json['serpapi_pagination']['next'] : '';
  }

  if ($collected <= 0) throw new Exception('Maps returned no usable records');
  return true;
}}

/* ------------------------------ Facebook ONLY 任务 ------------------------------ */

if (!function_exists('fam_run_fb_job')) {
function fam_run_fb_job($payload) {
  foreach (array('keyword','country','city','industry') as $k) if (isset($payload[$k])) $payload[$k] = sanitize_text_field((string)$payload[$k]);
  $kw   = $payload['keyword'] ?? '';
  $cty  = $payload['country'] ?? '';
  $city = $payload['city'] ?? '';
  if (!$kw) throw new Exception('Missing keyword');

  $q = trim($city ? "$kw $city $cty" : "$kw $cty");
  $max = (int) apply_filters('fam_fb_max_total', 120);

  $pages = fam_fb_search_pages($q, min(80, $max));
  if (empty($pages)) $pages = fam_fb_fallback_search_pages_via_serpapi($q, min(20, $max));

  $collected = 0;
  $seen_ids = array();
  $seen_hosts = array();
  $seen_company = array();

  foreach ($pages as $p) {
    if ($collected >= $max) break;

    $pid   = sanitize_text_field((string)($p['id'] ?? ''));
    if ($pid && isset($seen_ids[$pid])) continue;
    if ($pid) $seen_ids[$pid] = true;

    if (empty($p['name']) && $pid) {
      $det = fam_fb_page_details($pid);
      if ($det) $p = array_merge($p, $det);
    }

    $company  = sanitize_text_field((string)($p['name'] ?? ''));
    $ck = $company ? fam_norm_company($company) : '';
    if ($ck && isset($seen_company[$ck])) continue;
    if ($ck) $seen_company[$ck] = true;

    $page_url = esc_url_raw((string)($p['link'] ?? ($pid ? 'https://www.facebook.com/'.$pid : '')));
    $website  = fam_pick_first_website_from_text((string)($p['website'] ?? ''));
    $phone    = sanitize_text_field((string)($p['phone'] ?? ''));
    $emails   = array();

    if (!empty($p['emails']) && is_array($p['emails'])) {
      foreach ($p['emails'] as $em) {
        $em = sanitize_email((string)$em);
        if ($em) $emails[] = $em;
      }
    }
    $emails = array_values(array_unique($emails));

    // host 去重
    if ($website) {
      $h = parse_url($website, PHP_URL_HOST);
      $h = $h ? strtolower(preg_replace('/^www\./i','',$h)) : '';
      if ($h) {
        if (isset($seen_hosts[$h])) { $collected++; continue; }
        $seen_hosts[$h] = true;
      }
    }

    if ($company==='' && $phone==='' && $website==='' && empty($emails) && !$page_url) continue;

    $lead_id = fam_upsert_lead_merge(array(
      'company_name' => $company ?: ($website ? fam_fallback_company_from_url($website) : ''),
      'email'        => !empty($emails) ? $emails[0] : '',
      'phone'        => $phone,
      'website'      => $website,
      'country'      => $cty,
      'industry'     => $payload['industry'] ?? '',
      'notes'        => 'FB: '.$kw,
      'source'       => 'facebook',
      'source_url'   => $page_url ?: $website
    ));

    if ($lead_id) {
      if ($website) fam__leads_set_contact_any($lead_id, $website);
      elseif ($page_url) fam__leads_set_contact_any($lead_id, $page_url);
    }

    if ($emails) {
      foreach ($emails as $i=>$em) {
        if ($i===0) continue;
        fam_upsert_lead_merge(array(
          'company_name' => $company,
          'email'        => $em,
          'website'      => $website,
          'country'      => $cty,
          'industry'     => $payload['industry'] ?? '',
          'notes'        => 'FB email: '.$kw,
          'source'       => 'facebook',
          'source_url'   => $page_url ?: $website
        ));
      }
    }

    // 官网没有邮箱 → 站内抓取
    if (!$emails && $website && function_exists('fam_leads_extract_emails_from_site')) {
      $ret = fam_leads_extract_emails_from_site($website, array(
        'persist'  => false,
        'max_pages'=> 4,
        'country'  => $cty,
        'industry' => $payload['industry'] ?? '',
        'keyword'  => $kw
      ));
      if (!empty($ret['emails'])) {
        foreach ($ret['emails'] as $h) {
          $em = is_array($h) ? sanitize_email($h['email'] ?? '') : sanitize_email((string)$h);
          if (!$em) continue;
          fam_upsert_lead_merge(array(
            'company_name' => $company,
            'email'        => $em,
            'website'      => $website,
            'country'      => $cty,
            'industry'     => $payload['industry'] ?? '',
            'notes'        => 'FB->site: '.$kw,
            'source'       => 'facebook',
            'source_url'   => $page_url ?: $website
          ));
        }
      }
    }

    // 没官网 & 没 Graph 邮箱 → 抓 about/主页可见信息
    if (!$website && empty($emails) && $page_url) {
      $about = fam_fb_extract_emails_from_about($page_url);
      $about_emails = is_array($about['emails'] ?? null) ? $about['emails'] : array();
      $about_phones = is_array($about['phones'] ?? null) ? $about['phones'] : array();
      $about_site   = fam_validate_site($about['website'] ?? '');

      if ($lead_id) {
        if     ($about_site) fam__leads_set_contact_any($lead_id, $about_site);
        elseif ($page_url)   fam__leads_set_contact_any($lead_id, $page_url);
      }

      if ($lead_id && $about_phones) {
        fam_upsert_lead_merge(array(
          'company_name' => $company,
          'phone'        => $about_phones[0],
          'website'      => '',
          'country'      => $cty,
          'industry'     => $payload['industry'] ?? '',
          'notes'        => 'FB about phone: '.$kw,
          'source'       => 'facebook',
          'source_url'   => $page_url
        ));
      }

      foreach ($about_emails as $em) {
        $em = sanitize_email($em);
        if (!$em) continue;
        fam_upsert_lead_merge(array(
          'company_name' => $company,
          'email'        => $em,
          'website'      => '',
          'country'      => $cty,
          'industry'     => $payload['industry'] ?? '',
          'notes'        => 'FB about: '.$kw,
          'source'       => 'facebook',
          'source_url'   => $page_url
        ));
      }
    }

    // ✅ 每条写入后做“同官网/同公司”收敛
    fam_leads_consolidate_duplicates($company, $website ?: ($about_site ?? ''));

    $collected++;
  }

  if ($collected <= 0) throw new Exception('Facebook returned no usable records');
  return true;
}}
