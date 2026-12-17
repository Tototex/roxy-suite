<?php
namespace RoxyST;

if (!defined('ABSPATH')) exit;

class CPT {
  const POST_TYPE = 'roxy_showing';
  private static bool $is_generating_schedule = false;

  public static function init(): void {
    add_action('init', [__CLASS__, 'register']);
    add_action('add_meta_boxes', [__CLASS__, 'metaboxes']);
    add_action('save_post_' . self::POST_TYPE, [__CLASS__, 'save'], 10, 2);
    add_filter('manage_edit-' . self::POST_TYPE . '_columns', [__CLASS__, 'admin_columns']);
    add_action('manage_' . self::POST_TYPE . '_posts_custom_column', [__CLASS__, 'render_admin_column'], 10, 2);
    add_action('pre_get_posts', [__CLASS__, 'filter_admin_list']);
    add_filter('views_edit-' . self::POST_TYPE, [__CLASS__, 'admin_views']);
    add_filter('manage_edit-' . self::POST_TYPE . '_sortable_columns', [__CLASS__, 'sortable_admin_columns']);
    add_action('restrict_manage_posts', [__CLASS__, 'render_admin_filter_state']);
    add_filter('post_row_actions', [__CLASS__, 'row_actions'], 10, 2);
    add_action('admin_action_roxy_duplicate_weekend', [__CLASS__, 'handle_duplicate_weekend']);
    add_action('admin_notices', [__CLASS__, 'admin_notices']);
    add_action('admin_notices', [__CLASS__, 'duration_input_notice']);
    add_action('admin_notices', [__CLASS__, 'render_admin_tabs']);
    add_action('admin_footer-edit.php', [__CLASS__, 'render_multi_day_event_action']);
  }

  public static function register(): void {
    $labels = [
      'name' => 'Roxy Showings',
      'singular_name' => 'Roxy Showing',
      'menu_name' => 'Roxy Showings',
      'all_items' => 'Roxy Showings',
      'add_new_item' => 'Add New Showing',
      'edit_item' => 'Edit Showing',
      'new_item' => 'New Showing',
      'view_item' => 'View Showing',
      'search_items' => 'Search Roxy Showings',
    ];

    register_post_type(self::POST_TYPE, [
      'labels' => $labels,
      'public' => true,
      'has_archive' => true,
      'rewrite' => ['slug' => 'showings'],
      'supports' => ['title', 'editor', 'thumbnail', 'excerpt'],
      'menu_icon' => 'dashicons-tickets-alt',
      'show_in_rest' => true,
      'show_in_menu' => false,
    ]);

    register_taxonomy('roxy_show_type', self::POST_TYPE, [
      'label' => 'Show Type',
      'public' => true,
      'rewrite' => ['slug' => 'show-type'],
      'show_in_rest' => true,
      'hierarchical' => true,
    ]);
  }

  public static function metaboxes(): void {
    add_meta_box(
      'roxy_showing_details',
      'Showing Details',
      [__CLASS__, 'render_metabox'],
      self::POST_TYPE,
      'normal',
      'high'
    );
  }

  public static function render_admin_tabs(): void {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen) {
      return;
    }

    $showings_screen = $screen->id === 'edit-' . self::POST_TYPE;
    $events_screen = in_array($screen->id, ['edit-' . Events::POST_TYPE, Events::POST_TYPE], true);
    if (!$showings_screen && !$events_screen) return;

