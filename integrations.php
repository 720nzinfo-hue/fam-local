<?php
if (!defined('ABSPATH')) exit;

/** Export CSV */
add_action('admin_post_fam_export_csv', function() {
  if (!current_user_can('manage_options')) wp_die('Permission denied');
  check_admin_referer('fam_export_csv');
  global $wpdb;
  $table = $wpdb->prefix.'fam_leads';

  $status   = isset($_POST['status'])   ? fam_safe_text($_POST['status'])   : '';
  $country  = isset($_POST['country'])  ? fam_safe_text($_POST['country'])  : '';
  $industry = isset($_POST['industry']) ? fam_safe_text($_POST['industry']) : '';

  $where = 'WHERE 1=1'; $args = [];
  if ($status !== '')   { $where .= ' AND status=%s';   $args[] = $status; }
  if ($country !== '')  { $where .= ' AND country=%s';  $args[] = $country; }
  if ($industry !== '') { $where .= ' AND industry=%s'; $args[] = $industry; }

  $sql = "SELECT company_name,contact_name,email,phone,website,country,industry,source,source_url,tags,notes,status,consent,created_at FROM $table $where ORDER BY id DESC";
  $rows = $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql, ARRAY_A);

  $filename = 'fam_leads_'.date('Ymd_His').'.csv';
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="'.$filename.'"');
  echo "\xEF\xBB\xBF";
  $out = fopen('php://output', 'w');
  if (!empty($rows)) {
    fputcsv($out, array_keys($rows[0]));
    foreach ($rows as $r) fputcsv($out, $r);
  } else {
    fputcsv($out, ['No data']);
  }
  fclose($out);
  exit;
});

/** Bulk tags */
add_action('admin_post_fam_bulk_tag', function() {
  if (!current_user_can('manage_options')) wp_die('Permission denied');
  check_admin_referer('fam_bulk_tag');

  global $wpdb;
  $table = $wpdb->prefix.'fam_leads';

  $tagsRaw = fam_safe_text($_POST['tags'] ?? '');
  $status  = fam_safe_text($_POST['status'] ?? '');
  $limit   = intval($_POST['limit'] ?? 500); if ($limit < 1) $limit = 500;
  if (!$tagsRaw) wp_safe_redirect(add_query_arg(['page'=>'fam-leads','fam_msg'=>'empty_tags'], admin_url('admin.php')));

  $addTags = array_values(array_filter(array_map('trim', explode(',', $tagsRaw))));
  if (!$addTags) wp_safe_redirect(add_query_arg(['page'=>'fam-leads','fam_msg'=>'empty_tags'], admin_url('admin.php')));

  $where = 'WHERE 1=1'; $params  = [];
  if ($status !== '') { $where .= ' AND status=%s'; $params[] = $status; }

  $rows = $wpdb->get_results($wpdb->prepare("SELECT id,tags FROM $table $where ORDER BY id DESC LIMIT %d",
    array_merge($params, [$limit])
  ));

  $updated = 0;
  foreach ($rows as $r) {
    $old = json_decode($r->tags ?: '[]', true);
    if (!is_array($old)) $old = [];
    $merged = array_values(array_unique(array_merge($old, $addTags)));
    if ($merged !== $old) {
      $wpdb->update($table, ['tags'=> wp_json_encode($merged), 'updated_at'=> current_time('mysql')], ['id'=>$r->id]);
      $updated++;
    }
  }

  wp_safe_redirect(add_query_arg(['page'=>'fam-leads','fam_msg'=>"tagged_$updated"], admin_url('admin.php')));
  exit;
});

/** Sync to FluentCRM using Subscriber model */
add_action('admin_post_fam_sync_fluentcrm', function() {
  if (!current_user_can('manage_options')) wp_die('Permission denied');
  check_admin_referer('fam_sync_fluentcrm');

  if (!class_exists('\\FluentCrm\\App\\Models\\Subscriber')) {
    wp_safe_redirect(add_query_arg(['page'=>'fam-leads','fam_msg'=>'fluentcrm_missing'], admin_url('admin.php'))); exit;
  }
  global $wpdb;
  $table = $wpdb->prefix.'fam_leads';

  $status  = fam_safe_text($_POST['status'] ?? 'new');
  $limit   = intval($_POST['limit'] ?? 200); if ($limit < 1) $limit = 200;
  $defTags = array_values(array_filter(array_map('trim', explode(',', fam_safe_text($_POST['default_tags'] ?? '')))));

  // status=any -> don't filter by status
  $where = "WHERE consent!='opt-out' AND email<>''";
  $args  = [];
  if ($status !== 'any' && $status !== '') { $where .= " AND status=%s"; $args[]=$status; }

  $sql = "SELECT id, company_name, contact_name, email, phone, website, country, industry, tags FROM $table $where ORDER BY id ASC LIMIT %d";
  $args[] = $limit;
  $rows = $wpdb->get_results($wpdb->prepare($sql, $args));

  $Subscriber = '\\FluentCrm\\App\\Models\\Subscriber';
  $synced=0; $errors=0;

  foreach ($rows as $r) {
    $email = sanitize_email($r->email); if (!$email) continue;

    try {
      $subscriber = $Subscriber::where('email', $email)->first();

      $firstName = ''; $lastName='';
      if (!empty($r->contact_name)) {
        $parts = preg_split('/\s+/', trim($r->contact_name));
        $firstName = $parts[0] ?? '';
        $lastName  = $parts[1] ?? '';
      }
      $payload = [
        'first_name' => $firstName,
        'last_name'  => $lastName,
        'email'      => $email,
        'phone'      => $r->phone,
        'country'    => $r->country,
        'source'     => 'FAM',
        'status'     => 'subscribed'
      ];
      if ($subscriber) { $subscriber->fill($payload); $subscriber->save(); }
      else { $subscriber = $Subscriber::create($payload); }

      // Tags
      $tags = [];
      $leadTags = json_decode($r->tags ?: '[]', true);
      if (is_array($leadTags)) $tags = array_merge($tags, $leadTags);
      if (!empty($r->industry)) $tags[] = 'industry:'.$r->industry;
      if (!empty($r->country))  $tags[] = 'country:'.$r->country;
      $tags = array_values(array_unique(array_merge($tags, $defTags)));
      if ($tags) $subscriber->attachTags($tags);

      // Mark lead synced
      $wpdb->update($table, ['status'=>'synced', 'updated_at'=>current_time('mysql')], ['id'=>$r->id]);
      $synced++;
    } catch (\Throwable $e) { $errors++; }
  }

  wp_safe_redirect(add_query_arg(['page'=>'fam-leads','fam_msg'=>"synced_$synced",'fam_err'=>$errors], admin_url('admin.php')));
  exit;
});
