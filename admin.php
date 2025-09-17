<?php
if (!defined('ABSPATH')) exit;

// —— 提速（可选，不影响现有逻辑）
add_filter('fam_jobs_per_tick', function(){ return 25; });

// Menus（保持原有 slug 与回调名不变）
add_action('admin_menu', function() {
  add_menu_page('FAM Leads', 'FAM Leads', 'manage_options', 'fam-leads', 'fam_render_dashboard', 'dashicons-networking', 58);
  add_submenu_page('fam-leads', 'Settings', 'Settings', 'manage_options', 'fam-settings', 'fam_render_settings');
  add_submenu_page('fam-leads', 'Leads', 'Leads', 'manage_options', 'fam-leads-list', 'fam_render_leads');
  add_submenu_page('fam-leads', 'Products', 'Products', 'manage_options', 'fam-products', 'fam_render_products');
  add_submenu_page('fam-leads', 'Matching', 'Matching', 'manage_options', 'fam-matching', 'fam_render_matching');
  add_submenu_page('fam-leads', 'Campaigns', 'Campaigns', 'manage_options', 'fam-campaigns', 'fam_render_campaigns');
  add_submenu_page('fam-leads', 'Jobs', 'Jobs', 'manage_options', 'fam-jobs', 'fam_render_jobs');
  add_submenu_page('fam-leads', 'CSV Import', 'CSV Import', 'manage_options', 'fam-import', 'fam_render_import');
});

function fam_admin_notice($msg){ if($msg) echo '<div class="updated"><p>'.esc_html($msg).'</p></div>'; }

function fam_render_dashboard() {
  echo '<div class="wrap"><h1>FAM Leads</h1>';
  if (isset($_GET['fam_msg'])) fam_admin_notice($_GET['fam_msg']);
  echo '<p>Workflow: Import/Crawl → Tag → Match → Sync/Send → Track</p>';

  echo '<hr><h2>Export / Bulk Tagging / Sync to FluentCRM</h2>';

  // Export CSV
  echo '<h3>Export CSV</h3>';
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
  wp_nonce_field('fam_export_csv');
  echo '<input type="hidden" name="action" value="fam_export_csv">';
  echo '<label>Status:<select name="status"><option value="">All</option><option value="new">new</option><option value="validated">validated</option><option value="synced">synced</option><option value="blacklisted">blacklisted</option></select></label> ';
  echo '<label style="margin-left:12px;">Country: <input type="text" name="country"></label> ';
  echo '<label style="margin-left:12px;">Industry: <input type="text" name="industry"></label> ';
  submit_button('Export CSV','secondary','',false);
  echo '</form>';

  // Bulk Tag
  echo '<h3>Bulk Tagging</h3>';
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
  wp_nonce_field('fam_bulk_tag');
  echo '<input type="hidden" name="action" value="fam_bulk_tag">';
  echo '<label>Tags: <input type="text" name="tags" placeholder="SEA, Hospital, Priority"></label> ';
  echo '<label style="margin-left:12px;">Status:<select name="status"><option value="new">new</option><option value="validated">validated</option><option value="synced">synced</option><option value="blacklisted">blacklisted</option><option value="">All</option></select></label> ';
  echo '<label style="margin-left:12px;">Max rows: <input type="number" name="limit" value="500" min="1"></label> ';
  submit_button('Add tags in bulk','secondary','',false);
  echo '</form>';

  // Sync FluentCRM（保持原 action）
  echo '<h3>One-click sync to FluentCRM</h3>';
  if (!class_exists('\\FluentCrm\\App\\Models\\Subscriber')) {
    echo '<p style="color:#d63638;">FluentCRM (free) is not detected. Please install and activate it.</p>';
  } else {
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('fam_sync_fluentcrm');
    echo '<input type="hidden" name="action" value="fam_sync_fluentcrm">';
    echo '<label>Filter status:
      <select name="status">
        <option value="any">Any (all statuses)</option>
        <option value="new">new (recommended)</option>
        <option value="validated">validated</option>
        <option value="synced">synced</option>
      </select>
    </label> ';
    echo '<label style="margin-left:12px;">Max per run: <input type="number" name="limit" value="200" min="1"></label> ';
    echo '<label style="margin-left:12px;">Default tags: <input type="text" name="default_tags" placeholder="FAM, Imported"></label> ';
    submit_button('Start sync','primary','',false);
    echo '</form>';
  }

  // SERP (Keyword + Country + City)
  echo '<hr><h2>SERP Search Task (Keyword + Country/City)</h2>';
  echo '<p>Example: <code>hospital x ray contact</code>; location uses SerpAPI.</p>';
  echo '<form method="post" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">';
  wp_nonce_field('fam_add_serp_action');
  echo '<input type="hidden" name="fam_add_serp" value="1">';
  echo '<label>Keyword: <input type="text" name="kw" required class="regular-text" placeholder="search keyword"></label>';
  echo '<label>Country: <input type="text" name="country" class="regular-text" placeholder="e.g. Singapore"></label>';
  echo '<label>City: <input type="text" name="city" class="regular-text" placeholder="e.g. Singapore"></label>';
  // —— 新增：可选 Maps first（默认值来自设置）
  $maps_default = (int) get_option('fam_maps_first_default', 0);
  echo '<label><input type="checkbox" name="maps_first" value="1" '.checked(1, $maps_default, false).'> Use Google Maps first</label>';
  echo '<label><input type="checkbox" name="facebook_only" value="1"> Use Facebook Pages only</label>';

  submit_button('Add SERP task', 'secondary', 'fam_add_serp_btn', false);
  echo '</form>';

 if (!empty($_POST['fam_add_serp']) && check_admin_referer('fam_add_serp_action')) {
  $kw      = sanitize_text_field($_POST['kw'] ?? '');
  $country = sanitize_text_field($_POST['country'] ?? '');
  $city    = sanitize_text_field($_POST['city'] ?? '');
  $maps_first     = !empty($_POST['maps_first']);
  $facebook_only  = !empty($_POST['facebook_only']); // ← 新增

  if ($kw) {
    $payload = ['keyword'=>$kw, 'country'=>$country, 'city'=>$city];

    if ($facebook_only) {
      fam_enqueue_job('fb_search', $payload);
      $mode = 'Facebook';
    } else if ($maps_first) {
      fam_enqueue_job('gmap_search', $payload);
      $mode = 'Maps';
    } else {
      fam_enqueue_job('serp_search', $payload);
      $mode = 'Web';
    }

    echo '<div class="updated"><p>Added '.$mode.' task: <code>'.esc_html($kw).'</code> ('.esc_html(trim($city ? "$city, $country" : $country)).')</p></div>';
  } else {
    echo '<div class="error"><p>Keyword is required.</p></div>';
  }
}


  // Run Jobs Now
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:8px;">';
  wp_nonce_field('fam_run_jobs');
  echo '<input type="hidden" name="action" value="fam_run_jobs">';
  submit_button('Run Jobs Now','secondary','',false);
  echo '</form>';

  echo '</div>';
}

// Settings page
function fam_render_settings() {
  if (isset($_POST['fam_save'])) {
    check_admin_referer('fam_settings');
    update_option('fam_serpapi_key', sanitize_text_field($_POST['fam_serpapi_key']));
    update_option('fam_facebook_token', sanitize_text_field($_POST['fam_facebook_token'] ?? ''));
    // 新增：保存 Google Places API Key
    update_option('fam_google_places_key', sanitize_text_field($_POST['fam_google_places_key'] ?? ''));
    update_option('fam_openai_key', sanitize_text_field($_POST['fam_openai_key']));
    update_option('fam_from_name', sanitize_text_field($_POST['fam_from_name']));
    update_option('fam_from_email', sanitize_email($_POST['fam_from_email']));
    update_option('fam_hourly_send_limit', intval($_POST['fam_hourly_send_limit']));
    // —— 新增：保存“默认地图优先”设置
    update_option('fam_maps_first_default', !empty($_POST['fam_maps_first_default']) ? 1 : 0);
    echo '<div class="updated"><p>Settings saved.</p></div>';
  }
  $serp = esc_attr(get_option('fam_serpapi_key',''));
  $fb_token = esc_attr(get_option('fam_facebook_token',''));
  $places = esc_attr(get_option('fam_google_places_key',''));
  $openai = esc_attr(get_option('fam_openai_key',''));
  $from_name = esc_attr(get_option('fam_from_name', get_bloginfo('name')));
  $from_email = esc_attr(get_option('fam_from_email', get_option('admin_email')));
  $limit = intval(get_option('fam_hourly_send_limit', 200));
  // —— 新增：读取“默认地图优先”设置
  $maps_first_default = (int) get_option('fam_maps_first_default', 0);

  echo '<div class="wrap"><h1>Settings</h1><form method="post">';
  wp_nonce_field('fam_settings');
  echo '<table class="form-table">
    <tr><th>SerpAPI Key</th><td><input type="text" name="fam_serpapi_key" value="'.$serp.'" class="regular-text"><p class="description">Used for search-engine seeding.</p></td></tr>
<tr>
  <th>Facebook Access Token</th>
  <td>
    <input type="password" name="fam_facebook_token" value="<?php echo $fb_token; ?>" class="regular-text" autocomplete="off">
    <p class="description">填入 Graph API 的访问令牌（建议用 Page Access Token 或长效 System User Token）。</p>
  </td>
</tr>

    <!-- 新增：Google Places API Key -->
    <tr>
      <th>Google Places API Key</th>
      <td>
        <input type="text" name="fam_google_places_key" value="'.$places.'" class="regular-text code" autocomplete="off">
        <p class="description">用于从 Google Places Details 补全官网 (website) 与国际电话。建议开启 Places API 的 <code>Places API</code> 与 <code>Place Details</code>。</p>
      </td>
    </tr>

    <tr><th>OpenAI Key</th><td><input type="text" name="fam_openai_key" value="'.$openai.'" class="regular-text"><p class="description">Optional: AI phrasing.</p></td></tr>
    <tr><th>From Name</th><td><input type="text" name="fam_from_name" value="'.$from_name.'" class="regular-text"></td></tr>
    <tr><th>From Email</th><td><input type="email" name="fam_from_email" value="'.$from_email.'" class="regular-text"></td></tr>
    <tr><th>Hourly Send Limit</th><td><input type="number" name="fam_hourly_send_limit" value="'.$limit.'" min="10" step="10"></td></tr>
    <tr>
      <th>Maps first (default)</th>
      <td>
        <label>
          <input type="checkbox" name="fam_maps_first_default" value="1" '.checked(1, $maps_first_default, false).'>
          Use Google Maps first for new SERP tasks
        </label>
        <p class="description">勾选后，新增 SERP 任务默认走“地图优先 → 官网抓邮箱”；不勾选则走“网页搜索 → 官网”。</p>
      </td>
    </tr>
  </table>';
  submit_button('Save','primary','fam_save');
  echo '</form></div>';
}

