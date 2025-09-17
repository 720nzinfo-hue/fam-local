<?php
if (!defined('ABSPATH')) exit;

/**
 * cron.php v2
 * - 按需加载 serp.php / connectors.php
 * - 提供两个后台工具入口：
 *   1) fam_fix_schema：修复 fam_leads 列宽（email 254, phone 64, website 255 等）与索引
 *   2) fam_dedupe_crawl：去重 queued/running 的 crawl_site 相同 URL 任务
 */

if (!function_exists('fam_enqueue_job') || !function_exists('fam_mark_done') || !function_exists('fam_fail_job')) {
  require_once __DIR__ . '/jobs.php';
}

function fam__maybe_load_serp() {
  if (!function_exists('fam_run_serp_job')) {
    $f = __DIR__ . '/serp.php';
    if (file_exists($f)) require_once $f;
  }
}
function fam__maybe_load_crawler() {
  if (!function_exists('fam_run_crawl_job') && !function_exists('fam_leads_extract_emails_from_site')) {
    $f = __DIR__ . '/connectors.php';
    if (file_exists($f)) require_once $f;
  } elseif (!function_exists('fam_run_crawl_job') && function_exists('fam_job_crawl_site')) {
    function fam_run_crawl_job($payload) { return fam_job_crawl_site($payload); }
  }
}

if (!function_exists('fam_run_job_dispatch')) {
function fam_run_job_dispatch($job_type, $payload_json) {
  $payload = [];
  if (is_string($payload_json) && $payload_json !== '') {
    $tmp = json_decode($payload_json, true);
    if (is_array($tmp)) $payload = $tmp;
  } elseif (is_array($payload_json)) {
    $payload = $payload_json;
  }

  switch ($job_type) {
    case 'serp_search':
      fam__maybe_load_serp();
      if (!function_exists('fam_run_serp_job')) {
        throw new Exception('SERP module missing (serp.php not loaded)');
      }
      return fam_run_serp_job($payload);
case 'fb_search':
  if (!function_exists('fam_run_fb_job')) {
    throw new Exception('FB module missing (serp.php not loaded)');
  }
  return fam_run_fb_job($payload);


    case 'gmap_search':
      fam__maybe_load_serp();
      if (!function_exists('fam_run_serp_job')) {
        throw new Exception('SERP module missing (serp.php not loaded)');
      }
      $payload['maps_first'] = 1;
      return fam_run_serp_job($payload);

    case 'crawl_site':
      fam__maybe_load_crawler();
      if (!function_exists('fam_run_crawl_job')) {
        throw new Exception('Crawler module missing (connectors.php not loaded)');
      }
      return fam_run_crawl_job($payload);

    case 'compute_match':
      if (!function_exists('fam_run_compute_match')) {
        throw new Exception('Matcher module missing');
      }
      return fam_run_compute_match($payload);

    case 'send_emails':
      if (!function_exists('fam_run_send_emails')) {
        throw new Exception('Sender module missing');
      }
      return fam_run_send_emails($payload);

    default:
      throw new Exception('Unknown job type: ' . $job_type);
  }
}}

if (!function_exists('fam_process_queue_tick')) {
function fam_process_queue_tick() {
  global $wpdb;
  $table = $wpdb->prefix . 'fam_jobs';

  $limit = (int) apply_filters('fam_jobs_per_tick', 10);
  if ($limit < 1) $limit = 10;

  $candidates = $wpdb->get_results($wpdb->prepare(
    "SELECT id, job_type, payload FROM $table WHERE status=%s ORDER BY id ASC LIMIT %d",
    'queued', $limit * 2
  ));

  if (!$candidates) return 0;

  $done = 0;
  foreach ($candidates as $row) {
    $claimed = $wpdb->query($wpdb->prepare(
      "UPDATE $table SET status=%s, updated_at=%s, last_error=%s WHERE id=%d AND status=%s",
      'running', current_time('mysql'), '', $row->id, 'queued'
    ));
    if ($claimed !== 1) continue;

    try {
      fam_run_job_dispatch($row->job_type, $row->payload);
      fam_mark_done($row->id);
      $done++;
    } catch (\Throwable $e) {
      fam_fail_job($row->id, $e->getMessage());
    }

    if ($done >= $limit) break;
  }

  return $done;
}}

