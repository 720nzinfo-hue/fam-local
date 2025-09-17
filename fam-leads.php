<?php
/**
 * Plugin Name: FAM Leads (Foreign-trade Auto Marketing)
 * Description: B2B automation: capture/import leads, crawl public sites, simple matching, rate-limited email outreach with tracking & unsubscribe. Optional: SerpAPI, FluentCRM.
 * Version: 0.4.3
 * Author: Your Name
 * Text Domain: fam-leads
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) exit;


/**
 * FAM Leads - Constants & Activation / Cron / CLI bootstrap
 * (Appended by patch; idempotent and safe to re-run)
 */

if (!defined('ABSPATH')) exit;

// ---------- Constants (overridable by wp-config.php) ----------
if (!defined('FAM_LEADS_VERSION'))               define('FAM_LEADS_VERSION', '1.4.0');
if (!defined('FAM_LEADS_DEFAULT_CONCURRENCY'))   define('FAM_LEADS_DEFAULT_CONCURRENCY', 3);
if (!defined('FAM_LEADS_DEFAULT_LEASE_SEC'))     define('FAM_LEADS_DEFAULT_LEASE_SEC', 90);
if (!defined('FAM_LEADS_DEFAULT_MAX_RETRIES'))   define('FAM_LEADS_DEFAULT_MAX_RETRIES', 4);
if (!defined('FAM_LEADS_DEFAULT_TIMEOUT_SEC'))   define('FAM_LEADS_DEFAULT_TIMEOUT_SEC', 60);
if (!defined('FAM_LEADS_DEFAULT_HTTP_TIMEOUT'))  define('FAM_LEADS_DEFAULT_HTTP_TIMEOUT', 10);
if (!defined('FAM_LEADS_DEFAULT_HTTP_REDIRECT')) define('FAM_LEADS_DEFAULT_HTTP_REDIRECT', 5);
if (!defined('FAM_LEADS_MAX_PAGES_PER_SITE'))    define('FAM_LEADS_MAX_PAGES_PER_SITE', 8);
if (!defined('FAM_LEADS_DEFAULT_UA'))            define('FAM_LEADS_DEFAULT_UA', 'FAM-LeadsBot/1.4 (+https://example.com; respect robots)');
if (!defined('FAM_LEADS_LOG_DIR')) {
    $upload_dir = wp_upload_dir();
    $log_dir = trailingslashit($upload_dir['basedir']).'fam-leads';
    if (!is_dir($log_dir)) {
        wp_mkdir_p($log_dir);
    }
    define('FAM_LEADS_LOG_DIR', $log_dir);
}

// ---------- Cron: every minute schedule ----------
add_filter('cron_schedules', function($schedules){
    if (!isset($schedules['fam_leads_every_minute'])) {
        $schedules['fam_leads_every_minute'] = array(
            'interval' => 60,
            'display'  => __('Every Minute (FAM Leads)', 'fam-leads')
        );
    }
    return $schedules;
});

if (!function_exists('fam_leads_schedule_cron')) {
function fam_leads_schedule_cron() {
    if (!wp_next_scheduled('fam_leads_cron_event')) {
        wp_schedule_event(time() + 60, 'fam_leads_every_minute', 'fam_leads_cron_event');
    }
}}

if (!function_exists('fam_leads_clear_cron')) {
function fam_leads_clear_cron() {
    $timestamp = wp_next_scheduled('fam_leads_cron_event');
    if ($timestamp) wp_unschedule_event($timestamp, 'fam_leads_cron_event');
    wp_clear_scheduled_hook('fam_leads_cron_event');
}}

add_action('fam_leads_cron_event', function(){
    if (class_exists('FAM_Leads_Jobs')) {
        try {
            \FAM_Leads_Jobs::reclaim_stale_leases();
            \FAM_Leads_Jobs::run_worker_once( (int) get_option('fam_leads_batch_size', 5) );
        } catch (\Throwable $e) {
            if (defined('WP_DEBUG') && WP_DEBUG) error_log('[fam-leads] cron error: '.$e->getMessage());
        }
    }
});