// Leads list with filters/pagination +「点编辑再展开」+「框选/批量删除」
function fam_render_leads() {
  global $wpdb;
  $table = $wpdb->prefix.'fam_leads';
  $s = isset($_GET['s']) ? sanitize_text_field($_GET['s']) : '';
  $country = isset($_GET['country']) ? sanitize_text_field($_GET['country']) : '';
  $industry= isset($_GET['industry']) ? sanitize_text_field($_GET['industry']) : '';
  $status  = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
  $consent = isset($_GET['consent']) ? sanitize_text_field($_GET['consent']) : '';
  $per_page = isset($_GET['per_page']) ? max(10, min(200, intval($_GET['per_page']))) : 50;
  $page = isset($_GET['paged']) ? max(1, intval($_GET['paged'])) : 1;
  $offset = ($page - 1) * $per_page;

  $where = 'WHERE 1=1'; $args=[];
  if ($s !== '') { $like = '%' . $wpdb->esc_like($s) . '%'; $where .= " AND (company_name LIKE %s OR contact_name LIKE %s OR email LIKE %s)"; $args[]=$like;$args[]=$like;$args[]=$like; }
  if ($country !== '') { $where .= " AND country=%s"; $args[]=$country; }
  if ($industry !== '') { $where .= " AND industry=%s"; $args[]=$industry; }
  if ($status !== '') { $where .= " AND status=%s"; $args[]=$status; }
  if ($consent !== '') { $where .= " AND consent=%s"; $args[]=$consent; }

  $total = intval($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table $where", $args)));
  $rows  = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table $where ORDER BY id DESC LIMIT %d OFFSET %d", array_merge($args, [$per_page, $offset])));

  $base = remove_query_arg(['paged'], $_SERVER['REQUEST_URI']);
  $prev = add_query_arg(['paged'=>max(1,$page-1)], $base);
  $next = add_query_arg(['paged'=>$page+1], $base);
  $pages = max(1, ceil($total / $per_page));

  $post_url = esc_url(admin_url('admin-post.php'));
  $nonce_del_lead = wp_create_nonce('fam_delete_lead');

  echo '<div class="wrap"><h1>Leads (Filter / Pagination)</h1>';
  echo '<form method="get" style="margin-bottom:12px;">';
  echo '<input type="hidden" name="page" value="fam-leads-list">';
  echo '<input type="search" name="s" value="'.esc_attr($s).'" placeholder="Search company/contact/email" class="regular-text"> ';
  echo '<input type="text" name="country" value="'.esc_attr($country).'" placeholder="Country"> ';
  echo '<input type="text" name="industry" value="'.esc_attr($industry).'" placeholder="Industry"> ';
  echo '<select name="status"><option value="">Status (All)</option><option value="new" '.selected($status,'new',false).'>new</option><option value="validated" '.selected($status,'validated',false).'>validated</option><option value="synced" '.selected($status,'synced',false).'>synced</option><option value="blacklisted" '.selected($status,'blacklisted',false).'>blacklisted</option></select> ';
  echo '<select name="consent"><option value="">Consent (All)</option><option value="unknown" '.selected($consent,'unknown',false).'>unknown</option><option value="opt-in" '.selected($consent,'opt-in',false).'>opt-in</option><option value="opt-out" '.selected($consent,'opt-out',false).'>opt-out</option></select> ';
  echo '<select name="per_page"><option value="25" '.selected($per_page,25,false).'>Per page 25</option><option value="50" '.selected($per_page,50,false).'>Per page 50</option><option value="100" '.selected($per_page,100,false).'>Per page 100</option><option value="200" '.selected($per_page,200,false).'>Per page 200</option></select> ';
  submit_button('Filter','secondary','',false);
  echo ' <a class="button" href="'.esc_url(admin_url('admin.php?page=fam-leads-list')).'">Clear</a>';
  echo '</form>';

  // —— 批量操作条
  echo '<div class="fam-bulkbar" style="margin:8px 0;">';
  echo '  <button id="fam-leads-bulk-delete" class="button button-link-delete">Delete Selected</button>';
  echo '  <span id="fam-leads-bulk-info" style="margin-left:8px;color:#666;"></span>';
  echo '</div>';

  echo '<p>Total <strong>'.$total.'</strong>; Page <strong>'.$page.'</strong> / <strong>'.$pages.'</strong></p>';
  echo '<table class="widefat fixed striped"><thead><tr>';
  echo '<th style="width:28px;"><input type="checkbox" id="fam-leads-checkall"></th>';
  echo '<th>ID</th><th>Company</th><th>Contact</th><th>Email</th><th>Website</th><th>Phone</th><th>Country</th><th>Industry</th><th>Status</th><th>Consent</th><th>Source</th><th>Actions</th></tr></thead><tbody>';

  if ($rows) {
    foreach ($rows as $r) {
      $box_id = 'lead-edit-'.intval($r->id);
      echo '<tr>';
      echo '<td><input type="checkbox" class="fam-lead-check" value="'.intval($r->id).'"></td>';
      echo '<td>'.intval($r->id).'</td>';
      echo '<td>'.esc_html($r->company_name).'</td>';
      echo '<td>'.esc_html($r->contact_name).'</td>';
      echo '<td>'.esc_html($r->email).'</td>';
      echo '<td>'.($r->website ? ('<a href="'.esc_url($r->website).'" target="_blank" rel="noopener">'.esc_html($r->website).'</a>') : '').'</td>';
      echo '<td>'.esc_html($r->phone).'</td>';
      echo '<td>'.esc_html($r->country).'</td>';
      echo '<td>'.esc_html($r->industry).'</td>';
      echo '<td>'.esc_html($r->status).'</td>';
      echo '<td>'.esc_html($r->consent).'</td>';
      echo '<td>'.esc_html($r->source).'</td>';

      // —— 折叠式 Actions：默认只显示 Edit + Delete；编辑表单点击后展开
      echo '<td class="fam-actions">'.
        '<div class="fam-act-bar">'.
          '<a href="#" class="button fam-edit-toggle" data-target="'.esc_attr($box_id).'">Edit</a>'.
          '<form method="post" action="'.esc_url($post_url).'" style="display:inline-block" onsubmit="return confirm(\'Delete this lead?\');">'.
            wp_nonce_field('fam_delete_lead','_wpnonce',true,false) . '
            <input type="hidden" name="action" value="fam_delete_lead">
            <input type="hidden" name="id" value="'.intval($r->id).'">
            <button class="button button-link-delete">Delete</button>
          </form>'.
        '</div>'.
        '<div id="'.esc_attr($box_id).'" class="fam-edit-box">'.
          '<form method="post" action="'.esc_url($post_url).'" class="fam-inline-form">'.
            wp_nonce_field('fam_update_lead','_wpnonce',true,false) . '
            <input type="hidden" name="action" value="fam_update_lead">
            <input type="hidden" name="id" value="'.intval($r->id).'">
            <input type="email" name="email" value="'.esc_attr($r->email).'" placeholder="email" class="fam-inline-input">
            <input type="text"  name="phone" value="'.esc_attr($r->phone).'" placeholder="phone" class="fam-inline-input">
            <input type="text"  name="industry" value="'.esc_attr($r->industry).'" placeholder="industry" class="fam-inline-input">
            <select name="status" class="fam-inline-input">
              <option '.selected($r->status,'new',false) .' value="new">new</option>
              <option '.selected($r->status,'validated',false) .' value="validated">validated</option>
              <option '.selected($r->status,'synced',false) .' value="synced">synced</option>
              <option '.selected($r->status,'blacklisted',false) .' value="blacklisted">blacklisted</option>
            </select>
            <button class="button button-primary">Save</button>
            <a href="#" class="button-link fam-edit-cancel">Cancel</a>
          </form>'.
        '</div>'.
      '</td>';

      echo '</tr>';
    }
  } else {
    echo '<tr><td colspan="12">No data</td></tr>';
  }
  echo '</tbody></table>';

  // —— 样式 & 脚本
  echo '<style>
    .fam-actions { min-width: 240px; }
    .fam-act-bar { display:flex; gap:6px; align-items:center; }
    .fam-edit-box { display:none; margin-top:6px; }
    .fam-inline-input { width:140px; margin-right:6px; }
    @media (max-width: 1280px) { .fam-inline-input{ width:110px; } }
  </style>
  <script>
    (function(){
      var postUrl = "'.esc_js($post_url).'";
      var nonceDel = "'.esc_js($nonce_del_lead).'";
      var bulkBtn = null, infoSpan = null;

      function updateInfo(){
        var checked = document.querySelectorAll(".fam-lead-check:checked").length;
        if (infoSpan) infoSpan.textContent = checked ? (checked + " selected") : "";
      }

      document.addEventListener("click", function(e){
        var btn = e.target.closest(".fam-edit-toggle");
        if (btn) {
          e.preventDefault();
          var id = btn.dataset.target;
          var box = document.getElementById(id);
          if (box) { box.style.display = (box.style.display === "none" || box.style.display === "") ? "block" : "none"; }
        }
        var cancel = e.target.closest(".fam-edit-cancel");
        if (cancel) {
          e.preventDefault();
          var box = cancel.closest(".fam-edit-box");
          if (box) box.style.display = "none";
        }
      });

      // 全选
      var checkAll = document.getElementById("fam-leads-checkall");
      if (checkAll){
        checkAll.addEventListener("change", function(){
          var rows = document.querySelectorAll(".fam-lead-check");
          rows.forEach(function(cb){ cb.checked = checkAll.checked; });
          updateInfo();
        });
      }
      document.addEventListener("change", function(e){
        if (e.target && e.target.classList && e.target.classList.contains("fam-lead-check")) updateInfo();
      });

      bulkBtn = document.getElementById("fam-leads-bulk-delete");
      infoSpan = document.getElementById("fam-leads-bulk-info");
      if (bulkBtn){
        bulkBtn.addEventListener("click", async function(e){
          e.preventDefault();
          var ids = Array.from(document.querySelectorAll(".fam-lead-check:checked")).map(function(x){ return x.value; });
          if (!ids.length) { alert("Please select at least one lead."); return; }
          if (!confirm("Delete " + ids.length + " selected lead(s)? This cannot be undone.")) return;
          bulkBtn.disabled = true; bulkBtn.textContent = "Deleting...";
          try{
            for (var i=0;i<ids.length;i++){
              var fd = new FormData();
              fd.append("action","fam_delete_lead");
              fd.append("_wpnonce", nonceDel);
              fd.append("id", ids[i]);
              await fetch(postUrl, { method:"POST", body: fd, credentials:"same-origin" });
            }
            location.reload();
          } catch(err){
            console.error(err);
            alert("Bulk delete failed. Check console/logs.");
            bulkBtn.disabled = false; bulkBtn.textContent = "Delete Selected";
          }
        });
      }
    })();
  </script>';

  echo '<div class="tablenav"><div class="tablenav-pages" style="margin-top:10px;">';
  $disabled_prev = $page <= 1 ? ' disabled' : '';
  $disabled_next = $page >= $pages ? ' disabled' : '';
  echo '<a class="button'.$disabled_prev.'" href="'.esc_url($prev).'">« Prev</a> ';
  echo '<span style="margin:0 8px;">Page '.$page.' of '.$pages.'</span>';
  echo '<a class="button'.$disabled_next.'" href="'.esc_url($next).'">Next »</a>';
  echo '</div></div>';
  echo '</div>';
}

// Products（保留示例种子 +「点编辑再展开」+「框选/批量删除」）
function fam_render_products() {
  global $wpdb;
  $table = $wpdb->prefix.'fam_products';
  $count = intval($wpdb->get_var("SELECT COUNT(*) FROM $table"));
  if ($count==0) {
    $wpdb->insert($table, ['name'=>'Radiation Shielding Door','keywords'=>json_encode(['lead door','hospital','CT room']),'usecase'=>'Radiation shielding door','certs'=>'CE/ISO','price_min'=>500,'price_max'=>1200]);
    $wpdb->insert($table, ['name'=>'Radiation Shielding Glass','keywords'=>json_encode(['lead glass','hospital','x-ray']),'usecase'=>'Shielding glass','certs'=>'CE/ISO','price_min'=>300,'price_max'=>900]);
    $wpdb->insert($table, ['name'=>'10kW Ducted Heat Pump','keywords'=>json_encode(['HVAC','air conditioner','ducted']),'usecase'=>'Ducted heat pump','certs'=>'AHRI/CE','price_min'=>2500,'price_max'=>4500]);
    echo '<div class="updated"><p>Inserted 3 example products.</p></div>';
  }
  if (!empty($_POST['fam_add_product']) && check_admin_referer('fam_add_product')) {
    $name = sanitize_text_field($_POST['name']);
    $keywords = array_filter(array_map('trim', explode(',', sanitize_text_field($_POST['keywords']))));
    $usecase = sanitize_text_field($_POST['usecase']);
    $certs = sanitize_text_field($_POST['certs']);
    $pmin = floatval($_POST['price_min']);
    $pmax = floatval($_POST['price_max']);
    $wpdb->insert($table, ['name'=>$name,'keywords'=>json_encode($keywords),'usecase'=>$usecase,'certs'=>$certs,'price_min'=>$pmin,'price_max'=>$pmax]);
    echo '<div class="updated"><p>Product added.</p></div>';
  }
  $rows = $wpdb->get_results("SELECT * FROM $table ORDER BY id DESC LIMIT 200");

  $post_url = esc_url(admin_url('admin-post.php'));
  $nonce_del_prod = wp_create_nonce('fam_delete_product');

  echo '<div class="wrap"><h1>Products</h1>';

  // 批量删除条
  echo '<div class="fam-bulkbar" style="margin:8px 0;">';
  echo '  <button id="fam-prods-bulk-delete" class="button button-link-delete">Delete Selected</button>';
  echo '  <span id="fam-prods-bulk-info" style="margin-left:8px;color:#666;"></span>';
  echo '</div>';

  echo '<h3>Add Product</h3><form method="post">'; wp_nonce_field('fam_add_product');
  echo '<p><label>Name: <input type="text" name="name" required class="regular-text"></label></p>';
  echo '<p><label>Keywords: <input type="text" name="keywords" class="regular-text" placeholder="lead door,hospital,CT room"></label></p>';
  echo '<p><label>Use case: <input type="text" name="usecase" class="regular-text"></label></p>';
  echo '<p><label>Certifications: <input type="text" name="certs" class="regular-text"></label></p>';
  echo '<p><label>Price range: <input type="number" step="0.01" name="price_min" value="0"> - <input type="number" step="0.01" name="price_max" value="0"></label></p>';
  submit_button('Add Product','secondary','fam_add_product', false);
  echo '</form>';

  echo '<h3>Recent Products</h3><table class="widefat"><thead><tr>';
  echo '<th style="width:28px;"><input type="checkbox" id="fam-prods-checkall"></th>';
  echo '<th>ID</th><th>Name</th><th>Keywords</th><th>Use case</th><th>Certs</th><th>Price</th><th>Actions</th></tr></thead><tbody>';
  foreach ($rows as $r) {
    $box_id = 'prod-edit-'.intval($r->id);
    echo '<tr>';
    echo '<td><input type="checkbox" class="fam-prod-check" value="'.intval($r->id).'"></td>';
    echo '<td>'.$r->id.'</td>';
    echo '<td>'.esc_html($r->name).'</td>';
    echo '<td><code>'.esc_html($r->keywords).'</code></td>';
    echo '<td>'.esc_html($r->usecase).'</td>';
    echo '<td>'.esc_html($r->certs).'</td>';
    echo '<td>'.esc_html($r->price_min).' - '.esc_html($r->price_max).'</td>';

    // —— 折叠式 Actions
    echo '<td class="fam-actions">'.
      '<div class="fam-act-bar">'.
        '<a href="#" class="button fam-edit-toggle" data-target="'.esc_attr($box_id).'">Edit</a>'.
        '<form method="post" action="'.esc_url($post_url).'" style="display:inline-block" onsubmit="return confirm(\'Delete this product?\');">'.
          wp_nonce_field('fam_delete_product','_wpnonce',true,false) . '
          <input type="hidden" name="action" value="fam_delete_product">
          <input type="hidden" name="id" value="'.intval($r->id).'">
          <button class="button button-link-delete">Delete</button>
        </form>'.
      '</div>'.

      '<div id="'.esc_attr($box_id).'" class="fam-edit-box">'.
        '<form method="post" action="'.esc_url($post_url).'" class="fam-inline-form">'.
          wp_nonce_field('fam_update_product','_wpnonce',true,false) . '
          <input type="hidden" name="action" value="fam_update_product">
          <input type="hidden" name="id" value="'.intval($r->id).'">
          <input type="text"  name="name" value="'.esc_attr($r->name).'" placeholder="name" class="fam-inline-input">
          <input type="text"  name="usecase" value="'.esc_attr($r->usecase).'" placeholder="usecase" class="fam-inline-input">
          <input type="text"  name="certs" value="'.esc_attr($r->certs).'" placeholder="certs" class="fam-inline-input">
          <input type="number" step="0.01" name="price_min" value="'.esc_attr($r->price_min).'" class="fam-inline-input" style="width:100px">
          <input type="number" step="0.01" name="price_max" value="'.esc_attr($r->price_max).'" class="fam-inline-input" style="width:100px">
          <button class="button button-primary">Save</button>
          <a href="#" class="button-link fam-edit-cancel">Cancel</a>
        </form>'.
      '</div>'.
    '</td>';

    echo '</tr>';
  }
  echo '</tbody></table>';

  // —— 样式 & 脚本
  echo '<style>
    .fam-actions { min-width: 240px; }
    .fam-act-bar { display:flex; gap:6px; align-items:center; }
    .fam-edit-box { display:none; margin-top:6px; }
    .fam-inline-input { width:140px; margin-right:6px; }
    @media (max-width: 1280px) { .fam-inline-input{ width:110px; } }
  </style>
  <script>
    (function(){
      var postUrl = "'.esc_js($post_url).'";
      var nonceDel = "'.esc_js($nonce_del_prod).'";
      var bulkBtn = document.getElementById("fam-prods-bulk-delete");
      var infoSpan = document.getElementById("fam-prods-bulk-info");

      function updateInfo(){
        var checked = document.querySelectorAll(".fam-prod-check:checked").length;
        if (infoSpan) infoSpan.textContent = checked ? (checked + " selected") : "";
      }

      document.addEventListener("click", function(e){
        var btn = e.target.closest(".fam-edit-toggle");
        if (btn) {
          e.preventDefault();
          var id = btn.dataset.target;
          var box = document.getElementById(id);
          if (box) { box.style.display = (box.style.display === "none" || box.style.display === "") ? "block" : "none"; }
        }
        var cancel = e.target.closest(".fam-edit-cancel");
        if (cancel) {
          e.preventDefault();
          var box = cancel.closest(".fam-edit-box");
          if (box) box.style.display = "none";
        }
      });

      // 全选
      var checkAll = document.getElementById("fam-prods-checkall");
      if (checkAll){
        checkAll.addEventListener("change", function(){
          var rows = document.querySelectorAll(".fam-prod-check");
          rows.forEach(function(cb){ cb.checked = checkAll.checked; });
          updateInfo();
        });
      }
      document.addEventListener("change", function(e){
        if (e.target && e.target.classList && e.target.classList.contains("fam-prod-check")) updateInfo();
      });

      if (bulkBtn){
        bulkBtn.addEventListener("click", async function(e){
          e.preventDefault();
          var ids = Array.from(document.querySelectorAll(".fam-prod-check:checked")).map(function(x){ return x.value; });
          if (!ids.length) { alert("Please select at least one product."); return; }
          if (!confirm("Delete " + ids.length + " selected product(s)? This cannot be undone.")) return;
          bulkBtn.disabled = true; bulkBtn.textContent = "Deleting...";
          try{
            for (var i=0;i<ids.length;i++){
              var fd = new FormData();
              fd.append("action","fam_delete_product");
              fd.append("_wpnonce", nonceDel);
              fd.append("id", ids[i]);
              await fetch(postUrl, { method:"POST", body: fd, credentials:"same-origin" });
            }
            location.reload();
          } catch(err){
            console.error(err);
            alert("Bulk delete failed. Check console/logs.");
            bulkBtn.disabled = false; bulkBtn.textContent = "Delete Selected";
          }
        });
      }
    })();
  </script>';

  echo '</div>';
}

// Matching (enqueue compute_match job)
function fam_render_matching() {
  echo '<div class="wrap"><h1>Matching</h1>';
  echo '<p>Score = 0.6*keyword + 0.4*rule</p>';

  // --- Website Crawl ---
  echo '<h3>Website Crawl (public pages only)</h3>';
  echo '<form method="post" action="">';
  wp_nonce_field('fam_add_crawl', '_wpnonce_fam_add_crawl');
  echo '<input type="hidden" name="fam_action" value="add_crawl">';
  echo '<p><label>URLs (one per line)</label><br>';
  echo '<textarea name="fam_urls" rows="6" cols="100" placeholder="https://example.com'."\n".'https://xxx.co/contact"></textarea></p>';
  submit_button('Add Crawl Jobs', 'secondary', 'submit', false);
  echo '</form>';

  if (isset($_POST['fam_action']) && $_POST['fam_action'] === 'add_crawl') {
    try {
      if (!isset($_POST['_wpnonce_fam_add_crawl']) || !wp_verify_nonce($_POST['_wpnonce_fam_add_crawl'], 'fam_add_crawl')) {
        throw new Exception('Security check failed (nonce). Please reload the page and try again.');
      }
      if (!function_exists('fam_enqueue_job')) {
        throw new Exception('Internal function fam_enqueue_job() is not available. Please confirm includes/jobs.php is loaded.');
      }
      $raw = (string)($_POST['fam_urls'] ?? '');
      $raw = str_replace("\r", "", $raw);
      $lines = array_filter(array_map('trim', explode("\n", $raw)));
      $urls  = [];
      foreach ($lines as $line) {
        if ($line && !preg_match('#^https?://#i', $line)) $line = 'https://' . $line;
        if (filter_var($line, FILTER_VALIDATE_URL)) $urls[] = $line;
      }
      $urls = array_values(array_unique($urls));
      if (!$urls) {
        echo '<div class="error"><p>No valid URLs found.</p></div>';
      } else {
        $added = 0;
        foreach ($urls as $u) { fam_enqueue_job('crawl_site', ['url' => esc_url_raw($u)]); $added++; }
        echo '<div class="updated"><p>Added '.intval($added).' crawl job(s).</p></div>';
      }
    } catch (Throwable $e) {
      echo '<div class="error"><p><strong>Crawl error:</strong> '.esc_html($e->getMessage()).'</p></div>';
    }
  }

  // --- Compute Matching ---
  echo '<h3>Compute Matching</h3>';
  echo '<form method="post" action="">';
  wp_nonce_field('fam_do_match', '_wpnonce_fam_do_match');
  echo '<input type="hidden" name="fam_action" value="do_match">';
  echo '<label>Leads per batch: <input type="number" name="batch" value="200" min="10"></label> ';
  submit_button('Start matching', 'primary', 'submit', false);
  echo '</form>';

  if (isset($_POST['fam_action']) && $_POST['fam_action'] === 'do_match') {
    try {
      if (!isset($_POST['_wpnonce_fam_do_match']) || !wp_verify_nonce($_POST['_wpnonce_fam_do_match'], 'fam_do_match')) {
        throw new Exception('Security check failed (nonce). Please reload the page and try again.');
      }
      if (!function_exists('fam_enqueue_job')) {
        throw new Exception('Internal function fam_enqueue_job() is not available. Please confirm includes/jobs.php is loaded.');
      }
      $batch = max(10, intval($_POST['batch'] ?? 200));
      fam_enqueue_job('compute_match', ['batch' => $batch]);
      echo '<div class="updated"><p>Enqueued matching job (batch '.intval($batch).').</p></div>';
    } catch (Throwable $e) {
      echo '<div class="error"><p><strong>Matching error:</strong> '.esc_html($e->getMessage()).'</p></div>';
    }
  }

  echo '</div>';
}

// ====== 预估可入队：处理器 + 统计函数 + 提示 ======
if (!function_exists('fam_campaigns_estimate_count')) {
  function fam_campaigns_estimate_count($cid, $threshold = null) {
    if (!$cid) return 0;
    global $wpdb;
    $pfx = $wpdb->prefix;
    $C = $pfx.'fam_campaigns';
    $M = $pfx.'fam_matches';
    $L = $pfx.'fam_leads';
    $MSG = $pfx.'fam_messages';

    // 表存在性检查
    foreach ([$C,$M,$L] as $t) {
      $x = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $t));
      if ($x !== $t) return 0;
    }
    $hasMsg = ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $MSG)) === $MSG);

    // 阈值读取/覆盖
    $thr = 0.60;
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $C WHERE id=%d LIMIT 1", $cid));
    if ($row && !empty($row->config)) {
      $cfg = json_decode($row->config, true);
      if (is_array($cfg) && isset($cfg['threshold'])) $thr = floatval($cfg['threshold']);
    }
    if ($threshold !== null && $threshold !== '') $thr = max(0.0, min(1.0, floatval($threshold)));

    // 合法邮箱 + 非退订 + 分数 m.score_final
    $regex = '^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$';
    $sql = "SELECT COUNT(*)
            FROM $M m
            INNER JOIN $L l ON l.id = m.lead_id
            WHERE m.score_final >= %f
              AND l.email IS NOT NULL AND l.email <> '' AND l.email REGEXP %s
              AND (l.consent IS NULL OR l.consent <> 'opt-out')";
    $params = [$thr, $regex];

    // 排除已在该活动中入队/发送的相同 (lead_id, product_id)
    if ($hasMsg) {
      $sql .= " AND NOT EXISTS (
                  SELECT 1 FROM $MSG msg
                  WHERE msg.campaign_id = %d
                    AND msg.lead_id     = m.lead_id
                    AND msg.product_id  = m.product_id
                )";
      $params[] = $cid;
    }
    return (int)$wpdb->get_var($wpdb->prepare($sql, $params));
  }
}

