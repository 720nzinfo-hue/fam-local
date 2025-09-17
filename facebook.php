<?php
if (!defined('ABSPATH')) exit;

/**
 * facebook.php — Facebook 通道（独立抓取）
 * 1) 通过 Graph API 拿 Page 基础资料（name / phone / website / category / location）
 * 2) 把 website 写入 leads 的 contact/contact_url/contact_page 字段
 * 3) 用你现有的站点抓取逻辑去官网抓邮箱（persist=true 会自动写入 fam_emails 与 fam_leads）
 */

if (!function_exists('fam_upsert_lead_merge')) {
  $conn = __DIR__ . '/connectors.php';
  if (file_exists($conn)) require_once $conn;
}
if (!function_exists('fam_upsert_lead_merge')) {
  function fam_upsert_lead_merge($data){ return 0; }
}

/** 兼容：设置 contact/contact_url/contact_page 任一字段 */
if (!function_exists('fam__leads_set_contact_any')) {
function fam__leads_set_contact_any($lead_id, $url) {
  if (!$lead_id || !$url) return;
  global $wpdb;
  $table = $wpdb->prefix . 'fam_leads';
  $cols  = $wpdb->get_col("SHOW COLUMNS FROM $table", 0);
  $targets = array();
  foreach (array('contact','contact_url','contact_page') as $c) if (in_array($c, $cols, true)) $targets[] = $c;
  if (!$targets) return;
  $set = array(); foreach ($targets as $c) $set[$c] = esc_url_raw($url);
  $wpdb->update($table, $set, array('id' => (int)$lead_id));
}}

/** URL 校验（过滤社交域） */
if (!function_exists('fam_validate_site')) {
function fam_validate_site($url) {
  $url = trim((string)$url);
  if ($url === '' || !preg_match('~^https?://~i', $url)) return '';
  $p = wp_parse_url($url);
  if (empty($p['host'])) return '';
  $host = strtolower($p['host']);
  $social = array('facebook.com','m.facebook.com','linkedin.com','instagram.com','twitter.com','x.com','t.me','youtube.com','goo.gl');
  foreach ($social as $b) if (substr($host, -strlen($b)) === $b) return '';
  return esc_url_raw($url);
}}

/** 从 FB URL 或用户名解析出用户名 */
if (!function_exists('fam_fb_username_from_input')) {
function fam_fb_username_from_input($input) {
  $s = trim((string)$input);
  if ($s === '') return '';
  if (preg_match('~^https?://(www\.)?facebook\.com/([^/?#]+)~i', $s, $m)) {
    $u = $m[2];
  } else {
    $u = $s;
  }
  $u = preg_replace('~[?#].*$~','', $u);
  return sanitize_title($u); // 简单清洗
}}

/** 调 Graph API */
if (!function_exists('fam_fb_call')) {
function fam_fb_call($endpoint, $params, $token, $timeout=20) {
  $base = 'https://graph.facebook.com/v19.0/';
  $args = array('access_token'=>$token) + $params;
  $url  = add_query_arg($args, trailingslashit($base) . ltrim($endpoint,'/'));
  $res  = wp_remote_get($url, array('timeout'=>$timeout, 'redirection'=>3));
  if (is_wp_error($res)) throw new Exception('FB http: '.$res->get_error_message());
  $code = wp_remote_retrieve_response_code($res);
  $body = (string) wp_remote_retrieve_body($res);
  $j = json_decode($body, true);
  if ($code !== 200 || !is_array($j)) {
    throw new Exception('FB http '.$code.': '.$body);
  }
  if (!empty($j['error'])) {
    $e = $j['error'];
    throw new Exception('FB error '.$e['code'].': '.$e['message']);
  }
  return $j;
}}

/** 取 Page 基础字段 */
if (!function_exists('fam_fb_fetch_page_profile')) {
function fam_fb_fetch_page_profile($username, $token) {
  // 能拿到哪些字段由 token 决定；emails 多数只对管理员可见
  $fields = array(
    'id','name','link','website','phone','emails','category','about',
    'location{country,city,street,zip}'
  );
  $data = fam_fb_call($username, array('fields'=>implode(',', $fields)), $token);
  return $data;
}}