    echo '<nav class="nav-tab-wrapper" style="margin:12px 0 16px;">';
    echo '<a href="' . esc_url(admin_url('edit.php?post_type=' . self::POST_TYPE)) . '" class="nav-tab' . ($showings_screen ? ' nav-tab-active' : '') . '">Showings</a>';
    echo '<a href="' . esc_url(admin_url('edit.php?post_type=' . Events::POST_TYPE)) . '" class="nav-tab' . ($events_screen ? ' nav-tab-active' : '') . '">Multi-day Events</a>';
    echo '<a href="' . esc_url(admin_url('admin.php?page=roxy-show-tickets&tab=settings')) . '" class="nav-tab">Settings</a>';
    echo '</nav>';
  }

  public static function render_multi_day_event_action(): void {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->id !== 'edit-' . self::POST_TYPE) return;

    $url = admin_url('post-new.php?post_type=' . Events::POST_TYPE);
    echo '<script>(function(){var add=document.querySelector(".wrap .page-title-action");if(!add)return;var link=document.createElement("a");link.className="page-title-action";link.href=' . wp_json_encode($url) . ';link.textContent="Add Multi-day Event";add.insertAdjacentElement("afterend",link)})();</script>';
  }

  public static function render_metabox($post): void {
    wp_nonce_field('roxy_showing_save', 'roxy_showing_nonce');

    $pending_schedule = json_decode((string) get_post_meta($post->ID, '_roxy_pending_schedule', true), true);
    $is_new_showing = self::is_new_showing($post) || !empty($pending_schedule);
    $schedule_rows = is_array($pending_schedule) && $pending_schedule ? $pending_schedule : ($is_new_showing ? self::default_schedule_rows() : []);
    $use_schedule_builder = $is_new_showing;

    $schedule_error = (string) get_post_meta($post->ID, '_roxy_schedule_error', true);
    if ($schedule_error !== '') {
      echo '<div class="notice notice-error inline"><p><strong>Schedule not saved.</strong> ' . esc_html($schedule_error) . ' Your schedule rows are retained below. Correct the conflict and save again.</p></div>';
    }

    $start = get_post_meta($post->ID, '_roxy_start', true);
    $duration_minutes = get_post_meta($post->ID, '_roxy_duration_minutes', true);
    $capacity_raw = get_post_meta($post->ID, '_roxy_capacity', true);
    $capacity = ($capacity_raw === '' || $capacity_raw === null) ? Settings::get_default_capacity() : (int) $capacity_raw;
    $profile = get_post_meta($post->ID, '_roxy_pricing_profile', true) ?: 'movie_evening';

    $live_label_1 = get_post_meta($post->ID, '_roxy_live_label_1', true) ?: 'General Admission';
    $live_price_1 = get_post_meta($post->ID, '_roxy_live_price_1', true);
    $live_label_2 = get_post_meta($post->ID, '_roxy_live_label_2', true) ?: 'VIP';
    $live_price_2 = get_post_meta($post->ID, '_roxy_live_price_2', true);
    $live_future_price_1 = get_post_meta($post->ID, '_roxy_live_future_price_1', true);
    $live_change_at_1 = get_post_meta($post->ID, '_roxy_live_change_at_1', true);
    $live_future_price_2 = get_post_meta($post->ID, '_roxy_live_future_price_2', true);
    $live_change_at_2 = get_post_meta($post->ID, '_roxy_live_change_at_2', true);
    $trailer_url = get_post_meta($post->ID, '_roxy_trailer_url', true);

    $general_price = Settings::get_price('general_price', 12);
    $discount_price = Settings::get_price('discount_price', 8);
    $matinee_price = Settings::get_price('matinee_price', 8);

    $p_adult = (int) get_post_meta($post->ID, '_roxy_pid_adult', true);
    $p_discount = (int) get_post_meta($post->ID, '_roxy_pid_discount', true);
    $p_matinee = (int) get_post_meta($post->ID, '_roxy_pid_matinee', true);
    $p_live1 = (int) get_post_meta($post->ID, '_roxy_pid_live1', true);
    $p_live2 = (int) get_post_meta($post->ID, '_roxy_pid_live2', true);
    $p_sub = (int) get_post_meta($post->ID, '_roxy_pid_subscriber', true);

    $stats = Sales::get_showing_stats((int) $post->ID);
    $remaining = Capacity::remaining_seats_for_showing((int) $post->ID);

    echo '<style>.roxy-grid{display:grid;grid-template-columns:180px 1fr;gap:10px;align-items:center;max-width:860px}.roxy-grid input[type=text],.roxy-grid input[type=number],.roxy-grid input[type=url],.roxy-grid input[type=datetime-local],.roxy-grid select{width:100%}.roxy-help{grid-column:1/-1;color:#666;font-size:12px}.roxy-schedule-wrap{grid-column:1/-1;max-width:860px}.roxy-schedule-wrap[hidden]{display:none!important}.roxy-checkbox-row{display:flex;align-items:center;gap:8px}</style>';
    echo '<div class="roxy-grid">';

    echo '<label for="roxy_start"><strong>Start (local time)</strong></label>';
    echo '<input id="roxy_start" name="roxy_start" type="datetime-local" value="' . esc_attr($start) . '"' . ($use_schedule_builder ? ' disabled' : '') . '>';

    echo '<label for="roxy_duration_minutes"><strong>Duration (minutes)</strong></label>';
    echo '<div><input id="roxy_duration_minutes" name="roxy_duration_minutes" type="number" min="1" max="10080" step="1" value="' . esc_attr((string) $duration_minutes) . '"><p class="description">No authoritative movie runtime or showing-end feed is available in this site code. Enter a verified duration to keep sales open through the end; without one, the existing start-time cutoff applies.</p></div>';

    if ($is_new_showing) {
      echo '<label for="roxy_use_schedule_builder"><strong>Schedule Builder</strong></label>';
      echo '<div class="roxy-checkbox-row"><label><input id="roxy_use_schedule_builder" name="roxy_use_schedule_builder" type="checkbox" value="1" ' . checked($use_schedule_builder, true, false) . '> Use Schedule Builder</label><span class="description">When enabled, the Start field above is ignored and one showing is created for each schedule row below.</span></div>';
    }

    echo '<label for="roxy_capacity"><strong>Capacity</strong></label>';
    echo '<input id="roxy_capacity" name="roxy_capacity" type="number" min="0" step="1" value="' . esc_attr((string) $capacity) . '">';

    echo '<label for="roxy_pricing_profile"><strong>Pricing Profile</strong></label>';
    echo '<select id="roxy_pricing_profile" name="roxy_pricing_profile">';
    $profiles = [
      'movie_evening' => sprintf('Movie — Evening (General $%s / Discount $%s)', wc_format_localized_price($general_price), wc_format_localized_price($discount_price)),
      'movie_matinee' => sprintf('Movie — Matinee (Everyone $%s)', wc_format_localized_price($matinee_price)),
      'live_event'    => 'Live Event (Tiered)',
      'free_event'    => 'Free Event (No Tickets)',
    ];
    foreach ($profiles as $k => $label) {
      echo '<option value="' . esc_attr($k) . '" ' . selected($profile, $k, false) . '>' . esc_html($label) . '</option>';
    }
    if ($is_new_showing) {
      echo '<option value="__roxy_multi_day_event__">Multi-day / Marathon — create grouped event</option>';
    }
    echo '</select>';

    if ($is_new_showing) {
      echo '<div class="roxy-help">For a marathon or event with multiple screenings, choose <strong>Multi-day / Marathon</strong> here to open the grouped event builder. It creates one event page while keeping each screening&#8217;s tickets and capacity separate.</div>';
    }

    // Notes — one shown at a time based on profile; initial display set by PHP to avoid flash
    echo '<div class="roxy-help" id="roxy-ticket-products-note" style="display:' . ($profile === 'free_event' ? 'none' : '') . '"><strong>Note:</strong> Ticket products are auto-created/updated when you save this showing. Global defaults can be edited under <a href="' . esc_url(admin_url('admin.php?page=roxy-show-tickets')) . '">Show Tickets → Settings</a>.</div>';
    echo '<div class="roxy-help" id="roxy-free-event-note" style="display:' . ($profile === 'free_event' ? '' : 'none') . '"><strong>Free Event:</strong> No ticket products will be created. This showing appears in the public listing with &ldquo;Free Admission&rdquo; shown instead of a ticket form. Any previously created ticket products for this showing will be trashed on save.</div>';
    echo '<script>document.addEventListener("DOMContentLoaded",function(){var sel=document.getElementById("roxy_pricing_profile");var live=document.getElementById("roxy-live-tier-fields");var tNote=document.getElementById("roxy-ticket-products-note");var fNote=document.getElementById("roxy-free-event-note");if(!sel)return;function upd(){var v=sel.value;if(v==="__roxy_multi_day_event__"){window.location.href=' . wp_json_encode(admin_url('post-new.php?post_type=' . Events::POST_TYPE)) . ';return;}if(live)live.style.display=(v==="live_event")?"contents":"none";if(tNote)tNote.style.display=(v==="free_event")?"none":"";if(fNote)fNote.style.display=(v==="free_event")?"":"none";}sel.addEventListener("change",upd);upd();});</script>';

    // Live tier fields — wrapped so JS can show/hide as a group; display:contents keeps them in the parent grid
    echo '<div id="roxy-live-tier-fields" style="display:' . ($profile === 'live_event' ? 'contents' : 'none') . '">';
    echo '<label><strong>Live Tier 1 Label</strong></label>';
    echo '<input name="roxy_live_label_1" type="text" value="' . esc_attr($live_label_1) . '">';

    echo '<label><strong>Live Tier 1 Price</strong></label>';
    echo '<input name="roxy_live_price_1" type="number" min="0" step="0.01" value="' . esc_attr((string) $live_price_1) . '">';

    echo '<label><strong>Live Tier 1 Future Price</strong></label>';
    echo '<input name="roxy_live_future_price_1" type="number" min="0" step="0.01" value="' . esc_attr((string) $live_future_price_1) . '">';

    echo '<label><strong>Live Tier 1 Price Change At</strong></label>';
    echo '<input name="roxy_live_change_at_1" type="datetime-local" value="' . esc_attr((string) $live_change_at_1) . '">';

    echo '<label><strong>Live Tier 2 Label</strong></label>';
    echo '<input name="roxy_live_label_2" type="text" value="' . esc_attr($live_label_2) . '">';

    echo '<label><strong>Live Tier 2 Price</strong></label>';
    echo '<input name="roxy_live_price_2" type="number" min="0" step="0.01" value="' . esc_attr((string) $live_price_2) . '">';

    echo '<label><strong>Live Tier 2 Future Price</strong></label>';
    echo '<input name="roxy_live_future_price_2" type="number" min="0" step="0.01" value="' . esc_attr((string) $live_future_price_2) . '">';

    echo '<label><strong>Live Tier 2 Price Change At</strong></label>';
    echo '<input name="roxy_live_change_at_2" type="datetime-local" value="' . esc_attr((string) $live_change_at_2) . '">';
    echo '</div>'; // #roxy-live-tier-fields

    echo '<label><strong>Trailer / Media URL</strong></label>';
    echo '<input name="roxy_trailer_url" type="url" placeholder="https://www.youtube.com/watch?v=..." value="' . esc_attr((string) $trailer_url) . '">';
    echo '<div class="roxy-help">Optional. Supports YouTube or Vimeo embeds on the public event page.</div>';
    echo '<div class="roxy-help" style="margin-top:8px"><strong>YouTube Trailer Search</strong> — <a id="roxy-youtube-trailer-search" href="https://www.youtube.com/results?search_query=trailer" target="_blank" rel="noopener">Search YouTube for trailer</a></div>';
    echo '<script>(function(){function titleValue(){var field=document.querySelector("#title, textarea.editor-post-title__input, input.editor-post-title__input");if(field)return (field.value||"").trim();if(window.wp&&wp.data){return (wp.data.select("core/editor").getEditedPostAttribute("title")||"").trim();}return "";}function update(){var link=document.getElementById("roxy-youtube-trailer-search"),title=titleValue();if(!link)return;link.textContent=title?"Search YouTube for " + title + " trailer":"Search YouTube for trailer";link.href="https://www.youtube.com/results?search_query="+encodeURIComponent((title?title+" ":"")+"trailer");}function bind(){update();var field=document.querySelector("#title, textarea.editor-post-title__input, input.editor-post-title__input");if(field)field.addEventListener("input",update);if(window.wp&&wp.data)wp.data.subscribe(update);}document.addEventListener("DOMContentLoaded",bind);setTimeout(bind,500);})();</script>';

    if (class_exists('\\RoxySocial\\Admin')) {
      \RoxySocial\Admin::render_showing_media_picker((int) $post->ID);
    }

    if ($is_new_showing) {
      echo '<div id="roxy-schedule-builder-wrap" class="roxy-schedule-wrap"' . ($use_schedule_builder ? '' : ' hidden') . '>';
      echo '<div class="roxy-help" style="margin-top:12px;padding-top:12px;border-top:1px solid #e5e5e5"><strong>Schedule Builder</strong> — Saving this new showing will create one separate showing for each row below. Default rows auto-fill the next Friday, Saturday, and Sunday block, but you can change or remove any row.</div>';
      $default_anchor = self::default_schedule_rows()[0]['date'] ?? '';
      echo '<p style="margin:10px 0"><label for="roxy_schedule_anchor" style="font-weight:600;margin-right:8px">Opening Friday</label><input id="roxy_schedule_anchor" type="date" value="' . esc_attr($default_anchor) . '"> <span class="description">Used by Reset to Default Weekend. Defaults to the next Friday.</span></p>';
      echo '<table class="widefat striped" id="roxy-schedule-builder"><thead><tr><th style="width:34%">Date</th><th style="width:22%">Time</th><th style="width:28%">Pricing Profile</th><th style="width:16%">Action</th></tr></thead><tbody>';
      foreach ($schedule_rows as $index => $row) {
        echo self::render_schedule_row($index, $row['date'], $row['time'], $row['profile']);
      }
      echo '</tbody></table>';
      echo '<p style="margin-top:10px"><button type="button" class="button" id="roxy-add-schedule-row">Add Showing Time</button> <button type="button" class="button" id="roxy-reset-schedule">Reset to Default Weekend</button></p>';
      echo '<p class="description">Tip: Friday and Saturday default to Evening pricing. Sunday defaults to Matinee pricing, but every row can be changed.</p>';
      echo '</div>';
      echo '<script>document.addEventListener("DOMContentLoaded",function(){var table=document.querySelector("#roxy-schedule-builder tbody");var wrap=document.getElementById("roxy-schedule-builder-wrap");var toggle=document.getElementById("roxy_use_schedule_builder");var startField=document.getElementById("roxy_start");var anchorField=document.getElementById("roxy_schedule_anchor");if(!table||!toggle||!startField||!wrap){return;}var addBtn=document.getElementById("roxy-add-schedule-row");var resetBtn=document.getElementById("roxy-reset-schedule");var nextIndex=table.querySelectorAll("tr").length;var defaults=' . wp_json_encode(self::default_schedule_rows()) . ';var template=' . wp_json_encode(self::render_schedule_row('__INDEX__', '', '19:30', 'movie_evening')) . ';function updateMode(){var useBuilder=!!toggle.checked;startField.disabled=useBuilder;wrap.hidden=!useBuilder;}function bindRemove(scope){(scope.matches&&scope.matches(".roxy-remove-schedule-row")?[scope]:scope.querySelectorAll?scope.querySelectorAll(".roxy-remove-schedule-row"):[]).forEach(function(btn){btn.onclick=function(){var rows=table.querySelectorAll("tr");if(rows.length<=1){return;}var row=btn.closest("tr");if(row){row.remove();}};});}function addRow(dateVal,timeVal,profileVal){var html=template.replace(/__INDEX__/g,String(nextIndex++));var holder=document.createElement("tbody");holder.innerHTML=html;var row=holder.querySelector("tr");if(!row){return;}var d=row.querySelector("input[type=date]");if(d&&dateVal){d.value=dateVal;}var t=row.querySelector("input[type=time]");if(t&&timeVal){t.value=timeVal;}var s=row.querySelector("select");if(s&&profileVal){s.value=profileVal;}table.appendChild(row);bindRemove(row);}function addDays(base,days){var d=new Date(base.getTime());d.setDate(d.getDate()+days);return d;}function fmtDate(d){var m=String(d.getMonth()+1).padStart(2,"0");var day=String(d.getDate()).padStart(2,"0");return d.getFullYear()+"-"+m+"-"+day;}function weekendRows(anchor){if(anchor){var parts=anchor.split("-");if(parts.length===3){var base=new Date(parseInt(parts[0],10),parseInt(parts[1],10)-1,parseInt(parts[2],10));if(!isNaN(base.getTime())){return [{date:fmtDate(base),time:"19:30",profile:"movie_evening"},{date:fmtDate(addDays(base,1)),time:"19:30",profile:"movie_evening"},{date:fmtDate(addDays(base,2)),time:"14:30",profile:"movie_matinee"}];}}}return defaults;}function resetDefaults(){table.innerHTML="";weekendRows(anchorField&&anchorField.value?anchorField.value:"").forEach(function(row){addRow(row.date,row.time,row.profile);});}bindRemove(document);toggle.addEventListener("change",updateMode);updateMode();if(addBtn){addBtn.addEventListener("click",function(){addRow(anchorField&&anchorField.value?anchorField.value:"","19:30","movie_evening");});}if(resetBtn){resetBtn.addEventListener("click",function(){resetDefaults();});}if(anchorField){anchorField.addEventListener("change",function(){if(table.querySelectorAll("tr").length===0){resetDefaults();}});}});</script>';
    }

    $products = [
      'General' => $p_adult,
      'Discount' => $p_discount,
      'Matinee' => $p_matinee,
      'Live 1' => $p_live1,
      'Live 2' => $p_live2,
      'Subscriber' => $p_sub,
    ];
    $links = [];
    foreach ($products as $label => $pid) {
      if ($pid > 0 && get_post_type($pid) === 'product') {
        $links[] = esc_html($label) . ' #' . (int) $pid . ' — <a href="' . esc_url(get_edit_post_link($pid, '')) . '">Edit Product</a>';
      } else {
        $links[] = esc_html($label) . ' — not created yet';
      }
    }
    echo '<div class="roxy-help"><strong>Ticket Products</strong>: ' . implode(' | ', $links) . '</div>';
    echo '<div class="roxy-help">Need to browse ticket products in WooCommerce? <a href="' . esc_url(admin_url('edit.php?post_type=product&roxy_st_show_tickets=1')) . '">Show Ticket Products</a></div>';

    echo '<div class="roxy-help" style="margin-top:10px;padding-top:10px;border-top:1px solid #e5e5e5"><strong>Showing Sales Dashboard</strong></div>';
    echo '<div style="grid-column:1/-1;display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;max-width:860px">';
    echo self::dashboard_card('Sold', number_format_i18n((int) ($stats['sold_qty'] ?? 0)));
    echo self::dashboard_card('Remaining', is_null($remaining) ? 'Unlimited' : number_format_i18n((int) $remaining));
    $checked_in = Tickets::count_checked_in_for_showing((int) $post->ID);
    $not_checked_in = max(0, (int) ($stats['sold_qty'] ?? 0) - $checked_in);
    echo self::dashboard_card('Orders', number_format_i18n((int) ($stats['order_count'] ?? 0)));
    echo self::dashboard_card('Gross Revenue', wc_price((float) ($stats['gross_revenue'] ?? 0)));
    echo self::dashboard_card('Refunds', wc_price((float) ($stats['refunded_revenue'] ?? 0)));
    echo self::dashboard_card('Net Revenue', wc_price((float) ($stats['net_revenue'] ?? 0)));
    echo self::dashboard_card('Subscriber Seats', number_format_i18n((int) ($stats['subscriber_qty'] ?? 0)));
    echo self::dashboard_card('Checked In', number_format_i18n((int) $checked_in));
    echo self::dashboard_card('Not Yet Checked In', number_format_i18n((int) $not_checked_in));
    echo '</div>';

    if (!empty($stats['ticket_types']) && is_array($stats['ticket_types'])) {
      echo '<div style="grid-column:1/-1;max-width:860px">';
      echo '<table class="widefat striped" style="max-width:860px"><thead><tr><th>Ticket Type</th><th>Sold</th><th>Gross Revenue</th></tr></thead><tbody>';
      foreach ($stats['ticket_types'] as $row) {
        echo '<tr>';
        echo '<td>' . esc_html((string) ($row['label'] ?? 'Ticket')) . '</td>';
        echo '<td>' . number_format_i18n((int) ($row['qty'] ?? 0)) . '</td>';
        echo '<td>' . wp_kses_post(wc_price((float) ($row['revenue'] ?? 0))) . '</td>';
        echo '</tr>';
      }
      echo '</tbody></table>';
      echo '</div>';
    }

    echo '</div>';
  }



  public static function filter_admin_list($query): void {
    if (!is_admin() || !$query instanceof \WP_Query || !$query->is_main_query()) {
      return;
    }

    global $pagenow;
    if ($pagenow !== 'edit.php') {
      return;
    }

    $post_type = isset($_GET['post_type']) ? sanitize_key((string) $_GET['post_type']) : '';
    if ($post_type !== self::POST_TYPE) {
      return;
    }

    $filter = self::get_admin_filter();

    $cutoff = current_time('Y-m-d') . 'T00:00';

    if ($filter === 'past') {
      $query->set('meta_query', [[
        'key' => '_roxy_start',
        'value' => $cutoff,
        'compare' => '<',
        'type' => 'CHAR',
      ]]);
    } elseif ($filter === 'upcoming') {
      $query->set('meta_query', [
        'relation' => 'OR',
        [
          'key' => '_roxy_start',
          'value' => $cutoff,
          'compare' => '>=',
          'type' => 'CHAR',
        ],
        [
          'key' => '_roxy_start',
          'compare' => 'NOT EXISTS',
        ],
        [
          'key' => '_roxy_start',
          'value' => '',
          'compare' => '=',
        ],
      ]);
    }

    // The default list order follows showing time. Respect explicit WordPress
    // sort requests so the Date and Start headers actually change the query.
    $orderby = sanitize_key((string) $query->get('orderby'));
    if ($orderby === '' || $orderby === 'roxy_start') {
      $requested_order = strtoupper((string) $query->get('order'));
      if (!in_array($requested_order, ['ASC', 'DESC'], true)) {
        $requested_order = $filter === 'past' ? 'DESC' : 'ASC';
      }
      $query->set('orderby', 'meta_value');
      $query->set('meta_key', '_roxy_start');
      $query->set('order', $requested_order);
    } elseif ($orderby === 'date') {
      $query->set('meta_key', '');
    }
  }

  public static function admin_views(array $views): array {
    $base_url = admin_url('edit.php?post_type=' . self::POST_TYPE);
    $current = self::get_admin_filter();

    $custom = [];
    foreach ([
      'upcoming' => 'Active / Upcoming',
      'past' => 'Past / Archived',
      'all' => 'All',
    ] as $key => $label) {
      $args = [];
      if ($key !== 'upcoming') {
        $args['roxy_show_filter'] = $key;
      }
      if (!empty($_GET['s'])) {
        $args['s'] = sanitize_text_field(wp_unslash((string) $_GET['s']));
      }
      $url = add_query_arg($args, $base_url);
      $class = $current === $key ? ' class="current" aria-current="page"' : '';
      $custom[$key] = '<a href="' . esc_url($url) . '"' . $class . '>' . esc_html($label) . '</a>';
    }

    if (isset($views['all'])) {
      unset($views['all']);
    }

    return $custom + $views;
  }

  public static function sortable_admin_columns(array $columns): array {
    $columns['roxy_start'] = 'roxy_start';
    return $columns;
  }

  public static function render_admin_filter_state(string $post_type): void {
    if ($post_type !== self::POST_TYPE || self::get_admin_filter() === 'upcoming') {
      return;
    }

    // Core's search form otherwise drops the custom Past/All view parameter.
    echo '<input type="hidden" name="roxy_show_filter" value="' . esc_attr(self::get_admin_filter()) . '">';
  }

  private static function get_admin_filter(): string {
    $filter = isset($_GET['roxy_show_filter']) ? sanitize_key((string) $_GET['roxy_show_filter']) : 'upcoming';
    if (!in_array($filter, ['upcoming', 'past', 'all'], true)) {
      $filter = 'upcoming';
    }
    return $filter;
  }

  public static function save(int $post_id, $post): void {
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (self::$is_generating_schedule) return;
    if (!isset($_POST['roxy_showing_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['roxy_showing_nonce'])), 'roxy_showing_save')) return;
    if (!current_user_can('edit_post', $post_id)) return;
    foreach (['roxy_live_change_at_1', 'roxy_live_change_at_2'] as $change_field) {
      if (isset($_POST[$change_field]) && !is_scalar($_POST[$change_field])) {
        set_transient('roxy_st_invalid_start_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
        return;
      }
    }

    $capacity_raw = array_key_exists('roxy_capacity', $_POST)
      ? wp_unslash($_POST['roxy_capacity'])
      : get_post_meta($post_id, '_roxy_capacity', true);
    if ($capacity_raw === '' || $capacity_raw === null) $capacity_raw = Settings::get_default_capacity();
    $capacity_text = is_scalar($capacity_raw) ? trim((string) $capacity_raw) : '';
    $capacity = preg_match('/^(?:0|[1-9][0-9]*)$/D', $capacity_text)
      ? filter_var($capacity_text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
      : false;
    if ($capacity === false) {
      set_transient('roxy_st_capacity_conflict_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
      return;
    }
    $default_profile = isset($_POST['roxy_pricing_profile']) ? sanitize_key($_POST['roxy_pricing_profile']) : 'movie_evening';

    $shared_meta = [
      '_roxy_capacity' => $capacity,
      '_roxy_live_label_1' => sanitize_text_field($_POST['roxy_live_label_1'] ?? 'General Admission'),
      '_roxy_live_price_1' => sanitize_text_field($_POST['roxy_live_price_1'] ?? ''),
      '_roxy_live_label_2' => sanitize_text_field($_POST['roxy_live_label_2'] ?? 'VIP'),
      '_roxy_live_price_2' => sanitize_text_field($_POST['roxy_live_price_2'] ?? ''),
      '_roxy_live_future_price_1' => sanitize_text_field($_POST['roxy_live_future_price_1'] ?? ''),
      '_roxy_live_change_at_1' => isset($_POST['roxy_live_change_at_1']) && is_scalar($_POST['roxy_live_change_at_1']) ? sanitize_text_field(wp_unslash((string) $_POST['roxy_live_change_at_1'])) : '',
      '_roxy_live_future_price_2' => sanitize_text_field($_POST['roxy_live_future_price_2'] ?? ''),
      '_roxy_live_change_at_2' => isset($_POST['roxy_live_change_at_2']) && is_scalar($_POST['roxy_live_change_at_2']) ? sanitize_text_field(wp_unslash((string) $_POST['roxy_live_change_at_2'])) : '',
      '_roxy_trailer_url' => esc_url_raw($_POST['roxy_trailer_url'] ?? ''),
    ];

    $saved_duration = (string) get_post_meta($post_id, '_roxy_duration_minutes', true);
    if (preg_match('/^[1-9][0-9]{0,4}$/D', $saved_duration) && (int) $saved_duration <= 10080) {
      $shared_meta['_roxy_duration_minutes'] = (string) (int) $saved_duration;
    }

    if (array_key_exists('roxy_duration_minutes', $_POST)) {
      $duration_input = wp_unslash($_POST['roxy_duration_minutes']);
      $duration_is_scalar = is_scalar($duration_input);
      $duration_raw = $duration_is_scalar ? trim(sanitize_text_field((string) $duration_input)) : '';
      if ($duration_is_scalar && $duration_raw === '') {
        // Blank is optional for legacy records; preserve an existing valid value,
        // but do not nag on ordinary edits when no duration has been entered.
        if (preg_match('/^[1-9][0-9]{0,4}$/D', $saved_duration) && (int) $saved_duration <= 10080) {
          set_transient('roxy_st_invalid_duration_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
        }
      } elseif (preg_match('/^[1-9][0-9]{0,4}$/D', $duration_raw) && (int) $duration_raw <= 10080) {
        $shared_meta['_roxy_duration_minutes'] = (string) (int) $duration_raw;
      } else {
        set_transient('roxy_st_invalid_duration_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
      }
    }

    $use_schedule_builder = !empty($_POST['roxy_use_schedule_builder']);
    $schedule_rows = null;
    $start = '';
    foreach (['_roxy_live_change_at_1', '_roxy_live_change_at_2'] as $change_key) {
      if ($shared_meta[$change_key] === '') continue;
      $shared_meta[$change_key] = self::validated_local_datetime($shared_meta[$change_key]);
      if ($shared_meta[$change_key] === null) {
        set_transient('roxy_st_invalid_start_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
        return;
      }
    }
    if ($use_schedule_builder) {
      $schedule_rows = self::sanitize_schedule_rows($_POST, $default_profile);
      if ($schedule_rows === false) {
        set_transient('roxy_st_invalid_start_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
        return;
      }
    } else {
      $start = isset($_POST['roxy_start']) ? sanitize_text_field(wp_unslash($_POST['roxy_start'])) : '';
      if ($start !== '') {
        $start = self::validated_local_datetime($start);
        if ($start === null) {
          set_transient('roxy_st_invalid_start_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
          return;
        }
      }
    }

    if (!self::save_capacity_with_seat_lock($post_id, (int) $shared_meta['_roxy_capacity'])) {
      set_transient('roxy_st_capacity_conflict_' . get_current_user_id(), 1, MINUTE_IN_SECONDS);
      return;
    }
    unset($shared_meta['_roxy_capacity']);
    foreach ($shared_meta as $meta_key => $meta_value) {
      update_post_meta($post_id, $meta_key, $meta_value);
    }

    if ($use_schedule_builder) {
      if (!empty($schedule_rows)) {
        // Keep the submitted rows available if a room conflict rolls back generation.
        update_post_meta($post_id, '_roxy_pending_schedule', json_encode($schedule_rows));
        $first = array_shift($schedule_rows);
        $saved = self::save_start_with_room_lock($post_id, (string) $first['start'], static function () use ($post_id, $first, $post, $schedule_rows, $shared_meta, $capacity) {
          update_post_meta($post_id, '_roxy_start', $first['start']);
          update_post_meta($post_id, '_roxy_pricing_profile', $first['profile']);
          if ((string) get_post_meta($post_id, '_roxy_start', true) !== (string) $first['start']) return new \WP_Error('showing_start_write', 'The first scheduled showing time could not be verified.');

          if ((string) get_post_meta($post_id, '_roxy_schedule_generated', true) !== '1') {
            $created = self::create_additional_showings_from_schedule($post_id, $post, $schedule_rows, $shared_meta + ['_roxy_capacity' => $capacity]);
            if (is_wp_error($created)) return $created;
            update_post_meta($post_id, '_roxy_schedule_generated', '1');
            if ((string) get_post_meta($post_id, '_roxy_schedule_generated', true) !== '1') return new \WP_Error('showing_schedule_write', 'The generated schedule could not be verified.');
          }
          return true;
        });
        if (!$saved) {
          if ((string) get_post_meta($post_id, '_roxy_schedule_error', true) === '') {
            update_post_meta($post_id, '_roxy_schedule_error', 'One or more scheduled showings could not be created.');
          }
          return;
        }
        delete_post_meta($post_id, '_roxy_pending_schedule');
        delete_post_meta($post_id, '_roxy_schedule_error');
        return;
      }
    }

    delete_post_meta($post_id, '_roxy_schedule_generated');
    $write_start = static function () use ($post_id, $start, $default_profile) {
      update_post_meta($post_id, '_roxy_start', $start);
      update_post_meta($post_id, '_roxy_pricing_profile', $default_profile);
      return (string) get_post_meta($post_id, '_roxy_start', true) === $start;
    };
    $saved = $start === '' ? $write_start() : self::save_start_with_room_lock($post_id, $start, $write_start);
    if ($saved) {
      delete_post_meta($post_id, '_roxy_pending_schedule');
      delete_post_meta($post_id, '_roxy_schedule_error');
    }
  }

  private static function save_start_with_room_lock(int $post_id, string $start, callable $write): bool {
    if (!function_exists('roxy_eb_with_showing_time_lock')) return $write() === true;
    $result = roxy_eb_with_showing_time_lock($start, $post_id, $write);
    if (is_wp_error($result)) {
      set_transient('roxy_st_room_conflict_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS);
      if (get_post_meta($post_id, '_roxy_pending_schedule', true) !== '') {
        update_post_meta($post_id, '_roxy_schedule_error', $result->get_error_message());
      }
      return false;
    }
    return $result === true;
  }

  /** Serialize capacity edits with checkout and refuse limits below current occupancy. */
  private static function save_capacity_with_seat_lock(int $showing_id, int $capacity): bool {
    if ($showing_id <= 0 || $capacity < 0 || !class_exists(Issuance::class) || !class_exists(Reservations::class)) return false;
    try {
      return (new Issuance([], 'walkup:' . $showing_id))->run(static function (Issuance $writer) use ($showing_id, $capacity): bool {
        $reserved = Reservations::quantity_for_showing($showing_id);
        $walkups = $writer->member_walkup_quantity($showing_id);
        if ($reserved < 0 || $walkups < 0 || $reserved > PHP_INT_MAX - $walkups || $capacity < $reserved + $walkups) return false;
        $writer->post_meta($showing_id, '_roxy_capacity', $capacity);
        return (string) $writer->post_meta_value($showing_id, '_roxy_capacity') === (string) $capacity;
      }) === true;
    } catch (\Throwable $error) {
      return false;
    }
  }


  public static function row_actions(array $actions, $post): array {
    if (!($post instanceof \WP_Post) || $post->post_type !== self::POST_TYPE) {
      return $actions;
    }

    $start = (string) get_post_meta((int) $post->ID, '_roxy_start', true);
    if (!$start || !self::weekend_anchor_from_start($start)) {
      return $actions;
    }

    $url = wp_nonce_url(
      admin_url('admin.php?action=roxy_duplicate_weekend&post_id=' . (int) $post->ID),
      'roxy_duplicate_weekend_' . (int) $post->ID
    );

    $actions['roxy_duplicate_weekend'] = '<a href="' . esc_url($url) . '">Duplicate Weekend</a>' ;
    return $actions;
  }

  public static function handle_duplicate_weekend(): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_die('You do not have permission to duplicate weekends.');
    }

    $post_id = isset($_GET['post_id']) ? (int) $_GET['post_id'] : 0;
    if ($post_id <= 0) {
      wp_safe_redirect(admin_url('edit.php?post_type=' . self::POST_TYPE . '&roxy_dup_weekend=invalid'));
      exit;
    }

    check_admin_referer('roxy_duplicate_weekend_' . $post_id);

    $post = get_post($post_id);
    if (!$post || $post->post_type !== self::POST_TYPE) {
      wp_safe_redirect(admin_url('edit.php?post_type=' . self::POST_TYPE . '&roxy_dup_weekend=invalid'));
      exit;
    }

    $source_start = (string) get_post_meta($post_id, '_roxy_start', true);
    $anchor = self::weekend_anchor_from_start($source_start);
    if (!$anchor) {
      wp_safe_redirect(admin_url('edit.php?post_type=' . self::POST_TYPE . '&roxy_dup_weekend=unsupported'));
      exit;
    }

    $weekend_posts = self::find_weekend_posts((string) $post->post_title, $anchor);
    if (empty($weekend_posts)) {
      wp_safe_redirect(admin_url('edit.php?post_type=' . self::POST_TYPE . '&roxy_dup_weekend=notfound'));
      exit;
    }

    $next_anchor = $anchor->modify('+7 days');
    $existing_next = self::find_weekend_posts((string) $post->post_title, $next_anchor);
    if (!empty($existing_next)) {
      wp_safe_redirect(admin_url('edit.php?post_type=' . self::POST_TYPE . '&roxy_dup_weekend=exists'));
      exit;
    }

    $created = 0;
    $new_post_ids = [];
    foreach ($weekend_posts as $source) {
      $new_post_id = self::duplicate_showing_to_next_weekend((int) $source->ID);
      if ($new_post_id > 0) {
        $created++;
        $new_post_ids[] = $new_post_id;
      }
    }

    // The duplicate helper copies _roxy_start after wp_insert_post fires save_post.
    // Generate the social campaign only after the complete new weekend exists.
    if ($new_post_ids && class_exists('\\RoxySocial\\Campaigns')) {
      \RoxySocial\Campaigns::generate_for_showing((int) $new_post_ids[0]);
    }

    $url = add_query_arg([
      'post_type' => self::POST_TYPE,
      'roxy_dup_weekend' => $created > 0 ? 'success' : 'failed',
      'roxy_dup_weekend_created' => $created,
    ], admin_url('edit.php'));
    wp_safe_redirect($url);
    exit;
  }

  public static function admin_notices(): void {
    if (!is_admin()) {
      return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->post_type !== self::POST_TYPE) {
      return;
    }

    $status = isset($_GET['roxy_dup_weekend']) ? sanitize_key((string) $_GET['roxy_dup_weekend']) : '';
    if ($status === '') {
      return;
    }

    $messages = [
      'success' => ['updated', sprintf('%d showings created for next weekend.', (int) ($_GET['roxy_dup_weekend_created'] ?? 0))],
      'exists' => ['notice notice-warning', 'Next weekend already exists for this title. No duplicate showings were created.'],
      'unsupported' => ['notice notice-warning', 'Duplicate Weekend is only available for Friday, Saturday, or Sunday showings.'],
      'notfound' => ['notice notice-warning', 'Could not locate the source weekend showings for this title.'],
      'invalid' => ['notice notice-error', 'Duplicate Weekend could not be completed.'],
      'failed' => ['notice notice-error', 'No showings were created. Please try again.'],
    ];

    if (!isset($messages[$status])) {
      return;
    }

    [$class, $message] = $messages[$status];
    echo '<div class="' . esc_attr($class) . '"><p>' . esc_html($message) . '</p></div>';
  }

  public static function duration_input_notice(): void {
    $user_id = get_current_user_id();
    if ($user_id <= 0) return;
    $duration_invalid = (bool) get_transient('roxy_st_invalid_duration_' . $user_id);
    $start_invalid = (bool) get_transient('roxy_st_invalid_start_' . $user_id);
    $room_conflict = (string) get_transient('roxy_st_room_conflict_' . $user_id);
    $capacity_conflict = (bool) get_transient('roxy_st_capacity_conflict_' . $user_id);
    if (!$duration_invalid && !$start_invalid && $room_conflict === '' && !$capacity_conflict) return;
    if ($duration_invalid) delete_transient('roxy_st_invalid_duration_' . $user_id);
    if ($start_invalid) delete_transient('roxy_st_invalid_start_' . $user_id);
    if ($room_conflict !== '') delete_transient('roxy_st_room_conflict_' . $user_id);
    if ($capacity_conflict) delete_transient('roxy_st_capacity_conflict_' . $user_id);
    echo '<div class="notice notice-error"><p>';
    if ($capacity_conflict) echo 'Capacity could not be saved because current reservations or walk-up admissions could not be verified, or the new capacity is below seats already committed. No other settings from this submission were saved. ';
    if ($duration_invalid) echo 'Duration must be a whole number from 1 to 10,080 minutes. The submitted value was rejected; any previously saved duration was preserved. ';
    if ($start_invalid) echo 'Each showing must use a valid local calendar date and 24-hour time. The schedule was not saved; previously saved showing dates and shared settings were preserved.';
    if ($room_conflict !== '') echo esc_html($room_conflict);
    echo '</p></div>';
  }

  public static function admin_columns(array $columns): array {
    $out = [];
    foreach ($columns as $key => $label) {
      $out[$key] = $label;
      if ($key === 'title') {
        $out['roxy_start'] = 'Start';
        $out['roxy_runtime'] = 'Runtime / sales end';
        $out['roxy_sold'] = 'Sold';
        $out['roxy_remaining'] = 'Remaining';
        $out['roxy_revenue'] = 'Revenue';
      }
    }
    return $out;
  }

  public static function render_admin_column(string $column, int $post_id): void {
    if (!in_array($column, ['roxy_start', 'roxy_runtime', 'roxy_sold', 'roxy_remaining', 'roxy_revenue'], true)) {
      return;
    }

    if ($column === 'roxy_start') {
      $start = self::validated_local_datetime((string) get_post_meta($post_id, '_roxy_start', true));
      if ($start === null) {
        echo '&mdash;';
      } else {
        $timestamp = (new \DateTimeImmutable($start, wp_timezone()))->getTimestamp();
        echo esc_html(wp_date('M j, Y g:ia', $timestamp, wp_timezone()));
      }
      return;
    }

    if ($column === 'roxy_runtime') {
      $duration_raw = (string) get_post_meta($post_id, '_roxy_duration_minutes', true);
      if ($duration_raw === '') {
        echo '<span class="description">Not set — sales close at start</span>';
        return;
      }
      $end = Eligibility::showing_end_timestamp($post_id);
      if ($end === null) {
        echo '<strong>Invalid — sales closed</strong>';
        return;
      }
      echo esc_html((string) (int) $duration_raw . ' min · ends ' . wp_date('M j, Y g:ia', $end));
      return;
    }

    $stats = Sales::get_showing_stats($post_id);
    if ($column === 'roxy_sold') {
      echo esc_html(number_format_i18n((int) ($stats['sold_qty'] ?? 0)));
      return;
    }

    if ($column === 'roxy_remaining') {
      $remaining = Capacity::remaining_seats_for_showing($post_id);
      echo is_null($remaining) ? 'Unlimited' : esc_html(number_format_i18n((int) $remaining));
      return;
    }

    if ($column === 'roxy_revenue') {
      echo wp_kses_post(wc_price((float) ($stats['gross_revenue'] ?? 0)));
    }
  }


  private static function is_new_showing($post): bool {
    return isset($post->post_status) && $post->post_status === 'auto-draft';
  }

  private static function default_schedule_rows(): array {
    $timezone = wp_timezone();
    $now = new \DateTimeImmutable('now', $timezone);
    $anchor = $now->modify('next friday')->setTime(0, 0);

    return [
      [
        'date' => $anchor->format('Y-m-d'),
        'time' => '19:30',
        'profile' => 'movie_evening',
      ],
      [
        'date' => $anchor->modify('+1 day')->format('Y-m-d'),
        'time' => '19:30',
        'profile' => 'movie_evening',
      ],
      [
        'date' => $anchor->modify('+2 day')->format('Y-m-d'),
        'time' => '14:30',
        'profile' => 'movie_matinee',
      ],
    ];
  }

  private static function render_schedule_row($index, string $date, string $time, string $profile): string {
    $profiles = [
      'movie_evening' => 'Standard',
      'movie_matinee' => 'Matinee',
      'live_event'    => 'Live Event',
      'free_event'    => 'Free Event',
    ];

    $html = '<tr>';
    $html .= '<td><input type="date" name="roxy_schedule_date[]" value="' . esc_attr($date) . '" style="width:100%"></td>';
    $html .= '<td><input type="time" name="roxy_schedule_time[]" value="' . esc_attr($time) . '" style="width:100%"></td>';
    $html .= '<td><select name="roxy_schedule_profile[]" style="width:100%">';
    foreach ($profiles as $key => $label) {
      $html .= '<option value="' . esc_attr($key) . '"' . selected($profile, $key, false) . '>' . esc_html($label) . '</option>';
    }
    $html .= '</select></td>';
    $html .= '<td><button type="button" class="button-link-delete roxy-remove-schedule-row">Remove</button></td>';
    $html .= '</tr>';
    return $html;
  }

  private static function sanitize_schedule_rows(array $source, string $fallback_profile): array|false {
    $dates = isset($source['roxy_schedule_date']) && is_array($source['roxy_schedule_date']) ? $source['roxy_schedule_date'] : [];
    $times = isset($source['roxy_schedule_time']) && is_array($source['roxy_schedule_time']) ? $source['roxy_schedule_time'] : [];
    $profiles = isset($source['roxy_schedule_profile']) && is_array($source['roxy_schedule_profile']) ? $source['roxy_schedule_profile'] : [];

    $rows = [];
    $count = max(count($dates), count($times), count($profiles));
    for ($i = 0; $i < $count; $i++) {
      if (isset($dates[$i]) && !is_scalar($dates[$i])) return false;
      if (isset($times[$i]) && !is_scalar($times[$i])) return false;
      if (isset($profiles[$i]) && !is_scalar($profiles[$i])) return false;
      $date = sanitize_text_field((string) ($dates[$i] ?? ''));
      $time = sanitize_text_field((string) ($times[$i] ?? ''));
      $profile = sanitize_key((string) ($profiles[$i] ?? $fallback_profile));
      if ($date === '' && $time === '') {
        continue;
      }
      if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
        || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) return false;
      $start = self::validated_local_datetime($date . 'T' . $time);
      if ($start === null) return false;
      if (!in_array($profile, ['movie_evening', 'movie_matinee', 'live_event', 'free_event'], true)) {
        $profile = $fallback_profile;
      }
      $rows[] = [
        'date' => $date,
        'time' => $time,
        'profile' => $profile,
        'start' => $start,
      ];
    }

    return $rows;
  }

  private static function validated_local_datetime(string $value): ?string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d$/D', $value)) return null;
    $timezone = wp_timezone();
    try { $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $value, $timezone); }
    catch (\Throwable $error) { return null; }
    $errors = \DateTimeImmutable::getLastErrors();
    if (!$parsed || ($errors && ($errors['warning_count'] || $errors['error_count']))
      || $parsed->format('Y-m-d\\TH:i') !== $value) return null;
    // createFromFormat can retain a wall time that never occurred during a DST
    // jump. Round-trip the resulting instant through the site timezone to reject it.
    try { $roundtrip = (new \DateTimeImmutable('@' . $parsed->getTimestamp()))->setTimezone($timezone); }
    catch (\Throwable $error) { return null; }
    if ($roundtrip->format('Y-m-d\\TH:i') !== $value) return null;
    return $value;
  }

  private static function shift_local_datetime_days(string $value, int $days): ?string {
    $value = self::validated_local_datetime($value);
    if ($value === null || $days < 0 || $days > 3660) return null;
    try {
      $shifted = (new \DateTimeImmutable($value, wp_timezone()))->modify('+' . $days . ' days');
    } catch (\Throwable $error) {
      return null;
    }
    return self::validated_local_datetime($shifted->format('Y-m-d\\TH:i'));
  }

  private static function create_additional_showings_from_schedule(int $source_post_id, $post, array $schedule_rows, array $shared_meta) {
    if (empty($schedule_rows)) {
      return true;
    }

    $taxonomy_terms = wp_get_object_terms($source_post_id, 'roxy_show_type', ['fields' => 'ids']);
    $thumbnail_id = get_post_thumbnail_id($source_post_id);
    $child_status = self::generated_post_status($post);

    $created_ids = [];
    self::$is_generating_schedule = true;
    try {
      foreach ($schedule_rows as $row) {
        $create_child = static function () use ($row, $child_status, $post, $shared_meta, $taxonomy_terms, $thumbnail_id) {
          $new_post_id = wp_insert_post([
            'post_type' => self::POST_TYPE,
            'post_status' => $child_status,
            'post_title' => (string) $post->post_title,
            'post_content' => (string) $post->post_content,
            'post_excerpt' => (string) $post->post_excerpt,
            'post_author' => (int) $post->post_author,
          ], true);
          if (is_wp_error($new_post_id) || !$new_post_id) return is_wp_error($new_post_id) ? $new_post_id : new \WP_Error('schedule_child_insert_failed', 'A scheduled showing could not be created.');

          $new_post_id = (int) $new_post_id;
          $fail_child = static function (string $code, string $message) use ($new_post_id) {
            wp_delete_post($new_post_id, true);
            return new \WP_Error($code, $message);
          };
          $saved_post = get_post($new_post_id);
          if (!$saved_post || (string) $saved_post->post_type !== self::POST_TYPE || (string) $saved_post->post_status !== $child_status) {
            return $fail_child('schedule_child_post_write', 'The scheduled showing could not be verified after creation.');
          }
          $child_meta = $shared_meta + [
            '_roxy_start' => $row['start'],
            '_roxy_pricing_profile' => $row['profile'],
            '_roxy_schedule_generated' => '1',
            '_roxy_generated_from_builder' => '1',
          ];
          foreach ($child_meta as $meta_key => $meta_value) {
            update_post_meta($new_post_id, $meta_key, $meta_value);
            $saved_value = get_post_meta($new_post_id, $meta_key, true);
            $matches = is_scalar($meta_value)
              ? is_scalar($saved_value) && (string) $saved_value === (string) $meta_value
              : $saved_value === $meta_value;
            if (!$matches) return $fail_child('schedule_child_meta_write', 'A scheduled showing setting could not be verified.');
          }

          if (is_wp_error($taxonomy_terms)) return $fail_child('schedule_child_terms_read', 'The scheduled showing categories could not be read.');
          if (!empty($taxonomy_terms)) {
            $expected_terms = [];
            foreach ($taxonomy_terms as $term_id) {
              if (!is_scalar($term_id) || !ctype_digit((string) $term_id) || (int) $term_id < 1) {
                return $fail_child('schedule_child_terms_read', 'The scheduled showing categories could not be verified.');
              }
              $expected_terms[] = (int) $term_id;
            }
            $expected_terms = array_values(array_unique($expected_terms));
            sort($expected_terms);
            $assigned = wp_set_object_terms($new_post_id, $taxonomy_terms, 'roxy_show_type', false);
            $saved_terms = wp_get_object_terms($new_post_id, 'roxy_show_type', ['fields' => 'ids']);
            $actual_terms = [];
            if (is_array($saved_terms)) {
              foreach ($saved_terms as $term_id) {
                if (!is_scalar($term_id) || !ctype_digit((string) $term_id) || (int) $term_id < 1) {
                  return $fail_child('schedule_child_terms_write', 'Scheduled showing categories could not be verified.');
                }
                $actual_terms[] = (int) $term_id;
              }
              $actual_terms = array_values(array_unique($actual_terms));
              sort($actual_terms);
            }
            if (is_wp_error($assigned) || is_wp_error($saved_terms) || !is_array($saved_terms) || $actual_terms !== $expected_terms) {
              return $fail_child('schedule_child_terms_write', 'Scheduled showing categories could not be verified.');
            }
          }
          if ($thumbnail_id) {
            $thumbnail_saved = set_post_thumbnail($new_post_id, $thumbnail_id);
            if (!$thumbnail_saved || (int) get_post_thumbnail_id($new_post_id) !== (int) $thumbnail_id) {
              return $fail_child('schedule_child_thumbnail_write', 'The scheduled showing image could not be verified.');
            }
          }
          return $new_post_id;
        };
        $new_post_id = function_exists('roxy_eb_with_showing_time_lock')
          ? roxy_eb_with_showing_time_lock((string) $row['start'], 0, $create_child, true)
          : $create_child();

        if (is_wp_error($new_post_id) || !$new_post_id) {
          foreach ($created_ids as $created_id) wp_delete_post($created_id, true);
          return is_wp_error($new_post_id)
            ? $new_post_id
            : new \WP_Error('schedule_child_insert_failed', 'A scheduled showing could not be created.');
        }

        $new_post_id = (int) $new_post_id;
        $created_ids[] = $new_post_id;
      }
    } finally {
      self::$is_generating_schedule = false;
    }

    if (class_exists(__NAMESPACE__ . '\\Products')) {
      foreach ($created_ids as $created_id) Products::ensure_products_for_showing($created_id);
    }
    return true;
  }

  private static function generated_post_status($post): string {
    $source_status = (string) ($post->post_status ?? 'draft');
    if (in_array($source_status, ['draft','pending','private'], true)) return $source_status;
    if ($source_status === 'publish') {
      $post_type = get_post_type_object(self::POST_TYPE);
      if (is_object($post_type) && isset($post_type->cap->publish_posts) && current_user_can((string)$post_type->cap->publish_posts)) return 'publish';
    }
    // A future child has no WordPress publication date; never schedule it implicitly.
    return 'draft';
  }



  private static function weekend_anchor_from_start(string $start): ?\DateTimeImmutable {
    $start = self::validated_local_datetime($start);
    if ($start === null) return null;
    try {
      $dt = (new \DateTimeImmutable($start, wp_timezone()))->setTimezone(wp_timezone())->setTime(0, 0);
    } catch (\Exception $e) {
      return null;
    }
    $day = (int) $dt->format('N');
    if ($day === 5) {
      return $dt;
    }
    if ($day === 6) {
      return $dt->modify('-1 day');
    }
    if ($day === 7) {
      return $dt->modify('-2 days');
    }
    return null;
  }

  private static function find_weekend_posts(string $title, \DateTimeImmutable $anchor): array {
    $start_window = $anchor->format('Y-m-d\T00:00');
    $end_window = $anchor->modify('+2 days')->format('Y-m-d\T23:59');

    $query = new \WP_Query([
      'post_type' => self::POST_TYPE,
      'post_status' => ['publish', 'future', 'draft', 'pending', 'private'],
      'posts_per_page' => -1,
      'orderby' => 'meta_value',
      'order' => 'ASC',
      'meta_key' => '_roxy_start',
      'meta_query' => [[
        'key' => '_roxy_start',
        'value' => [$start_window, $end_window],
        'compare' => 'BETWEEN',
        'type' => 'CHAR',
      ]],
      'title' => $title,
      'suppress_filters' => true,
    ]);

    return is_array($query->posts) ? $query->posts : [];
  }

  private static function duplicate_showing_to_next_weekend(int $source_post_id): int {
    $source = get_post($source_post_id);
    if (!$source || $source->post_type !== self::POST_TYPE) {
      return 0;
    }

    $start = self::validated_local_datetime((string) get_post_meta($source_post_id, '_roxy_start', true));
    if ($start === null) return 0;
    try { $start_dt = new \DateTimeImmutable($start, wp_timezone()); }
    catch (\Throwable $e) { return 0; }
    $new_start = $start_dt->modify('+7 days')->format('Y-m-d\TH:i');
    $shifted_change_dates = [];
    foreach (['_roxy_live_change_at_1', '_roxy_live_change_at_2'] as $change_key) {
      $change_at = get_post_meta($source_post_id, $change_key, true);
      if ($change_at === '' || $change_at === null) {
        $shifted_change_dates[$change_key] = '';
        continue;
      }
      if (!is_string($change_at)) return 0;
      $shifted_change_dates[$change_key] = self::shift_local_datetime_days($change_at, 7);
      if ($shifted_change_dates[$change_key] === null) return 0;
    }

    $create = static function () use ($source, $source_post_id, $new_start, $shifted_change_dates) {
      $new_post_id = wp_insert_post([
        'post_type' => self::POST_TYPE,
        'post_status' => self::generated_post_status($source),
        'post_title' => (string) $source->post_title,
        'post_content' => (string) $source->post_content,
        'post_excerpt' => (string) $source->post_excerpt,
        'post_author' => (int) $source->post_author,
      ], true);
      if (is_wp_error($new_post_id) || !$new_post_id) return new \WP_Error('duplicate_showing_insert_failed', 'The duplicated showing could not be created.');

      $all_meta = get_post_meta($source_post_id);
      $excluded = [
        '_roxy_pid_adult', '_roxy_pid_discount', '_roxy_pid_matinee', '_roxy_pid_live1', '_roxy_pid_live2', '_roxy_pid_subscriber',
        '_roxy_sales_stats', '_roxy_schedule_generated', '_roxy_generated_from_builder', '_edit_lock', '_edit_last', '_thumbnail_id',
        '_roxy_legacy_product_ids', '_roxy_rs_request_id',
      ];
      foreach ($all_meta as $meta_key => $values) {
        if (in_array($meta_key, $excluded, true) || array_key_exists($meta_key, $shifted_change_dates)) continue;
        delete_post_meta((int) $new_post_id, $meta_key);
        foreach ((array) $values as $value) add_post_meta((int) $new_post_id, $meta_key, maybe_unserialize($value));
      }

      update_post_meta((int) $new_post_id, '_roxy_start', $new_start);
      foreach ($shifted_change_dates as $change_key => $change_at) if ($change_at !== '') update_post_meta((int) $new_post_id, $change_key, $change_at);
      if ((string) get_post_meta((int) $new_post_id, '_roxy_start', true) !== $new_start) return new \WP_Error('duplicate_showing_time_write', 'The duplicated showing date could not be verified.');

      $taxonomy_terms = wp_get_object_terms($source_post_id, 'roxy_show_type', ['fields' => 'ids']);
      if (!empty($taxonomy_terms) && !is_wp_error($taxonomy_terms)) wp_set_object_terms((int) $new_post_id, $taxonomy_terms, 'roxy_show_type', false);
      $thumbnail_id = get_post_thumbnail_id($source_post_id);
      if ($thumbnail_id) set_post_thumbnail((int) $new_post_id, $thumbnail_id);
      return (int) $new_post_id;
    };

    $new_post_id = function_exists('roxy_eb_with_showing_time_lock')
      ? roxy_eb_with_showing_time_lock($new_start, 0, $create, true)
      : $create();
    if (is_wp_error($new_post_id) || !$new_post_id) return 0;

    if (class_exists(__NAMESPACE__ . '\Products')) {
      Products::ensure_products_for_showing((int) $new_post_id);
    }

    return (int) $new_post_id;
  }

  private static function sanitize_legacy_product_ids($raw): string {
    $lines = preg_split('/[\r\n,]+/', (string) $raw);
    $ids = [];
    foreach ((array) $lines as $line) {
      $id = (int) trim((string) $line);
      if ($id > 0) {
        $ids[$id] = $id;
      }
    }
    return implode("\n", array_values($ids));
  }

  private static function legacy_product_ids_text(int $post_id): string {
    $raw = get_post_meta($post_id, '_roxy_legacy_product_ids', true);
    if (is_array($raw)) {
      $raw = implode("\n", array_map('intval', $raw));
    }
    return self::sanitize_legacy_product_ids((string) $raw);
  }

  private static function dashboard_card(string $label, string $value): string {
    return '<div style="background:#fff;border:1px solid #e2e2e2;border-radius:10px;padding:12px"><div style="font-size:12px;color:#666;margin-bottom:4px">' . esc_html($label) . '</div><div style="font-size:20px;font-weight:700">' . wp_kses_post($value) . '</div></div>';
  }
}