add_action('admin_post_fam_campaigns_estimate', function () {
  if (!current_user_can('manage_options')) { wp_die('Insufficient permissions.', 403); }
  $cid = isset($_GET['cid']) ? intval($_GET['cid']) : 0;
  check_admin_referer('fam_campaigns_estimate_' . $cid);
  $thr = isset($_GET['thr']) ? sanitize_text_field($_GET['thr']) : '';
  $count = fam_campaigns_estimate_count($cid, $thr);
  $redirect = wp_get_referer();
  if (!$redirect) $redirect = admin_url('admin.php?page=fam-campaigns');
  $redirect = add_query_arg(['fam_notice'=>'campaign_estimated','cid'=>$cid,'thr'=>$thr,'count'=>$count], $redirect);
  wp_safe_redirect($redirect); exit;
});

add_action('admin_notices', function () {
  if (!is_admin() || !isset($_GET['fam_notice']) || $_GET['fam_notice']!=='campaign_estimated') return;
  if (!current_user_can('manage_options')) return;
  $cid = intval($_GET['cid'] ?? 0); $thr = sanitize_text_field($_GET['thr'] ?? '');
  $count = intval($_GET['count'] ?? 0); $thrTxt = ($thr !== '' ? $thr : '活动默认阈值');
  echo '<div class="notice notice-info is-dismissible"><p>';
  echo 'Campaign #'.esc_html($cid).' 以阈值 <strong>'.esc_html($thrTxt).'</strong> 可入队：<strong>'.esc_html($count).'</strong> 条（去重已排/已发）。';
  echo '</p></div>';
});