// ---------- Activation / Deactivation ----------
if (!function_exists('fam_leads_activate')) {
function fam_leads_activate() {
    // Defaults (do not overwrite if exists)
    add_option('fam_leads_concurrency',            FAM_LEADS_DEFAULT_CONCURRENCY);
    add_option('fam_leads_batch_size',             5);
    add_option('fam_leads_lease_seconds',          FAM_LEADS_DEFAULT_LEASE_SEC);
    add_option('fam_leads_timeout_default',        FAM_LEADS_DEFAULT_TIMEOUT_SEC);
    add_option('fam_leads_max_retries',            FAM_LEADS_DEFAULT_MAX_RETRIES);
    add_option('fam_leads_max_pages_per_site',     FAM_LEADS_MAX_PAGES_PER_SITE);
    add_option('fam_leads_user_agent',             FAM_LEADS_DEFAULT_UA);
    add_option('fam_leads_http_timeout',           FAM_LEADS_DEFAULT_HTTP_TIMEOUT);
    add_option('fam_leads_http_redirection',       FAM_LEADS_DEFAULT_HTTP_REDIRECT);
    add_option('fam_leads_email_domain_whitelist', '');
    add_option('fam_leads_email_domain_blacklist', '');

    fam_leads_schedule_cron();
}}

if (!function_exists('fam_leads_deactivate')) {
function fam_leads_deactivate() {
    fam_leads_clear_cron();
}}

register_activation_hook(__FILE__, 'fam_leads_activate');
register_deactivation_hook(__FILE__, 'fam_leads_deactivate');

// ---------- WP-CLI Registration ----------
if (defined('WP_CLI') && WP_CLI) {
    if (!class_exists('FAM_Leads_CLI')) {
        class FAM_Leads_CLI {
            /**
             * Run worker immediately (batch size optional)
             *
             * ## OPTIONS
             * [--batch=<n>]
             * : Number of jobs to fetch per run. Default from option.
             *
             * ## EXAMPLES
             *    wp fam-leads run --batch=8
             */
            public function run($args, $assoc_args) {
                $batch = isset($assoc_args['batch']) ? (int)$assoc_args['batch'] : (int)get_option('fam_leads_batch_size', 5);
                if (class_exists('FAM_Leads_Jobs')) {
                    \FAM_Leads_Jobs::reclaim_stale_leases();
                    \FAM_Leads_Jobs::run_worker_once($batch);
                    \WP_CLI::success('Worker ran with batch='.$batch);
                } else {
                    \WP_CLI::error('FAM_Leads_Jobs not loaded.');
                }
            }
            /**
             * Retry a failed job by ID.
             *
             * ## OPTIONS
             * --id=<job_id>
             */
            public function retry($args, $assoc_args) {
                $id = isset($assoc_args['id']) ? (int)$assoc_args['id'] : 0;
                if (!$id) { \WP_CLI::error('Missing --id'); }
                if (class_exists('FAM_Leads_Jobs')) {
                    \FAM_Leads_Jobs::retry_failed($id);
                    \WP_CLI::success("Retry queued for job #$id");
                } else { \WP_CLI::error('FAM_Leads_Jobs not loaded.'); }
            }
            /**
             * Clean up stale leases.
             */
            public function kill_stale($args, $assoc_args) {
                if (class_exists('FAM_Leads_Jobs')) {
                    \FAM_Leads_Jobs::reclaim_stale_leases();
                    \WP_CLI::success('Stale leases reclaimed.');
                } else { \WP_CLI::error('FAM_Leads_Jobs not loaded.'); }
            }
        }
    }
    \WP_CLI::add_command('fam-leads', 'FAM_Leads_CLI');
}

// End of patch block