/** 行业兜底（用 category 或关键词） */
if (!function_exists('fam_fb_normalize_industry')) {
function fam_fb_normalize_industry($category, $fallback='') {
  $c = strtolower((string)$category);
  if (strpos($c,'construction')!==false || strpos($c,'builder')!==false) return 'Construction';
  if (strpos($c,'clinic')!==false || strpos($c,'hospital')!==false || strpos($c,'medical')!==false) return 'Medical';
  if (strpos($c,'hvac')!==false || strpos($c,'air conditioning')!==false) return 'HVAC';
  return $fallback ?: ucfirst($category);
}}

/** 入口：fb_search 任务 */
if (!function_exists('fam_run_fb_job')) {
function fam_run_fb_job($payload) {
  $token   = sanitize_text_field((string) get_option('fam_facebook_access_token',''));
  if (!$token) throw new Exception('Facebook access token not configured');

  $page_in = sanitize_text_field((string)($payload['page'] ?? $payload['keyword'] ?? ''));
  $country = sanitize_text_field((string)($payload['country'] ?? ''));
  $industry_in = sanitize_text_field((string)($payload['industry'] ?? ''));

  if (!$page_in) throw new Exception('Missing Facebook page input (URL or username)');

  $username = fam_fb_username_from_input($page_in);
  if (!$username) throw new Exception('Bad Facebook page input');

  // 1) 拉 Page 资料
  $p = fam_fb_fetch_page_profile($username, $token);

  $company = sanitize_text_field((string)($p['name'] ?? ''));
  $phone   = sanitize_text_field((string)($p['phone'] ?? ''));
  $website = fam_validate_site((string)($p['website'] ?? ''));
  // emails 对大多数第三方 Page 通常拿不到；有则存
  $emails  = array();
  if (!empty($p['emails']) && is_array($p['emails'])) {
    foreach ($p['emails'] as $em) {
      $em = sanitize_email((string)$em);
      if ($em) $emails[] = $em;
    }
  }
  $category= sanitize_text_field((string)($p['category'] ?? ''));
  $industry= $industry_in ?: fam_fb_normalize_industry($category, $industry_in);
  $fb_link = esc_url_raw((string)($p['link'] ?? ''));

  if (!$company && !$website && !$phone && empty($emails)) {
    throw new Exception('No usable fields from Facebook');
  }

  // 2) 先 upsert 一条基础信息（把 website 也写入 contact/contact_url/contact_page）
  $lead_id = fam_upsert_lead_merge(array(
    'company_name' => $company ?: ($website ? fam_fallback_company_from_url($website) : ''),
    'email'        => !empty($emails) ? $emails[0] : '',
    'phone'        => $phone,
    'website'      => $website,
    'country'      => $country ?: (string)($p['location']['country'] ?? ''),
    'industry'     => $industry,
    'notes'        => 'FB: '.$username,
    'source'       => 'facebook',
    'source_url'   => $fb_link ?: ($website ?: '')
  ));
  if ($lead_id && $website) fam__leads_set_contact_any($lead_id, $website);

  // 如有多个 email，一并入库（不会造成重复行，upsert 会合并）
  if (count($emails) > 1) {
    foreach (array_slice($emails, 1) as $em) {
      fam_upsert_lead_merge(array(
        'company_name' => $company,
        'email'        => $em,
        'website'      => $website,
        'country'      => $country,
        'industry'     => $industry,
        'notes'        => 'FB: '.$username,
        'source'       => 'facebook',
        'source_url'   => $fb_link ?: ($website ?: '')
      ));
    }
  }

  // 3) 有官网 → 立刻跑站点邮箱抓取（persist=true 会把邮箱同步写回 leads/emails）
  if ($website && function_exists('fam_leads_extract_emails_from_site')) {
    try {
      fam_leads_extract_emails_from_site($website, array(
        'persist'   => true,
        'max_pages' => 4,
        'country'   => $country,
        'industry'  => $industry,
        'keyword'   => 'facebook:'.$username
      ));
    } catch (\Throwable $e) {
      // 忽略站点抓取错误，Facebook 主体仍算成功
    }
  }

  return true;
}}