// Campaigns (minimal queue & trigger)
function fam_render_campaigns() {
  global $wpdb;
  $campaigns = $wpdb->prefix.'fam_campaigns';
  $messages  = $wpdb->prefix.'fam_messages';

  if (!empty($_POST['fam_create_campaign']) && check_admin_referer('fam_create_campaign')) {
    $name = sanitize_text_field($_POST['name']);
    $template = sanitize_text_field($_POST['template']);
    $threshold = floatval($_POST['threshold']);
    $limit = intval($_POST['limit']);
    $config = ['threshold'=>$threshold,'limit'=>$limit];
    $wpdb->insert($campaigns, ['name'=>$name,'template'=>$template,'status'=>'draft','config'=>wp_json_encode($config)]);
    echo '<div class="updated"><p>Campaign created.</p></div>';
  }

  if (!empty($_POST['fam_queue_messages']) && check_admin_referer('fam_queue_messages')) {
    $cid = intval($_POST['campaign_id']);
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $campaigns WHERE id=%d", $cid));
    if ($row) {
      $cfg = json_decode($row->config ?: '{}', true);
      $threshold = floatval($cfg['threshold'] ?? 0.6);
      $limit = intval($cfg['limit'] ?? 200);
      $matches_table = $wpdb->prefix.'fam_matches';
      $leads = $wpdb->prefix.'fam_leads';
      $products = $wpdb->prefix.'fam_products';
      $sql = $wpdb->prepare("
        SELECT m.lead_id, m.product_id, m.score_final, l.email, l.id as lid, l.company_name, l.contact_name, l.country, l.industry
        FROM $matches_table m JOIN $leads l ON l.id = m.lead_id
        WHERE m.score_final >= %f AND l.email <> '' AND (l.consent IS NULL OR l.consent != 'opt-out')
        ORDER BY m.score_final DESC LIMIT %d
      ", $threshold, $limit);
      $rows = $wpdb->get_results($sql);
      $queued = 0;
      foreach ($rows as $r) {
        $prod = $wpdb->get_row($wpdb->prepare("SELECT * FROM $products WHERE id=%d", $r->product_id));
        if (!$prod) continue;
        $subject = fam_email_subject($row->template, $prod, $r);
        $body = fam_email_body($row->template, $prod, $r, 0);
        $token = fam_hash_token($r->lid . '|' . $r->email . '|' . time());
        $wpdb->insert($messages, [
          'campaign_id'=>$cid,'lead_id'=>$r->lid,'product_id'=>$r->product_id,
          'to_email'=>$r->email,'subject'=>$subject,'body'=>$body,'status'=>'queued','token'=>$token
        ]);
        $queued++;
      }
      $wpdb->update($campaigns, ['status'=>'queued'], ['id'=>$cid]);
      echo '<div class="updated"><p>Queued '.$queued.' messages.</p></div>';
    }
  }

  if (!empty($_POST['fam_send_now']) && check_admin_referer('fam_send_now')) {
    do_action('fam_cron_tick');
    echo '<div class="updated"><p>Triggered sending.</p></div>';
  }

  $list = $wpdb->get_results("SELECT * FROM $campaigns ORDER BY id DESC LIMIT 50");
  echo '<div class="wrap"><h1>Campaigns</h1>';
  echo '<h3>Create Campaign</h3><form method="post">'; wp_nonce_field('fam_create_campaign');
  echo '<input type="hidden" name="fam_create_campaign" value="1">';
  echo '<p><label>Name: <input type="text" name="name" required class="regular-text"></label></p>';
  echo '<p><label>Template: <select name="template"><option value="medical">Medical Shielding</option><option value="construction">Construction Materials</option><option value="hvac">HVAC</option></select></label></p>';
  echo '<p><label>Match threshold (0–1): <input type="number" step="0.01" name="threshold" value="0.6"></label></p>';
  echo '<p><label>Max queued: <input type="number" name="limit" value="200" min="1"></label></p>';
  submit_button('Create','secondary','', false);
  echo '</form>';

  echo '<h3>Existing Campaigns</h3><table class="widefat"><thead><tr><th>ID</th><th>Name</th><th>Template</th><th>Status</th><th>Config</th><th>Actions</th></tr></thead><tbody>';
  foreach ($list as $c) {
    // 读取阈值用于“预估”按钮
    $thr = 0.60;
    if (!empty($c->config)) {
      $cfg = json_decode($c->config, true);
      if (is_array($cfg) && isset($cfg['threshold'])) $thr = floatval($cfg['threshold']);
    }
    $estimate_url = wp_nonce_url(
      admin_url('admin-post.php?action=fam_campaigns_estimate&cid='.$c->id.'&thr='.$thr),
      'fam_campaigns_estimate_'.$c->id
    );

    echo '<tr>';
    echo '<td>'.$c->id.'</td><td>'.esc_html($c->name).'</td><td>'.esc_html($c->template).'</td><td>'.esc_html($c->status).'</td><td><code>'.esc_html($c->config).'</code></td>';
    echo '<td>
      <a href="'.esc_url($estimate_url).'" class="button button-secondary" style="margin-right:6px">预估可入队</a>
      <form method="post" style="display:inline">'.wp_nonce_field('fam_queue_messages','_wpnonce', true, false).'
      <input type="hidden" name="campaign_id" value="'.$c->id.'">
      <input type="hidden" name="fam_queue_messages" value="1">
      <button class="button">Queue from matches</button></form>
      <form method="post" style="display:inline;margin-left:8px">'.wp_nonce_field('fam_send_now','_wpnonce', true, false).'
      <input type="hidden" name="fam_send_now" value="1">
      <button class="button button-primary">Trigger send</button></form>
    </td>';
    echo '</tr>';
  }
  echo '</tbody></table></div>';
}

// ====== Jobs：分页/筛选/排序 + 运行 + 清空 ======
function fam_render_jobs() {
  if (!current_user_can('manage_options')) return;
  global $wpdb;
  $table = $wpdb->prefix.'fam_jobs';

  $type    = isset($_GET['type'])   ? sanitize_text_field($_GET['type'])   : '';
  $status  = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
  $search  = isset($_GET['s'])      ? trim(wp_unslash($_GET['s']))         : '';
  $orderby = isset($_GET['orderby'])? strtolower($_GET['orderby'])         : 'id';
  $order   = isset($_GET['order'])  ? strtoupper($_GET['order'])           : 'DESC';
  $paged   = max(1, intval($_GET['paged'] ?? 1));
  $per_page= intval($_GET['per_page'] ?? 50);
  if ($per_page < 10)  $per_page = 10;
  if ($per_page > 200) $per_page = 200;

  // 允许的排序字段（对应你当前表字段）
  $allowed_orderby = ['id','job_type','status','retries','updated_at','created_at'];
  if (!in_array($orderby, $allowed_orderby, true)) $orderby = 'id';
  $order = ($order === 'ASC') ? 'ASC' : 'DESC';

  // WHERE
  $where = 'WHERE 1=1';
  $params = [];
  if ($type !== '')   { $where .= ' AND job_type=%s';   $params[] = $type; }
  if ($status !== '') { $where .= ' AND status=%s';     $params[] = $status; }
  if ($search !== '') {
    if (ctype_digit($search)) {
      $where .= ' AND id=%d'; $params[] = intval($search);
    } else {
      $like = '%'.$wpdb->esc_like($search).'%';
      $where .= ' AND (payload LIKE %s OR last_error LIKE %s)'; $params[]=$like; $params[]=$like;
    }
  }

  $total = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table $where", $params));
  $offset = ($paged - 1) * $per_page;
  $rows = $wpdb->get_results($wpdb->prepare(
    "SELECT id, job_type, status, retries, updated_at, payload, last_error FROM $table $where ORDER BY $orderby $order LIMIT %d OFFSET %d",
    array_merge($params, [$per_page, $offset])
  ));
  $total_pages = max(1, (int)ceil($total / $per_page));

  // 基础 URL（保留筛选）
  $base_args = [];
  foreach (['type'=>$type,'status'=>$status,'s'=>$search,'orderby'=>$orderby,'order'=>$order,'per_page'=>$per_page] as $k=>$v) {
    if ($v !== '' && $v !== null) $base_args[$k] = $v;
  }
  $base_url = add_query_arg(array_merge(['page'=>'fam-jobs'], $base_args), admin_url('admin.php'));

  // 顶部操作：Run + Clear
  $run_now_form = '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline;margin-right:8px;">'
    .wp_nonce_field('fam_run_jobs','_wpnonce',true,false)
    .'<input type="hidden" name="action" value="fam_run_jobs"><button class="button">Run Jobs Now</button></form>';

  $clear_url = wp_nonce_url(admin_url('admin-post.php?action=fam_clear_jobs'),'fam_clear_jobs');

  echo '<div class="wrap"><h1 class="wp-heading-inline">Jobs 队列</h1> '.$run_now_form.'
        <a class="button button-secondary" href="'.esc_url($clear_url).'"
           onclick="return confirm(\'确定清空所有 Jobs？此操作不可撤销。\');">清空所有 Jobs</a>
        <hr class="wp-header-end">';

  // 筛选栏
  echo '<form method="get" style="margin:10px 0;">';
  echo '<input type="hidden" name="page" value="fam-jobs">';
  echo '<label>Type: <input type="text" name="type" value="'.esc_attr($type).'" placeholder="crawl_site / gmap_search / ..."></label> ';
  echo '<label>Status: <select name="status"><option value="">(all)</option>';
  foreach (['queued','processing','done','failed'] as $st) {
    echo '<option value="'.esc_attr($st).'" '.selected($status,$st,false).'>'.esc_html($st).'</option>';
  }
  echo '</select></label> ';
  echo '<label>Search: <input type="search" name="s" value="'.esc_attr($search).'" placeholder="id / payload / error"></label> ';
  echo '<label>Per page: <input type="number" name="per_page" min="10" max="200" value="'.esc_attr($per_page).'" style="width:90px;"></label> ';
  echo '<label>Order by: <select name="orderby">';
  foreach (['id','updated_at','job_type','status','retries'] as $ob) {
    echo '<option value="'.esc_attr($ob).'" '.selected($orderby,$ob,false).'>'.$ob.'</option>';
  }
  echo '</select></label> ';
  echo '<select name="order"><option value="DESC" '.selected($order,'DESC',false).'>DESC</option><option value="ASC" '.selected($order,'ASC',false).'>ASC</option></select> ';
  submit_button('筛选','secondary','',false);
  echo '</form>';

  echo '<p>共 <strong>'.$total.'</strong> 条；第 <strong>'.$paged.'</strong> / <strong>'.$total_pages.'</strong> 页。</p>';

  echo '<table class="widefat fixed striped"><thead><tr>
          <th><a href="'.esc_url(add_query_arg(['orderby'=>'id','order'=>$order==='ASC'?'DESC':'ASC'],$base_url)).'">ID</a></th>
          <th>Type</th>
          <th><a href="'.esc_url(add_query_arg(['orderby'=>'status','order'=>$order==='ASC'?'DESC':'ASC'],$base_url)).'">Status</a></th>
          <th>Retries</th>
          <th><a href="'.esc_url(add_query_arg(['orderby'=>'updated_at','order'=>$order==='ASC'?'DESC':'ASC'],$base_url)).'">Updated</a></th>
          <th>Payload</th>
          <th>Error</th>
        </tr></thead><tbody>';

  if (empty($rows)) {
    echo '<tr><td colspan="7">没有数据。</td></tr>';
  } else {
    foreach ($rows as $j) {
      echo '<tr>
      <td>'.intval($j->id).'</td>
      <td>'.esc_html($j->job_type).'</td>
      <td>'.esc_html($j->status).'</td>
      <td>'.intval($j->retries).'</td>
      <td>'.esc_html($j->updated_at).'</td>
      <td style="max-width:480px;word-break:break-all;"><code>'.esc_html($j->payload).'</code></td>
      <td style="max-width:420px;word-break:break-all;color:#a00;"><code>'.esc_html($j->last_error).'</code></td>
      </tr>';
    }
  }
  echo '</tbody></table>';

  // 分页条
  $prev = max(1, $paged-1);
  $next = min($total_pages, $paged+1);
  echo '<div class="tablenav"><div class="tablenav-pages" style="margin-top:10px;">';
  echo '<span class="displaying-num">'.$total.' items</span> ';
  echo '<span class="pagination-links">';
  echo '<a class="first-page button" href="'.esc_url(add_query_arg('paged',1,$base_url)).'">&laquo;</a> ';
  echo '<a class="prev-page button"  href="'.esc_url(add_query_arg('paged',$prev,$base_url)).'">&lsaquo;</a> ';
  echo '<span class="paging-input"> Page '.$paged.' / '.$total_pages.' </span>';
  echo '<a class="next-page button"  href="'.esc_url(add_query_arg('paged',$next,$base_url)).'">&rsaquo;</a> ';
  echo '<a class="last-page button"  href="'.esc_url(add_query_arg('paged',$total_pages,$base_url)).'">&raquo;</a>';
  echo '</span></div></div>';

  echo '</div>';
}

// ====== 清空 Jobs：处理器 + 提示 ======
add_action('admin_post_fam_clear_jobs', function () {
  if (!current_user_can('manage_options')) { wp_die('Insufficient permissions.', 403); }
  check_admin_referer('fam_clear_jobs');
  global $wpdb;
  $table = $wpdb->prefix.'fam_jobs';
  $ok = $wpdb->query("TRUNCATE TABLE `$table`");
  if ($ok === false) {
    $wpdb->query("DELETE FROM `$table`");
    $wpdb->query("ALTER TABLE `$table` AUTO_INCREMENT = 1");
  }
  $redirect = wp_get_referer();
  if (!$redirect) $redirect = admin_url('admin.php?page=fam-jobs');
  $redirect = add_query_arg('fam_notice','jobs_cleared',$redirect);
  wp_safe_redirect($redirect); exit;
});

add_action('admin_notices', function () {
  if (!is_admin() || !isset($_GET['fam_notice']) || $_GET['fam_notice']!=='jobs_cleared') return;
  if (!current_user_can('manage_options')) return;
  echo '<div class="notice notice-success is-dismissible"><p>Jobs 队列表已清空。</p></div>';
});

// Import pages
function fam_render_import() {
  echo '<div class="wrap"><h1>CSV Import</h1><p>Leads columns: company_name, contact_name, email, phone, website, country, industry, notes</p>';
  if (!empty($_POST['fam_do_import_leads']) && check_admin_referer('fam_import_leads')) { fam_handle_csv_upload('leads'); }
  echo '<form method="post" enctype="multipart/form-data">'; wp_nonce_field('fam_import_leads');
  echo '<input type="file" name="csv_file" accept=".csv" required> '; submit_button('Import Leads','primary','fam_do_import_leads'); echo '</form>';

  echo '<hr><p>Products columns: name, keywords(comma), usecase, certs, price_min, price_max</p>';
  if (!empty($_POST['fam_do_import_products']) && check_admin_referer('fam_import_products')) { fam_handle_csv_upload('products'); }
  echo '<form method="post" enctype="multipart/form-data">'; wp_nonce_field('fam_import_products');
  echo '<input type="file" name="csv_file" accept=".csv" required> '; submit_button('Import Products','secondary','fam_do_import_products'); echo '</form></div>';
}

// CSV upload
function fam_handle_csv_upload($type='leads') {
  if (empty($_FILES['csv_file']['tmp_name'])) { echo '<div class="error"><p>No file selected.</p></div>'; return; }
  $fh = fopen($_FILES['csv_file']['tmp_name'], 'r'); if (!$fh) { echo '<div class="error"><p>Failed to open file.</p></div>'; return; }
  $header = fgetcsv($fh); if (!$header) { echo '<div class="error"><p>Unable to read header.</p></div>'; fclose($fh); return; }
  $header = array_map('trim', $header);
  $count=0; $inserted=0; $skipped=0;
  global $wpdb;
  if ($type==='leads') {
    $table = $wpdb->prefix.'fam_leads';
    while (($row=fgetcsv($fh))!==false) {
      $count++; $data = array_combine($header, $row); if(!$data){$skipped++;continue;}
      $company = sanitize_text_field($data['company_name'] ?? ''); $email = sanitize_email($data['email'] ?? '');
      $phone = sanitize_text_field($data['phone'] ?? ''); $website = esc_url_raw($data['website'] ?? '');
      $country = sanitize_text_field($data['country'] ?? ''); $industry = sanitize_text_field($data['industry'] ?? '');
      $cname = sanitize_text_field($data['contact_name'] ?? ''); $notes = sanitize_textarea_field($data['notes'] ?? '');
      if (!$company && !$email) { $skipped++; continue; }
      $exists=false;
      if ($email) $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE email=%s LIMIT 1", $email));
      if (!$exists && $company && $website) $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE company_name=%s AND website=%s LIMIT 1", $company, $website));
      if ($exists) { $skipped++; continue; }
      $wpdb->insert($table, ['company_name'=>$company,'contact_name'=>$cname,'email'=>$email,'phone'=>$phone,'website'=>$website,'country'=>$country,'industry'=>$industry,'notes'=>$notes,'source'=>'csv','status'=>'new','consent'=>'unknown','unsub_token'=>fam_hash_token(($email?:$company).'|'.time()),'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);
      $wpdb->insert_id ? $inserted++ : $skipped++;
    }
  } else {
    $table = $wpdb->prefix.'fam_products';
    while (($row=fgetcsv($fh))!==false) {
      $count++; $data = array_combine($header, $row); if(!$data){$skipped++;continue;}
      $name = sanitize_text_field($data['name'] ?? ''); if (!$name) { $skipped++; continue; }
      $kw = array_values(array_filter(array_map('trim', explode(',', sanitize_text_field($data['keywords'] ?? '')))));
      $usecase = sanitize_text_field($data['usecase'] ?? ''); $certs = sanitize_text_field($data['certs'] ?? '');
      $pmin = floatval($data['price_min'] ?? 0); $pmax = floatval($data['price_max'] ?? 0);
      $wpdb->insert($table, ['name'=>$name,'keywords'=>json_encode($kw),'usecase'=>$usecase,'certs'=>$certs,'price_min'=>$pmin,'price_max'=>$pmax]);
      $wpdb->insert_id ? $inserted++ : $skipped++;
    }
  }
  fclose($fh);
  printf('<div class="updated"><p>Import finished: total %d, inserted %d, skipped %d.</p></div>', $count, $inserted, $skipped);
}



/* ======== FAM Leads: Queue Monitor / Queue Settings / Email Hits (merged patch, non-destructive) ======== */

if (!function_exists('fam_admin_register_queue_pages')) {
  function fam_admin_register_queue_pages() {
    if (!current_user_can('manage_options')) return;
    add_submenu_page('fam-leads', 'Queue Monitor', 'Queue Monitor', 'manage_options', 'fam-queue', 'fam_admin_render_queue_monitor');
    add_submenu_page('fam-leads', 'Queue Settings', 'Queue Settings', 'manage_options', 'fam-queue-settings', 'fam_admin_render_queue_settings');
    add_submenu_page('fam-leads', 'Email Hits', 'Email Hits', 'manage_options', 'fam-email-export', 'fam_admin_render_email_export');
  }
  add_action('admin_menu', 'fam_admin_register_queue_pages');
}

if (!function_exists('fam_admin_render_queue_monitor')) {
function fam_admin_render_queue_monitor() {
  if (!current_user_can('manage_options')) return;
  global $wpdb;
  $table = $wpdb->prefix.'fam_jobs';

  $running = (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE status='running' AND (lease_until IS NULL OR lease_until>UTC_TIMESTAMP())");
  $failed  = (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE status='failed'");
  $queued  = (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE status='queued'");
  $processed24 = (int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE finished_at>=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)");
  $avg_dur = (float)$wpdb->get_var("SELECT AVG(TIMESTAMPDIFF(SECOND, started_at, finished_at)) FROM $table WHERE finished_at IS NOT NULL AND started_at IS NOT NULL AND finished_at>=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)");
  $avg_dur = $avg_dur ? round($avg_dur,1) : 0;

  echo '<div class="wrap"><h1>Queue Monitor</h1>';
  echo '<p>Running: <strong>'.$running.'</strong> | Queued: <strong>'.$queued.'</strong> | Failed: <strong>'.$failed.'</strong> | Processed(24h): <strong>'.$processed24.
       '</strong> | Avg Duration (s,24h): <strong>'.$avg_dur.'</strong></p>';

  echo '<h2>Operations</h2>';
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline;margin-right:8px;">';
  wp_nonce_field('fam_leads_run_now');
  echo '<input type="hidden" name="action" value="fam_leads_run_now"><button class="button button-primary">Run Jobs Now</button></form>';

  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:inline;margin-right:8px;">';
  wp_nonce_field('fam_leads_kill_stale');
  echo '<input type="hidden" name="action" value="fam_leads_kill_stale"><button class="button">Clean Stale Leases</button></form>';

  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:10px;">';
  wp_nonce_field('fam_leads_job_ops');
  echo '<input type="hidden" name="action" value="fam_leads_job_ops">';
  echo '<label>Job ID: <input type="number" name="job_id" min="1" required style="width:120px;"></label> ';
  echo '<select name="op"><option value="retry_failed">Retry (failed)</option><option value="kill_running">Kill (running)</option></select> ';
  echo '<button class="button">Go</button></form>';

  echo '<p style="margin-top:14px;"><a class="button" href="'.esc_url(admin_url('admin.php?page=fam-jobs')).'">Open Jobs table</a></p>';
  echo '</div>';
}}
if (!function_exists('fam_admin_render_queue_settings')) {
function fam_admin_render_queue_settings() {
  if (!current_user_can('manage_options')) return;

  if (isset($_POST['fam_queue_save'])) {
    check_admin_referer('fam_queue_settings');
    update_option('fam_leads_concurrency',            intval($_POST['fam_leads_concurrency'] ?? 3));
    update_option('fam_leads_type_buckets',           sanitize_text_field($_POST['fam_leads_type_buckets'] ?? ''));
    update_option('fam_leads_batch_size',             intval($_POST['fam_leads_batch_size'] ?? 5));
    update_option('fam_leads_lease_seconds',          intval($_POST['fam_leads_lease_seconds'] ?? 90));
    update_option('fam_leads_max_pages_per_site',     intval($_POST['fam_leads_max_pages_per_site'] ?? 8));
    update_option('fam_leads_timeout_default',        intval($_POST['fam_leads_timeout_default'] ?? 60));
    update_option('fam_leads_max_retries',            intval($_POST['fam_leads_max_retries'] ?? 4));
    update_option('fam_leads_user_agent',             sanitize_text_field($_POST['fam_leads_user_agent'] ?? ''));
    update_option('fam_leads_email_domain_whitelist', sanitize_text_field($_POST['fam_leads_email_domain_whitelist'] ?? ''));
    update_option('fam_leads_email_domain_blacklist', sanitize_text_field($_POST['fam_leads_email_domain_blacklist'] ?? ''));
    update_option('fam_leads_http_timeout',           intval($_POST['fam_leads_http_timeout'] ?? 10));
    update_option('fam_leads_http_redirection',       intval($_POST['fam_leads_http_redirection'] ?? 5));
    echo '<div class="updated"><p>Queue settings saved.</p></div>';
  }

  $conc   = (int)get_option('fam_leads_concurrency', defined('FAM_LEADS_DEFAULT_CONCURRENCY')?FAM_LEADS_DEFAULT_CONCURRENCY:3);
  $buckets= esc_attr(get_option('fam_leads_type_buckets',''));
  $batch  = (int)get_option('fam_leads_batch_size',5);
  $lease  = (int)get_option('fam_leads_lease_seconds',90);
  $maxp   = (int)get_option('fam_leads_max_pages_per_site',8);
  $tout   = (int)get_option('fam_leads_timeout_default',60);
  $retry  = (int)get_option('fam_leads_max_retries',4);
  $ua     = esc_attr(get_option('fam_leads_user_agent', defined('FAM_LEADS_DEFAULT_UA')?FAM_LEADS_DEFAULT_UA:'FAM-LeadsBot/0.1'));
  $wl     = esc_attr(get_option('fam_leads_email_domain_whitelist',''));
  $bl     = esc_attr(get_option('fam_leads_email_domain_blacklist',''));
  $http_t = (int)get_option('fam_leads_http_timeout',10);
  $http_r = (int)get_option('fam_leads_http_redirection',5);

  echo '<div class="wrap"><h1>Queue Settings</h1><form method="post">';
  wp_nonce_field('fam_queue_settings');
  echo '<table class="form-table">';
  echo '<tr><th>Global Concurrency</th><td><input type="number" name="fam_leads_concurrency" value="'.esc_attr($conc).'" min="1" style="width:120px;"></td></tr>';
  echo '<tr><th>Type Buckets</th><td><input type="text" name="fam_leads_type_buckets" value="'.esc_attr($buckets).'" class="regular-text"> <p class="description">e.g. crawl_site:2,parse_email:3</p></td></tr>';
  echo '<tr><th>Batch Size per Run</th><td><input type="number" name="fam_leads_batch_size" value="'.esc_attr($batch).'" min="1" style="width:120px;"></td></tr>';
  echo '<tr><th>Lease Seconds</th><td><input type="number" name="fam_leads_lease_seconds" value="'.esc_attr($lease).'" min="30" style="width:120px;"></td></tr>';
  echo '<tr><th>Max Pages per Site</th><td><input type="number" name="fam_leads_max_pages_per_site" value="'.esc_attr($maxp).'" min="1" style="width:120px;"></td></tr>';
  echo '<tr><th>Default Timeout (sec)</th><td><input type="number" name="fam_leads_timeout_default" value="'.esc_attr($tout).'" min="10" style="width:120px;"></td></tr>';
  echo '<tr><th>Max Retries</th><td><input type="number" name="fam_leads_max_retries" value="'.esc_attr($retry).'" min="0" style="width:120px;"></td></tr>';
  echo '<tr><th>User-Agent</th><td><input type="text" name="fam_leads_user_agent" value="'.esc_attr($ua).'" class="regular-text"></td></tr>';
  echo '<tr><th>Email Domain Whitelist</th><td><input type="text" name="fam_leads_email_domain_whitelist" value="'.esc_attr($wl).'" class="regular-text"><p class="description">comma separated</p></td></tr>';
  echo '<tr><th>Email Domain Blacklist</th><td><input type="text" name="fam_leads_email_domain_blacklist" value="'.esc_attr($bl).'" class="regular-text"><p class="description">comma separated</p></td></tr>';
  echo '<tr><th>HTTP Timeout</th><td><input type="number" name="fam_leads_http_timeout" value="'.esc_attr($http_t).'" min="5" style="width:120px;"></td></tr>';
  echo '<tr><th>HTTP Redirection</th><td><input type="number" name="fam_leads_http_redirection" value="'.esc_attr($http_r).'" min="0" style="width:120px;"></td></tr>';
  echo '</table>';
  submit_button('Save Settings', 'primary', 'fam_queue_save');
  echo '</form></div>';
}}
if (!function_exists('fam_admin_render_email_export')) {
function fam_admin_render_email_export() {
  if (!current_user_can('manage_options')) return;
  echo '<div class="wrap"><h1>Email Hits Export</h1>';
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
  wp_nonce_field('fam_leads_export_emails');
  echo '<input type="hidden" name="action" value="fam_leads_export_emails">';
  echo '<label>Format: <select name="format"><option value="csv">CSV</option><option value="json">JSON</option></select></label> ';
  submit_button('Export','secondary','',false);
  echo '</form></div>';
}}
/* --- admin-post handlers --- */
if (!function_exists('fam_admin_post_run_now')) {
function fam_admin_post_run_now() {
  if (!current_user_can('manage_options')) wp_die('forbidden');
  check_admin_referer('fam_leads_run_now');
  if (class_exists('FAM_Leads_Jobs')) {
    FAM_Leads_Jobs::reclaim_stale_leases();
    FAM_Leads_Jobs::run_worker_once((int)get_option('fam_leads_batch_size',5));
  }
  wp_redirect(admin_url('admin.php?page=fam-queue&fam_msg=run')); exit;
}}
if (!function_exists('fam_admin_post_kill_stale')) {
function fam_admin_post_kill_stale() {
  if (!current_user_can('manage_options')) wp_die('forbidden');
  check_admin_referer('fam_leads_kill_stale');
  if (class_exists('FAM_Leads_Jobs')) {
    FAM_Leads_Jobs::reclaim_stale_leases();
  }
  wp_redirect(admin_url('admin.php?page=fam-queue&fam_msg=stale')); exit;
}}
if (!function_exists('fam_admin_post_job_ops')) {
function fam_admin_post_job_ops() {
  if (!current_user_can('manage_options')) wp_die('forbidden');
  check_admin_referer('fam_leads_job_ops');
  $op = sanitize_text_field($_POST['op'] ?? '');
  $id = intval($_POST['job_id'] ?? 0);
  if ($id && class_exists('FAM_Leads_Jobs')) {
    if ($op === 'retry_failed') FAM_Leads_Jobs::retry_failed($id);
    if ($op === 'kill_running') FAM_Leads_Jobs::force_kill($id);
  }
  wp_redirect(admin_url('admin.php?page=fam-queue&fam_msg=op')); exit;
}}
if (!function_exists('fam_admin_post_export_emails')) {
function fam_admin_post_export_emails() {
  if (!current_user_can('manage_options')) wp_die('forbidden');
  check_admin_referer('fam_leads_export_emails');
  global $wpdb;
  $table = $wpdb->prefix.'fam_emails';
  $rows = $wpdb->get_results("SELECT domain,email,source_page,source_type,confidence,created_at FROM $table ORDER BY created_at DESC", ARRAY_A);
  $format = isset($_POST['format']) ? sanitize_text_field($_POST['format']) : 'csv';
  if ($format === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename=fam-emails.json');
    echo wp_json_encode($rows);
    exit;
  } else {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=fam-emails.csv');
    $out = fopen('php://output', 'w');
    fputcsv($out, array('domain','email','source_page','source_type','confidence','created_at'));
    foreach ($rows as $r) fputcsv($out, $r);
    fclose($out);
    exit;
  }
}}
add_action('admin_post_fam_leads_run_now','fam_admin_post_run_now');
add_action('admin_post_fam_leads_kill_stale','fam_admin_post_kill_stale');
add_action('admin_post_fam_leads_job_ops','fam_admin_post_job_ops');
add_action('admin_post_fam_leads_export_emails','fam_admin_post_export_emails');

/* ======== end of patch ======== */


/* ===== FAM Leads: Deletion helpers & handlers (merged patch) ===== */

/** current admin url (for referer) */
if (!function_exists('fam_leads_current_admin_url')) {
    function fam_leads_current_admin_url() {
        $scheme = is_ssl() ? 'https://' : 'http://';
        $host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $uri    = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        return $scheme . $host . $uri;
    }
}

/** resolve table (emails/leads) */
if (!function_exists('fam_leads_resolve_table_by_key')) {
    function fam_leads_resolve_table_by_key($key) {
        global $wpdb;
        $key = $key ? sanitize_key($key) : 'emails';
        if ($key === 'leads') {
            $leads = $wpdb->prefix . 'fam_leads';
            $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $leads));
            return $exists ? $leads : ($wpdb->prefix . 'fam_emails');
        }
        return $wpdb->prefix . 'fam_emails';
    }
}

/** single delete link builder */
if (!function_exists('fam_leads_email_delete_link')) {
    function fam_leads_email_delete_link($id, $label = '删除', $table_key = 'emails') {
        $id = (int)$id;
        $args = array(
            'action' => 'fam_leads_delete_row',
            'id'     => $id,
            'table'  => sanitize_key($table_key),
            '_wp_http_referer' => urlencode(fam_leads_current_admin_url()),
        );
        $url = add_query_arg($args, admin_url('admin-post.php'));
        $url = wp_nonce_url($url, 'fam_leads_delete_row_' . $id);
        return '<a href="' . esc_url($url) . '" class="button-link delete" onclick="return confirm(\'确定删除？此操作不可恢复\')">' . esc_html($label) . '</a>';
    }
}

/** bulk form helpers */
if (!function_exists('fam_leads_bulk_form_open')) {
    function fam_leads_bulk_form_open($table_key = 'emails') {
        $action_url = add_query_arg(array('action' => 'fam_leads_bulk_delete', 'table' => sanitize_key($table_key)), admin_url('admin-post.php'));
        echo '<form method="post" action="' . esc_url($action_url) . '">';
        wp_nonce_field('fam_leads_bulk_delete');
    }
}
if (!function_exists('fam_leads_bulk_form_close')) {
    function fam_leads_bulk_form_close() { echo '</form>'; }
}

/** admin notice after deletion */
if (!function_exists('fam_leads_admin_delete_notice_printed')) {
    function fam_leads_admin_delete_notice_printed() { return false; }
}
add_action('admin_notices', function () {
    if (!is_admin()) return;
    if (!current_user_can('manage_options')) return;
    if (empty($_GET['fl_msg'])) return;
    static $printed = false;
    if ($printed) return;
    $printed = true;
    $msg = sanitize_text_field($_GET['fl_msg']);
    $cnt = isset($_GET['fl_count']) ? (int) $_GET['fl_count'] : 0;
    $class = ($msg === 'deleted') ? 'notice-success' : 'notice-error';
    $text  = ($msg === 'deleted') ? sprintf('已删除 %d 条记录。', $cnt) : '删除失败或未找到记录。';
    echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($text) . '</p></div>';
}, 1);

/** single delete handler (priority 1 to override broken ones) */
add_action('admin_post_fam_leads_delete_row', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
    $id    = isset($_GET['id']) ? absint($_GET['id']) : 0;
    $table = isset($_GET['table']) ? sanitize_key($_GET['table']) : 'emails';
    if (!$id) wp_die('Missing id', 400);
    check_admin_referer('fam_leads_delete_row_' . $id);

    global $wpdb;
    $table_name = fam_leads_resolve_table_by_key($table);
    $deleted = $wpdb->delete($table_name, array('id' => $id), array('%d'));

    $ref = wp_get_referer();
    if (isset($_GET['_wp_http_referer'])) {
        $r = urldecode((string)$_GET['_wp_http_referer']);
        if ($r) $ref = $r;
    }
    $fallback = admin_url('admin.php?page=fam-leads-emails');
    $dest = $ref ? $ref : $fallback;
    $dest = add_query_arg(array('fl_msg' => $deleted ? 'deleted' : 'error', 'fl_count' => $deleted ? 1 : 0), $dest);
    wp_safe_redirect($dest);
    exit;
}, 1);

/** bulk delete handler (priority 1) */
add_action('admin_post_fam_leads_bulk_delete', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
    check_admin_referer('fam_leads_bulk_delete');
    $table = isset($_GET['table']) ? sanitize_key($_GET['table']) : 'emails';
    $ids   = isset($_POST['ids']) ? (array) $_POST['ids'] : array();
    $ids   = array_map('absint', $ids);
    $ids   = array_values(array_filter($ids));

    global $wpdb;
    $table_name = fam_leads_resolve_table_by_key($table);
    $count = 0;
    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = $wpdb->prepare("DELETE FROM $table_name WHERE id IN ($placeholders)", $ids);
        $res = $wpdb->query($sql);
        $count = (int)$res;
    }

    $ref = wp_get_referer();
    $fallback = admin_url('admin.php?page=fam-leads-emails');
    $dest = $ref ? $ref : $fallback;
    $dest = add_query_arg(array('fl_msg' => 'deleted', 'fl_count' => $count), $dest);
    wp_safe_redirect($dest);
    exit;
}, 1);

// ===== FAM Leads: merge-fix for delete/update (admin-post + admin-ajax) =====
if (!defined('ABSPATH')) exit;

/** 解析要操作的表：默认 leads，可传 table=emails */
if (!function_exists('fam_leads_table_from_req')) {
    function fam_leads_table_from_req($default = 'leads') {
        global $wpdb;
        $key = isset($_REQUEST['table']) ? sanitize_key($_REQUEST['table']) : $default;
        if ($key === 'emails') return $wpdb->prefix.'fam_emails';
        $table = $wpdb->prefix.'fam_leads';
        // 若 leads 表不存在则回退到 emails（避免空白）
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        return $exists ? $table : ($wpdb->prefix.'fam_emails');
    }
}

/** 公共删除实现：支持单条和批量 */
if (!function_exists('fam_leads_do_delete_ids')) {
    function fam_leads_do_delete_ids($ids, $table) {
        global $wpdb;
        $ids = array_map('absint', (array)$ids);
        $ids = array_values(array_filter($ids));
        if (!$ids) return 0;
        if (count($ids) === 1) {
            $wpdb->delete($table, array('id' => $ids[0]), array('%d'));
            return (int)$wpdb->rows_affected;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = $wpdb->prepare("DELETE FROM $table WHERE id IN ($placeholders)", $ids);
        $res = $wpdb->query($sql);
        return (int)$res;
    }
}

/** —— 单条/批量删除：admin-post */
if (!has_action('admin_post_fam_delete_lead')) {
add_action('admin_post_fam_delete_lead', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
    // 接受 POST/GET，兼容你现有表单与 fetch
    $nonce = isset($_REQUEST['_wpnonce']) ? $_REQUEST['_wpnonce'] : '';
    if (!wp_verify_nonce($nonce, 'fam_delete_lead')) wp_die('Bad nonce', 400);

    $ids = array();
    if (isset($_REQUEST['ids'])) $ids = (array) $_REQUEST['ids'];
    if (isset($_REQUEST['id']))  $ids[] = $_REQUEST['id'];

    $table = fam_leads_table_from_req('leads');
    $count = fam_leads_do_delete_ids($ids, $table);

    $ref = wp_get_referer();
    if ($ref) {
        $dest = add_query_arg(array('fl_msg' => ($count>0?'deleted':'error'), 'fl_count' => $count), $ref);
        wp_safe_redirect($dest);
        exit;
    }
    status_header(200);
    echo $count>0 ? 'OK' : 'ERR';
    exit;
}, 1); }

/** —— 单条/批量删除：admin-ajax（JS 走 ajaxurl 时会触发这里） */
if (!has_action('wp_ajax_fam_delete_lead')) {
add_action('wp_ajax_fam_delete_lead', function () {
    if (!current_user_can('manage_options')) wp_send_json_error(array('message'=>'forbidden'), 403);
    check_ajax_referer('fam_delete_lead'); // 支持 _ajax_nonce 或 _wpnonce
    $ids = array();
    if (isset($_POST['ids'])) $ids = (array) $_POST['ids'];
    if (isset($_POST['id']))  $ids[] = $_POST['id'];
    $table = fam_leads_table_from_req('leads');
    $count = fam_leads_do_delete_ids($ids, $table);
    if ($count>0) wp_send_json_success(array('deleted'=>$count));
    wp_send_json_error(array('deleted'=>0), 200);
}, 1); }

/** —— 行内保存：admin-post */
if (!has_action('admin_post_fam_update_lead')) {
add_action('admin_post_fam_update_lead', function () {
    if (!current_user_can('manage_options')) wp_die('Forbidden', 403);
    $nonce = isset($_REQUEST['_wpnonce']) ? $_REQUEST['_wpnonce'] : '';
    if (!wp_verify_nonce($nonce, 'fam_update_lead')) wp_die('Bad nonce', 400);

    $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
    if (!$id) wp_die('Missing id', 400);

    $allowed = array('email','phone','industry','status','company','website','region');
    $data = array(); $fmt = array();
    foreach ($allowed as $k) {
        if (isset($_POST[$k])) {
            $v = wp_unslash($_POST[$k]);
            $data[$k] = ($k==='email') ? sanitize_email($v) : sanitize_text_field($v);
            $fmt[] = '%s';
        }
    }
    if (!$data) {
        $ref = wp_get_referer() ?: admin_url('admin.php?page=fam-leads-list');
        wp_safe_redirect($ref); exit;
    }

    global $wpdb;
    $table = fam_leads_table_from_req('leads');
    $wpdb->update($table, $data, array('id'=>$id), $fmt, array('%d'));

    $ref = wp_get_referer() ?: admin_url('admin.php?page=fam-leads-list');
    wp_safe_redirect($ref); exit;
}, 1); }

/** —— 行内保存：admin-ajax */
if (!has_action('wp_ajax_fam_update_lead')) {
add_action('wp_ajax_fam_update_lead', function () {
    if (!current_user_can('manage_options')) wp_send_json_error(array('message'=>'forbidden'), 403);
    check_ajax_referer('fam_update_lead');

    $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
    if (!$id) wp_send_json_error(array('message'=>'missing id'), 400);

    $allowed = array('email','phone','industry','status','company','website','region');
    $data = array(); $fmt = array();
    foreach ($allowed as $k) {
        if (isset($_POST[$k])) {
            $v = wp_unslash($_POST[$k]);
            $data[$k] = ($k==='email') ? sanitize_email($v) : sanitize_text_field($v);
            $fmt[] = '%s';
        }
    }
    if (!$data) wp_send_json_success(array('updated'=>0)); // 无改动也返回成功

    global $wpdb;
    $table = fam_leads_table_from_req('leads');
    $ok = $wpdb->update($table, $data, array('id'=>$id), $fmt, array('%d'));
    if ($ok === false) wp_send_json_error(array('message'=>$wpdb->last_error), 500);
    wp_send_json_success(array('updated'=> (int)$ok));
}, 1); }

/** —— (可选) 在 admin 页注入一次全局 nonce（如你现有 JS 需要） */
add_action('admin_footer', function () {
    if (!current_user_can('manage_options')) return;
    // 仅注入一次，避免重复
    static $printed = false; if ($printed) return; $printed = true;
    ?>
    <script>
    window.famLeadsAjax = window.famLeadsAjax || {
        ajaxurl: '<?php echo esc_js(admin_url('admin-ajax.php')); ?>',
        deleteNonce: '<?php echo esc_js(wp_create_nonce('fam_delete_lead')); ?>',
        updateNonce: '<?php echo esc_js(wp_create_nonce('fam_update_lead')); ?>'
    };
    </script>
    <?php
}, 99);

// ===== end merge-fix =====

/* ===== End of deletion patch ===== */

// ===== FAM Leads: safe render helpers for jobs list (append only) =====
if (!defined('ABSPATH')) exit;

// --- normalize any error/value to safe string for DB ---
if (!function_exists('fam_jobs_normalize_error')) {
    function fam_jobs_normalize_error($e, $limit = 1000) {
        if (is_wp_error($e)) {
            $e = $e->get_error_code() . ': ' . $e->get_error_message();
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


/** 把任意值（WP_Error/array/object/json-string）规整为字符串 */
if (!function_exists('fam_leads_stringify')) {
    function fam_leads_stringify($v) {
        if (is_wp_error($v)) {
            return $v->get_error_code() . ': ' . $v->get_error_message();
        }
        if (is_array($v) || is_object($v)) {
            return wp_json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        // 若是看起来像 JSON，尝试 decode 再 re-encode 保证稳定
        if (is_string($v) && strlen($v) && ($v[0] === '{' || $v[0] === '[')) {
            $arr = json_decode($v, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return wp_json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        return (string)$v;
    }
}

/** UTF-8 安全截断（优先 mb_*） */
if (!function_exists('fam_leads_truncate')) {
    function fam_leads_truncate($s, $limit = 200) {
        $s = (string)$s;
        if (function_exists('mb_strlen')) {
            if (mb_strlen($s, 'UTF-8') > $limit) {
                return mb_substr($s, 0, $limit, 'UTF-8') . '…';
            }
            return $s;
        }
        return (strlen($s) > $limit) ? substr($s, 0, $limit) . '…' : $s;
    }
}

/** 渲染 Error 单元格：任何类型都可传入 */
if (!function_exists('fam_leads_render_error_cell')) {
    function fam_leads_render_error_cell($err, $limit = 200) {
        $safe = fam_leads_stringify($err);
        $safe = fam_leads_truncate($safe, $limit);
        // 使用 <code> 包裹更易读
        return '<code>' . esc_html($safe) . '</code>';
    }
}

/** 渲染 Payload 单元格（可读的 JSON 一行化） */
if (!function_exists('fam_leads_render_payload_cell')) {
    function fam_leads_render_payload_cell($payload, $limit = 240) {
        $safe = fam_leads_stringify($payload);
        return '<code>' . esc_html(fam_leads_truncate($safe, $limit)) . '</code>';
    }
}
// ===== end helpers =====


// ===== admin_post handlers for Products (append-only, no breaking changes) =====
add_action('admin_init', function(){
  // Ensure table exists (no-op if already there)
  global $wpdb;
  $table = $wpdb->prefix.'fam_products';
  $wpdb->query("CREATE TABLE IF NOT EXISTS $table (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name varchar(255), keywords text, usecase text, certs text,
    price_min decimal(20,4) NULL, price_max decimal(20,4) NULL,
    created_at datetime DEFAULT CURRENT_TIMESTAMP, updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
});

function fam_products_safe_redirect() {
  $fallback = admin_url('admin.php?page=fam-products');
  $ref = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw($_SERVER['HTTP_REFERER']) : '';
  wp_safe_redirect($ref ?: $fallback);
  exit;
}

add_action('admin_post_fam_delete_product', function(){
  if (!current_user_can('manage_options')) wp_die('Forbidden');
  check_admin_referer('fam_delete_product');
  global $wpdb;
  $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
  if ($id) {
    $table = $wpdb->prefix.'fam_products';
    $wpdb->delete($table, ['id'=>$id], ['%d']);
  }
  fam_products_safe_redirect();
});

add_action('admin_post_fam_update_product', function(){
  if (!current_user_can('manage_options')) wp_die('Forbidden');
  check_admin_referer('fam_update_product');
  global $wpdb;
  $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
  if ($id) {
    $table = $wpdb->prefix.'fam_products';
    $data = [
      'name'      => fam_safe_text($_POST['name'] ?? ''),
      'keywords'  => fam_safe_text($_POST['keywords'] ?? ''),
      'usecase'   => fam_safe_text($_POST['usecase'] ?? ''),
      'certs'     => fam_safe_text($_POST['certs'] ?? ''),
      'price_min' => is_numeric($_POST['price_min'] ?? '') ? (float)$_POST['price_min'] : null,
      'price_max' => is_numeric($_POST['price_max'] ?? '') ? (float)$_POST['price_max'] : null,
      'updated_at'=> current_time('mysql'),
    ];
    $wpdb->update($table, $data, ['id'=>$id]);
  }
  fam_products_safe_redirect();
});