define('FAM_VERSION', '0.4.3');
define('FAM_DB_VERSION', '3');
define('FAM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('FAM_PLUGIN_URL', plugin_dir_url(__FILE__));

// ---- Activation: create tables + schedule cron ----
register_activation_hook(__FILE__, function() {
  global $wpdb;
  $charset = $wpdb->get_charset_collate();

  $leads     = $wpdb->prefix . 'fam_leads';
  $jobs      = $wpdb->prefix . 'fam_jobs';
  $products  = $wpdb->prefix . 'fam_products';
  $matches   = $wpdb->prefix . 'fam_matches';
  $campaigns = $wpdb->prefix . 'fam_campaigns';
  $messages  = $wpdb->prefix . 'fam_messages';

  require_once ABSPATH . 'wp-admin/includes/upgrade.php';
  require_once __DIR__ . '/includes/hotfix-leads.php';

  // Leads
  dbDelta("CREATE TABLE $leads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_name VARCHAR(255), contact_name VARCHAR(255),
    email VARCHAR(255), phone VARCHAR(100),
    website VARCHAR(255), country VARCHAR(100), industry VARCHAR(120),
    source VARCHAR(60), source_url TEXT, tags LONGTEXT, notes LONGTEXT,
    status VARCHAR(30) DEFAULT 'new', consent VARCHAR(20) DEFAULT 'unknown',
    unsub_token VARCHAR(64),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY  (id),
    KEY email_idx (email), KEY website_idx (website), KEY status_idx (status)
  ) $charset;");

  // Jobs
  dbDelta("CREATE TABLE $jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    job_type VARCHAR(40), payload LONGTEXT, status VARCHAR(20) DEFAULT 'queued',
    retries INT DEFAULT 0, last_error LONGTEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id), KEY job_type_idx (job_type), KEY status_idx (status)
  ) $charset;");

  // Products
  dbDelta("CREATE TABLE $products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(255), keywords LONGTEXT, usecase VARCHAR(255), certs VARCHAR(255),
    price_min DECIMAL(10,2), price_max DECIMAL(10,2),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
  ) $charset;");

  // Matches (lead <-> product)
  dbDelta("CREATE TABLE $matches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    lead_id BIGINT UNSIGNED, product_id BIGINT UNSIGNED,
    score_rule FLOAT, score_keyword FLOAT, score_final FLOAT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY lead_idx (lead_id), KEY product_idx (product_id)
  ) $charset;");

  // Campaigns
  dbDelta("CREATE TABLE $campaigns (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(255), channel VARCHAR(30) DEFAULT 'email',
    template VARCHAR(60) DEFAULT 'medical',
    status VARCHAR(20) DEFAULT 'draft',
    config LONGTEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
  ) $charset;");

  // Messages
  dbDelta("CREATE TABLE $messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    campaign_id BIGINT UNSIGNED, lead_id BIGINT UNSIGNED, product_id BIGINT UNSIGNED,
    to_email VARCHAR(255), subject VARCHAR(255), body LONGTEXT,
    status VARCHAR(20) DEFAULT 'queued',
    sent_at DATETIME NULL, opened_at DATETIME NULL, clicked_at DATETIME NULL, replied_at DATETIME NULL,
    token VARCHAR(64),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY camp_idx (campaign_id), KEY lead_idx (lead_id), KEY status_idx (status)
  ) $charset;");

  // Ensure schedule exists then register
  if (!wp_next_scheduled('fam_cron_tick')) {
    add_filter('cron_schedules', function($schedules){
      $schedules['five_minutes'] = ['interval'=>300, 'display'=>__('Every 5 Minutes','fam-leads')];
      return $schedules;
    });
    wp_schedule_event(time()+60, 'five_minutes', 'fam_cron_tick');
  }
});

register_deactivation_hook(__FILE__, function() {
  wp_clear_scheduled_hook('fam_cron_tick');
});

add_filter('cron_schedules', function($schedules) {
  $schedules['five_minutes'] = ['interval'=>300, 'display'=>__('Every 5 Minutes','fam-leads')];
  return $schedules;
});

// Settings defaults
add_action('admin_init', function() {
  add_option('fam_serpapi_key', '');
  add_option('fam_openai_key', '');
  add_option('fam_from_name', get_bloginfo('name'));
  add_option('fam_from_email', get_option('admin_email'));
  add_option('fam_hourly_send_limit', 200);
  add_option('fam_site_secret', wp_hash('fam_site_secret'));
});

// Public endpoints: tracking & unsubscribe
add_action('init', function() {
  if (isset($_GET['fam_track'])) {
    $action = sanitize_text_field($_GET['fam_track']);
    if ($action === 'open') fam_track_open();
    elseif ($action === 'click') fam_track_click();
    exit;
  }
  if (isset($_GET['fam_unsub'])) {
    fam_handle_unsubscribe();
    exit;
  }
});