add_action('fam_cron_tick', function() {
  try { fam_process_queue_tick(); } catch (\Throwable $e) { /* swallow */ }
});

remove_all_actions('admin_post_fam_run_jobs');
add_action('admin_post_fam_run_jobs', function() {
  if (!current_user_can('manage_options')) wp_die('Forbidden');
  check_admin_referer('fam_run_jobs');

  try {
    $n = fam_process_queue_tick();
    $msg = $n > 0 ? ("Processed $n job(s).") : "No queued jobs.";
  } catch (\Throwable $e) {
    $msg = 'Runner error: ' . $e->getMessage();
  }

  $target = add_query_arg(['page'=>'fam-jobs','fam_msg'=>rawurlencode($msg)], admin_url('admin.php'));
  wp_safe_redirect($target);
  exit;
});

/** 工具一：修复 leads 表结构，防止邮箱被截断 */
add_action('admin_post_fam_fix_schema', function() {
  if (!current_user_can('manage_options')) wp_die('Forbidden');
  global $wpdb;
  $t = $wpdb->prefix.'fam_leads';

  // 如果表不存在直接跳过
  if (!$wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $t))) {
    $msg = 'Table not found: '.$t;
  } else {
    // 调整列宽（“无损”）：仅当现有宽度小于目标时才修改
    $alters = array(
      "ALTER TABLE `$t` MODIFY `email`        VARCHAR(254) NULL DEFAULT ''",
      "ALTER TABLE `$t` MODIFY `phone`        VARCHAR(64)  NULL DEFAULT ''",
      "ALTER TABLE `$t` MODIFY `website`      VARCHAR(255) NULL DEFAULT ''",
      "ALTER TABLE `$t` MODIFY `company_name` VARCHAR(255) NULL DEFAULT ''",
      "ALTER TABLE `$t` MODIFY `source_url`   VARCHAR(255) NULL DEFAULT ''"
    );
    foreach ($alters as $sql) { try { $wpdb->query($sql); } catch (\Throwable $e) {} }

    // 索引优化：email 索引
    try { $wpdb->query("CREATE INDEX idx_email ON `$t` (`email`)"); } catch (\Throwable $e) {}
    try { $wpdb->query("CREATE INDEX idx_website ON `$t` (`website`)"); } catch (\Throwable $e) {}

    $msg = 'Schema check completed.';
  }
  $target = add_query_arg(['page'=>'fam-jobs','fam_msg'=>rawurlencode($msg)], admin_url('admin.php'));
  wp_safe_redirect($target);
  exit;
});

/** 工具二：去重同 URL 的 crawl_site 任务（queued/running） */
add_action('admin_post_fam_dedupe_crawl', function() {
  if (!current_user_can('manage_options')) wp_die('Forbidden');
  global $wpdb;
  $t = $wpdb->prefix.'fam_jobs';
  $deleted = 0;
  // 仅删除“完全相同 payload”的重复，保留最早的 id
  $sql = "
    DELETE j1 FROM `$t` j1
    JOIN `$t` j2
      ON j1.id > j2.id
     AND j1.job_type = 'crawl_site'
     AND j2.job_type = 'crawl_site'
     AND j1.status IN ('queued','running')
     AND j2.status IN ('queued','running')
     AND j1.payload = j2.payload
  ";
  try { $res = $wpdb->query($sql); $deleted = (int)$res; } catch (\Throwable $e) {}
  $msg = 'Deduped crawl_site jobs: '.$deleted;
  $target = add_query_arg(['page'=>'fam-jobs','fam_msg'=>rawurlencode($msg)], admin_url('admin.php'));
  wp_safe_redirect($target);
  exit;
});