function fam_site_secret() {
  $secret = get_option('fam_site_secret', 'fam_default_secret');
  if (!$secret) $secret = 'fam_default_secret';
  return $secret;
}
function fam_hash_token($str) {
  return hash_hmac('sha256', (string)$str, fam_site_secret());
}

// Open tracking
function fam_track_open() {
  global $wpdb;
  $mid = isset($_GET['mid']) ? intval($_GET['mid']) : 0;
  $t   = isset($_GET['t']) ? sanitize_text_field($_GET['t']) : '';
  if ($mid && $t) {
    $messages = $wpdb->prefix . 'fam_messages';
    $token = $wpdb->get_var($wpdb->prepare("SELECT token FROM $messages WHERE id=%d", $mid));
    if ($token && hash_equals($token, $t)) {
      $wpdb->query($wpdb->prepare("UPDATE $messages SET opened_at=IFNULL(opened_at, NOW()) WHERE id=%d", $mid));
    }
  }
  header('Content-Type: image/png');
  echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMB/aw8lJQAAAAASUVORK5CYII=');
  exit;
}

// Click tracking
function fam_track_click() {
  global $wpdb;
  $mid = isset($_GET['mid']) ? intval($_GET['mid']) : 0;
  $t   = isset($_GET['t']) ? sanitize_text_field($_GET['t']) : '';
  $u   = isset($_GET['u']) ? esc_url_raw(base64_decode($_GET['u'])) : home_url('/');
  if ($mid && $t) {
    $messages = $wpdb->prefix . 'fam_messages';
    $token = $wpdb->get_var($wpdb->prepare("SELECT token FROM $messages WHERE id=%d", $mid));
    if ($token && hash_equals($token, $t)) {
      $wpdb->query($wpdb->prepare("UPDATE $messages SET clicked_at=IFNULL(clicked_at, NOW()) WHERE id=%d", $mid));
    }
  }
  wp_safe_redirect($u);
  exit;
}

// Unsubscribe endpoint
function fam_handle_unsubscribe() {
  global $wpdb;
  $leads = $wpdb->prefix . 'fam_leads';
  $id = isset($_GET['id']) ? intval($_GET['id']) : 0;
  $t  = isset($_GET['t']) ? sanitize_text_field($_GET['t']) : '';
  if ($id && $t) {
    $token = $wpdb->get_var($wpdb->prepare("SELECT unsub_token FROM $leads WHERE id=%d", $id));
    if ($token && hash_equals($token, $t)) {
      $wpdb->update($leads, ['consent'=>'opt-out','updated_at'=>current_time('mysql')], ['id'=>$id]);
      status_header(200);
      echo '<!doctype html><meta charset="utf-8"><title>Unsubscribed</title><style>body{font-family:system-ui;padding:40px;}</style><h2>You have been unsubscribed.</h2><p>We will not contact you again.</p>';
      return;
    }
  }
  status_header(400);
  echo '<!doctype html><meta charset="utf-8"><title>Error</title><style>body{font-family:system-ui;padding:40px;}</style><h2>Invalid link</h2>';
}

// Requires (load order matters)
$includes = [
  'admin.php',
  'jobs.php',
  'connectors.php',
  'marketing.php',
  'integrations.php',
  'serp.php',
  'cron.php'
];
foreach ($includes as $file) {
  $path = FAM_PLUGIN_DIR . 'includes/' . $file;
  if (file_exists($path)) require_once $path;
  else if (defined('WP_DEBUG') && WP_DEBUG) error_log('[FAM Leads] Missing include: '.$path);
}


// ---- Safe text helpers (append-only) ----
if (!function_exists('fam_safe_text')) {
  function fam_safe_text($v) {
    if (is_array($v)) { return implode(',', array_map('fam_safe_text', $v)); }
    if (is_object($v)) { $v = wp_json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    return sanitize_text_field((string)$v);
  }
}
if (!function_exists('fam_safe_text_deep')) {
  function fam_safe_text_deep($v) {
    if (is_array($v)) { return array_map('fam_safe_text_deep', $v); }
    if (is_object($v)) { $v = wp_json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    return sanitize_text_field((string)$v);
  }
}
