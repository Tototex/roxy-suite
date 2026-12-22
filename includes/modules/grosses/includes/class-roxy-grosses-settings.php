<?php
namespace RoxyGrosses;
if (!defined('ABSPATH')) exit;

class Settings {
  public const OPTION_KEY='roxy_grosses_settings';
  public const STATUS_KEY='roxy_grosses_last_report';
  private const WORKBOOK_TEMPLATE_UPLOAD_KEY='workbook_template_upload';
  private const CASHFLOW_GATEWAYS_CONFIGURED_KEY='_cashflow_woo_gateways_configured';
  private const ENCRYPTION_PREFIX='gcm:';
  private const ENCRYPTION_PREFIX_V2='gcm:v2:';
  private const CASHFLOW_NONCE_ACTION='roxy_grosses_cashflow';
  private static ?array $authorized_workbook_template_write = null;

  public static function init(): void {
    add_action('admin_init',[__CLASS__,'migrate_legacy_token'],1);
    add_action('admin_init',[__CLASS__,'register_settings']);
    add_action('admin_post_roxy_grosses_resolve_unmatched_concession',[__CLASS__,'handle_resolve_unmatched_concession']);
  }

  public static function handle_resolve_unmatched_concession(): void {
    if (!current_user_can('manage_options')) wp_die('You are not allowed to resolve Grosses reconciliation items.');
    $id = isset($_POST['item_id']) ? absint(wp_unslash($_POST['item_id'])) : 0;
    check_admin_referer('roxy_grosses_resolve_unmatched_concession_' . $id);
    $resolved = Store::resolve_unmatched_concession_line($id);
    $url = add_query_arg([
      'page' => 'roxy-grosses', 'tab' => 'logs',
      'unmatched_notice' => $resolved ? 'resolved' : 'unchanged',
    ], admin_url('admin.php')) . '#roxy-unmatched-concessions';
    wp_safe_redirect($url);
    exit;
  }
  public static function migrate_legacy_token(): bool {
    global $wpdb;
    $saved=get_option(self::OPTION_KEY,[]);
    if (!is_array($saved)) return false;
    $old=(string)($saved['square_access_token']??'');
    if ($old==='' || str_starts_with($old,self::ENCRYPTION_PREFIX)) return true;
    try { $updated=$saved;$updated['square_access_token']=self::encrypt_secret($old); } catch (\Throwable $error) { return false; }
    // Single-value compare-and-swap preserves concurrent settings edits.
    $changed=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",maybe_serialize($updated),self::OPTION_KEY,maybe_serialize($saved)));
    if ($changed!==1) return false;
    wp_cache_delete(self::OPTION_KEY,'options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
    return true;
  }
  public static function current_tab(): string {
    $tab=isset($_GET['tab'])?sanitize_key((string) wp_unslash($_GET['tab'])):'database';
    if ($tab === 'imports') {
      $tab = 'workbook';
    }
    return in_array($tab,['database','live-shows','rentals','legacy-weekly','workbook','daily','cashflow','settings','logs'],true)?$tab:'database';
  }

  /** An anomaly log records a successfully detected discrepancy, not a successful reconciliation. */
  public static function log_result_label(array $log_row): string {
    if ((string) ($log_row['event_type'] ?? '') === 'anomaly') return 'Review';
    return !empty($log_row['success']) ? 'Success' : 'Failed';
  }
  public static function defaults(): array {
    return [
      'square_environment'=>'production','square_access_token'=>'','square_webhook_signature_key'=>'','square_location_ids'=>'',
      'cashflow_woo_gateways'=>"paypal\nstripe",
      'report_timezone'=>wp_timezone_string()?:'America/Los_Angeles',
      'ticket_keywords'=>"ticket\nadmission",'exclude_keywords'=>"popcorn\nsoda\ndrink\ncandy\nmembership",
      'film_mappings'=>'','studio_mappings'=>'',
      'recipient_emails'=>'comscore@example.com,lori@example.com','advertiser_emails'=>'','live_email_recipients'=>'','admin_email'=>get_option('admin_email'),
      'email_subject'=>'Roxy grosses for {report_date}',
      'email_body'=>"Attached is the grosses report for {report_date}.",
      'advertiser_email_subject'=>'Roxy advertiser summary for {month_name} {year}',
      'advertiser_email_body'=>"Attached is the advertiser summary workbook for {month_name} {year}.",
      'theater_name'=>'Newport Roxy Theater','general_price'=>'12','discount_price'=>'8','group_price'=>'5','lookback_days'=>'0',
      'workbook_template_path'=>'I:\\My Drive\\Grosses\\Roxy_Box_Office_{year}.xlsx',
      'schedule_enabled'=>'1','schedule_time'=>'20:00',
      'advertiser_schedule_enabled'=>'1','advertiser_schedule_day'=>'1','advertiser_schedule_time'=>'09:00',
    ];
  }
  public static function ensure_defaults(): void {
    if (get_option(self::OPTION_KEY,null)===null) add_option(self::OPTION_KEY,self::defaults());
  }

  /** Save metadata only for a validated workbook already inside private storage. */
  public static function save_workbook_template(array $template): ?bool {
    $normalized = [
      'path' => sanitize_text_field((string) ($template['path'] ?? '')),
      'name' => sanitize_file_name((string) ($template['name'] ?? '')),
      'uploaded_at' => sanitize_text_field((string) ($template['uploaded_at'] ?? '')),
    ];
    if ($normalized['path'] === '' || $normalized['name'] === ''
      || !class_exists(Workbook::class)
      || !Workbook::is_safe_uploaded_template_file($normalized['path'])) {
      return false;
    }

    $settings = get_option(self::OPTION_KEY, []);
    if (!is_array($settings)) $settings = [];
    $settings[self::WORKBOOK_TEMPLATE_UPLOAD_KEY] = $normalized;

    // update_option() runs the registered sanitize callback in admin requests.
    // Permit this exact private-template value for this synchronous write only;
    // ordinary settings submissions continue preserving the stored value.
    self::$authorized_workbook_template_write = $normalized;
    try {
      update_option(self::OPTION_KEY, $settings);
    } catch (\Throwable $error) {
      return null;
    } finally {
      self::$authorized_workbook_template_write = null;
    }

    $verified = get_option(self::OPTION_KEY, null);
    if (!is_array($verified)) return null;
    return ($verified[self::WORKBOOK_TEMPLATE_UPLOAD_KEY] ?? null) === $normalized ? true : null;
  }

  public static function get_all(): array {
    $saved=get_option(self::OPTION_KEY,[]); if(!is_array($saved)) $saved=[];
    $all = wp_parse_args($saved,self::defaults());
    // The former blank default meant "not configured yet." Migrate that legacy
    // state to the manager-approved active gateways, while a blank saved through
    // this settings form remains an explicit opt-out.
    if (trim((string) ($saved['cashflow_woo_gateways'] ?? '')) === '' && empty($saved[self::CASHFLOW_GATEWAYS_CONFIGURED_KEY])) {
      $all['cashflow_woo_gateways'] = self::defaults()['cashflow_woo_gateways'];
    }
    // These exact old defaults represented the full enabled checkout set.
    // Woo stores Stripe Link and BLIK under the Stripe gateway ID.
    $legacy_gateway_ids = self::line_list((string) ($saved['cashflow_woo_gateways'] ?? ''));
    sort($legacy_gateway_ids, SORT_STRING);
    if (in_array($legacy_gateway_ids, [
      ['paypal', 'stripe'],
      ['paypal', 'stripe', 'stripe_blik', 'stripe_link'],
    ], true)) {
      $all['cashflow_woo_gateways'] = self::defaults()['cashflow_woo_gateways'];
    }
    $all['square_access_token'] = self::decrypt_secret((string) ($saved['square_access_token'] ?? $all['square_access_token']));
    $all['square_webhook_signature_key'] = self::decrypt_secret((string) ($saved['square_webhook_signature_key'] ?? ''));
    return $all;
  }
  public static function get(string $key,$default=''){ $all=self::get_all(); return array_key_exists($key,$all)?$all[$key]:$default; }
  public static function get_report_timezone(): string {
    $timezone=sanitize_text_field((string) self::get('report_timezone',wp_timezone_string()?:'America/Los_Angeles'));
    try { new \DateTimeZone($timezone); return $timezone; } catch (\Exception $e) { return wp_timezone_string()?:'America/Los_Angeles'; }
  }
  public static function get_status(): array { $status=get_option(self::STATUS_KEY,[]); return is_array($status)?$status:[]; }
  public static function set_status(array $status): void {
    update_option(self::STATUS_KEY,[
      'sent_at'=>sanitize_text_field((string) ($status['sent_at']??'')),
      'report_date'=>sanitize_text_field((string) ($status['report_date']??'')),
      'mode'=>sanitize_text_field((string) ($status['mode']??'')),
      'message'=>sanitize_text_field((string) ($status['message']??'')),
      'row_count'=>max(0,(int) ($status['row_count']??0)),
      'gross_total'=>round((float) ($status['gross_total']??0),2),
    ]);
  }

  public static function register_settings(): void {
    register_setting(self::OPTION_KEY,self::OPTION_KEY,['type'=>'array','sanitize_callback'=>[__CLASS__,'sanitize'],'default'=>self::defaults()]);
    add_settings_section('roxy_grosses_square','Square',fn()=>print('<p>Connect to Square and define how ticket line items should be recognized.</p>'),'roxy-grosses');
    add_settings_section('roxy_grosses_email','Email',fn()=>print('<p>Choose recipients and the contents of the generated daily and monthly email messages.</p>'),'roxy-grosses');
    add_settings_section('roxy_grosses_schedule','Schedule',fn()=>print('<p>Grosses automation runs every day at the selected time. Use the manual forms only for one-off testing or backfills.</p>'),'roxy-grosses');
    $fields=[
      'square_environment'=>['Square environment','roxy_grosses_square'],'square_access_token'=>['Square access token','roxy_grosses_square'],
      'square_webhook_signature_key'=>['Square webhook signature key','roxy_grosses_square'],
      'cashflow_woo_gateways'=>['WooCommerce cashflow gateway IDs','roxy_grosses_square'],
      'square_location_ids'=>['Square location IDs','roxy_grosses_square'],'report_timezone'=>['Report timezone','roxy_grosses_square'],
      'ticket_keywords'=>['Ticket keywords','roxy_grosses_square'],'exclude_keywords'=>['Exclude keywords','roxy_grosses_square'],
      'film_mappings'=>['Film mappings','roxy_grosses_square'],'studio_mappings'=>['Studio overrides','roxy_grosses_square'],'recipient_emails'=>['Daily grosses recipient emails','roxy_grosses_email'],
      'live_email_recipients'=>['Live grosses recipient emails','roxy_grosses_email'],
      'admin_email'=>['Admin alert email','roxy_grosses_email'],
      'theater_name'=>['Theater name','roxy_grosses_email'],
      'general_price'=>['General ticket price','roxy_grosses_email'],'discount_price'=>['Discount ticket price','roxy_grosses_email'],
      'group_price'=>['Group ticket price','roxy_grosses_email'],'lookback_days'=>['Previous days to include','roxy_grosses_email'],
      'advertiser_emails'=>['Advertiser emails','roxy_grosses_email'],'advertiser_email_subject'=>['Advertiser email subject','roxy_grosses_email'],
      'advertiser_email_body'=>['Advertiser email body','roxy_grosses_email'],'schedule_enabled'=>['Enable automatic grosses sync and sends','roxy_grosses_schedule'],
      'schedule_time'=>['Automatic grosses run time','roxy_grosses_schedule'],
      'advertiser_schedule_enabled'=>['Enable monthly advertiser email','roxy_grosses_schedule'],'advertiser_schedule_day'=>['Monthly advertiser send day','roxy_grosses_schedule'],'advertiser_schedule_time'=>['Monthly advertiser send time','roxy_grosses_schedule'],
    ];
    foreach($fields as $key=>$field){ add_settings_field($key,$field[0],[__CLASS__,'render_field'],'roxy-grosses',$field[1],['key'=>$key]); }
  }

  public static function sanitize($input): array {
    $d=self::defaults(); $input=is_array($input)?$input:[];
    $existing = get_option(self::OPTION_KEY, []);
    if (!is_array($existing)) {
      $existing = [];
    }
    $incoming_square_token = sanitize_text_field((string) ($input['square_access_token'] ?? ''));
    $previous_token=(string)($existing['square_access_token']??$d['square_access_token']);
    $incoming_webhook_key = sanitize_text_field((string) ($input['square_webhook_signature_key'] ?? ''));
    $previous_webhook_key=(string)($existing['square_webhook_signature_key']??'');
    try {
      // Internal option updates (for example, saving an uploaded workbook
      // template) pass the existing encrypted values back through this
      // sanitizer. WordPress may invoke a registered sanitizer more than once
      // during an update, so preserve any authenticated ciphertext instead of
      // encrypting it again, which would make the stored credential unreadable.
      $square_token=$incoming_square_token!==''
        ? ((str_starts_with($incoming_square_token,self::ENCRYPTION_PREFIX)
            && self::decrypt_secret($incoming_square_token)!=='')
          ? $incoming_square_token : self::encrypt_secret($incoming_square_token))
        : $previous_token;
      $webhook_key=$incoming_webhook_key!==''
        ? ((str_starts_with($incoming_webhook_key,self::ENCRYPTION_PREFIX)
            && self::decrypt_secret($incoming_webhook_key)!=='')
          ? $incoming_webhook_key : self::encrypt_secret($incoming_webhook_key))
        : $previous_webhook_key;
      // Migrate legacy plaintext during a normal settings save, even if token is blank.
      if ($square_token!=='' && !str_starts_with($square_token,self::ENCRYPTION_PREFIX)) $square_token=self::encrypt_secret($square_token);
      if ($webhook_key!=='' && !str_starts_with($webhook_key,self::ENCRYPTION_PREFIX)) $webhook_key=self::encrypt_secret($webhook_key);
    } catch (\Throwable $error) {
      add_settings_error(self::OPTION_KEY,'credential_encryption','Secure token storage failed. Existing settings and token were not changed.','error');
      return $existing;
    }
    $sanitized=[
      'square_environment'=>in_array(($input['square_environment']??''),['production','sandbox'],true)?$input['square_environment']:$d['square_environment'],
      'square_access_token'=>$square_token,
      'square_webhook_signature_key'=>$webhook_key,
      'square_location_ids'=>self::sanitize_line_list((string) ($input['square_location_ids']??$d['square_location_ids'])),
      'cashflow_woo_gateways'=>self::sanitize_line_list((string) ($input['cashflow_woo_gateways']??($existing['cashflow_woo_gateways']??$d['cashflow_woo_gateways']))),
      self::CASHFLOW_GATEWAYS_CONFIGURED_KEY=>(array_key_exists('cashflow_woo_gateways',$input) || !empty($existing[self::CASHFLOW_GATEWAYS_CONFIGURED_KEY]))?'1':'',
      'report_timezone'=>self::sanitize_timezone((string) ($input['report_timezone']??$d['report_timezone'])),
      'ticket_keywords'=>self::sanitize_line_list((string) ($input['ticket_keywords']??$d['ticket_keywords'])),
      'exclude_keywords'=>self::sanitize_line_list((string) ($input['exclude_keywords']??$d['exclude_keywords'])),
      'film_mappings'=>self::sanitize_mappings((string) ($input['film_mappings']??$d['film_mappings'])),
      'studio_mappings'=>self::sanitize_studio_mappings((string) ($input['studio_mappings']??$d['studio_mappings'])),
      'recipient_emails'=>self::sanitize_email_list((string) ($input['recipient_emails']??$d['recipient_emails'])),
      'advertiser_emails'=>self::sanitize_email_list((string) ($input['advertiser_emails']??$d['advertiser_emails'])),
      'live_email_recipients'=>self::sanitize_email_list((string) ($input['live_email_recipients']??$d['live_email_recipients'])),
      'admin_email'=>sanitize_email((string) ($input['admin_email']??$d['admin_email'])),
      'email_subject'=>sanitize_text_field((string) ($input['email_subject']??$d['email_subject'])),
      'email_body'=>sanitize_textarea_field((string) ($input['email_body']??$d['email_body'])),
      'advertiser_email_subject'=>sanitize_text_field((string) ($input['advertiser_email_subject']??$d['advertiser_email_subject'])),
      'advertiser_email_body'=>sanitize_textarea_field((string) ($input['advertiser_email_body']??$d['advertiser_email_body'])),
      'theater_name'=>sanitize_text_field((string) ($input['theater_name']??$d['theater_name'])),
      'general_price'=>wc_format_decimal((string) ($input['general_price']??$d['general_price'])),
      'discount_price'=>wc_format_decimal((string) ($input['discount_price']??$d['discount_price'])),
      'group_price'=>wc_format_decimal((string) ($input['group_price']??$d['group_price'])),
      'lookback_days'=>(string) max(0,(int) ($input['lookback_days']??$d['lookback_days'])),
      'schedule_enabled'=>!empty($input['schedule_enabled'])?'1':'0',
      'schedule_time'=>self::sanitize_time((string) ($input['schedule_time']??$d['schedule_time'])),
      'advertiser_schedule_enabled'=>!empty($input['advertiser_schedule_enabled'])?'1':'0',
      'advertiser_schedule_day'=>(string) min(31,max(1,(int) ($input['advertiser_schedule_day']??$d['advertiser_schedule_day']))),
      'advertiser_schedule_time'=>self::sanitize_time((string) ($input['advertiser_schedule_time']??$d['advertiser_schedule_time'])),
    ];
    $workbook_template_path = array_key_exists('workbook_template_path', $input)
      ? sanitize_text_field((string) ($input['workbook_template_path'] ?? ''))
      : sanitize_text_field((string) ($existing['workbook_template_path'] ?? $d['workbook_template_path']));
    if ($workbook_template_path !== '') {
      $sanitized['workbook_template_path'] = $workbook_template_path;
    }
    $uploaded_template = $existing[self::WORKBOOK_TEMPLATE_UPLOAD_KEY] ?? [];
    if (self::$authorized_workbook_template_write !== null
      && ($input[self::WORKBOOK_TEMPLATE_UPLOAD_KEY] ?? null) === self::$authorized_workbook_template_write) {
      $uploaded_template = self::$authorized_workbook_template_write;
    }
    if (is_array($uploaded_template) && $uploaded_template) {
      $sanitized[self::WORKBOOK_TEMPLATE_UPLOAD_KEY] = [
        'path' => sanitize_text_field((string) ($uploaded_template['path'] ?? '')),
        'name' => sanitize_file_name((string) ($uploaded_template['name'] ?? '')),
        'uploaded_at' => sanitize_text_field((string) ($uploaded_template['uploaded_at'] ?? '')),
      ];
    }
    Scheduler::sync_schedule($sanitized); return $sanitized;
  }

  public static function render_field(array $args): void {
    $key=(string) ($args['key']??''); $value=self::get($key,''); $name=self::OPTION_KEY.'['.$key.']';
    switch($key){
      case 'square_environment':
        echo '<select name="'.esc_attr($name).'">';
        foreach(['production'=>'Production','sandbox'=>'Sandbox'] as $ov=>$label){ echo '<option value="'.esc_attr($ov).'" '.selected($value,$ov,false).'>'.esc_html($label).'</option>'; }
        echo '</select><p class="description">Use sandbox only for testing with a Square sandbox token.</p>'; return;
      case 'square_access_token':
        $saved=get_option(self::OPTION_KEY,[]);
        if (!empty($saved['square_access_token']) && self::decrypt_secret((string)$saved['square_access_token'])==='') echo '<p class="description" style="color:#b32d2e">The saved Square token could not be read. Re-enter the token; the saved value has not been erased.</p>';
        echo '<input type="password" class="regular-text code" name="'.esc_attr($name).'" value="" autocomplete="off"'.(self::has_square_access_token() ? ' placeholder="Token saved - leave blank to keep current token"' : '').'><p class="description">Personal access token, or OAuth token with Orders read (ORDERS_READ), Payments read (PAYMENTS_READ), and Items read (ITEMS_READ) permissions. Payments access is needed for Cashflow; Items access is used for catalog/category lookups. Leave blank to keep the current token.</p>'; return;
      case 'square_webhook_signature_key':
        $saved=get_option(self::OPTION_KEY,[]);
        $has_key=is_array($saved) && !empty($saved['square_webhook_signature_key']);
        echo '<input type="password" class="regular-text code" name="'.esc_attr($name).'" value="" autocomplete="off"'.($has_key ? ' placeholder="Key saved - leave blank to keep current key"' : '').'><p class="description">Optional until you configure Square refund.updated webhooks. Stored encrypted; leave blank to retain it.</p><p class="description">Notification URL: <code>'.esc_html(rest_url('roxy/v1/square-refund-events')).'</code></p>'; return;
      case 'square_location_ids': case 'cashflow_woo_gateways': case 'ticket_keywords': case 'exclude_keywords': case 'film_mappings': case 'studio_mappings': case 'email_body': case 'advertiser_email_body':
        $rows=$key==='film_mappings'?'8':'5';
        echo '<textarea class="large-text code" rows="'.esc_attr($rows).'" name="'.esc_attr($name).'">'.esc_textarea((string) $value).'</textarea>';
        if($key==='square_location_ids') echo '<p class="description">One Square location ID per line. Square requires at least one location ID for order searches.</p>';
        elseif($key==='cashflow_woo_gateways') echo '<p class="description">WooCommerce payment gateway IDs to include in read-only financial totals, one per line. Supported IDs are paypal and stripe; Stripe Link and BLIK checkouts are recorded under Stripe and are included. Leave blank to disable combined cashflow. Offline/manual and Square-backed gateways are excluded; Square is reported separately.</p>';
        elseif($key==='ticket_keywords') echo '<p class="description">One keyword per line. A line item must match at least one keyword to count as a ticket.</p>';
        elseif($key==='exclude_keywords') echo '<p class="description">One keyword per line. Matching line items are always ignored.</p>';
        elseif($key==='film_mappings') echo '<p class="description">One mapping per line in the format: match text|Comscore title|Film code.</p>';
        elseif($key==='studio_mappings') echo '<p class="description">Optional overrides in the format: match text|Studio. Overrides looked-up studio values.</p>';
          else echo '<p class="description">You can use {theater_name}, {month_name}, {month}, {year}, {attendance_total}, {gross_total}, {period_label}, {start_month}, and {end_month}.</p>';
        return;
      case 'recipient_emails': case 'advertiser_emails': case 'live_email_recipients': case 'admin_email': case 'email_subject': case 'advertiser_email_subject': case 'theater_name': case 'report_timezone': case 'lookback_days': case 'advertiser_schedule_day':
        $class=in_array($key,['recipient_emails','advertiser_emails','live_email_recipients'],true)?'regular-text code':'regular-text';
        echo '<input type="text" class="'.esc_attr($class).'" name="'.esc_attr($name).'" value="'.esc_attr((string) $value).'">';
        if($key==='recipient_emails'||$key==='advertiser_emails'||$key==='live_email_recipients') echo '<p class="description">Comma-separated email addresses.</p>';
        elseif($key==='admin_email') echo '<p class="description">Used for failure alerts when a run, workbook build, or email send fails.</p>';
        elseif($key==='report_timezone') echo '<p class="description">Timezone used to decide the report day and Square date window, for example America/Los_Angeles.</p>';
        elseif($key==='lookback_days') echo '<p class="description">How many previous days with the same film to refresh alongside the selected date. Use 0 to only update the selected day.</p>';
        elseif($key==='advertiser_schedule_day') echo '<p class="description">Day of the month to send last month\'s advertiser summary.</p>';
        return;
      case 'general_price': case 'discount_price': case 'group_price':
        echo '<input type="number" min="0" step="0.01" class="regular-text" name="'.esc_attr($name).'" value="'.esc_attr((string) $value).'">'; return;
      case 'schedule_enabled': case 'advertiser_schedule_enabled':
        $label=$key==='schedule_enabled'?'Run grosses automation automatically every day':'Send advertiser summary automatically each month';
        echo '<label><input type="checkbox" name="'.esc_attr($name).'" value="1" '.checked($value,'1',false).'> '.esc_html($label).'</label>'; return;
      case 'schedule_time': case 'advertiser_schedule_time':
        echo '<input type="time" name="'.esc_attr($name).'" value="'.esc_attr((string) $value).'">'; return;
    }
  }

  public static function render_page(): void {
    if(!roxy_suite_user_can_access_admin()) return;
    $status=self::get_status(); $timezone=new \DateTimeZone(self::get_report_timezone()); $default_date=wp_date('Y-m-d',null,$timezone); $default_advertiser_date=wp_date('Y-m-d',null,$timezone);
    $tab=self::current_tab();
    $saved_reports = [];
    $selected_report = null;
    if ($tab === 'daily') {
      $saved_reports = self::saved_reports_for_tab();
      $report_id = isset($_GET['report_id']) ? max(0, (int) $_GET['report_id']) : 0;
      if ($report_id > 0) {
        $selected_report = self::selected_report_for_tab($report_id);
      }
    }
    echo '<div class="wrap"><h1>Roxy Grosses</h1><nav class="nav-tab-wrapper" style="margin-bottom:16px;">';
    echo '<a class="nav-tab '.($tab==='database'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=database')).'">Movies</a>';
    echo '<a class="nav-tab '.($tab==='live-shows'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=live-shows')).'">Live Shows</a>';
    echo '<a class="nav-tab '.($tab==='rentals'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=rentals')).'">Rentals</a>';
    echo '<a class="nav-tab '.($tab==='legacy-weekly'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=legacy-weekly')).'">Legacy Movies</a>';
    echo '<a class="nav-tab '.($tab==='workbook'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=workbook')).'">Workbook</a>';
    echo '<a class="nav-tab '.($tab==='daily'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=daily')).'">Saved Reports</a>';
    echo '<a class="nav-tab '.($tab==='cashflow'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=cashflow')).'">Cashflow</a>';
    echo '<a class="nav-tab '.($tab==='settings'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=settings')).'">Settings</a>';
    echo '<a class="nav-tab '.($tab==='logs'?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=logs')).'">Logs</a></nav>';
    if(!empty($_GET['roxy_grosses_notice'])){ $notice=sanitize_text_field(wp_unslash((string) $_GET['roxy_grosses_notice'])); $message=isset($_GET['message'])?sanitize_text_field(wp_unslash((string) $_GET['message'])):''; echo '<div class="'.esc_attr($notice==='success'?'notice notice-success':'notice notice-error').'"><p>'.esc_html($message).'</p></div>'; }
    if($tab==='settings'){ echo '<form method="post" action="options.php">'; settings_fields(self::OPTION_KEY); do_settings_sections('roxy-grosses'); submit_button('Save Grosses Settings'); echo '</form>'; self::render_test_tools($default_date,$default_advertiser_date); self::render_documentation_panel(); }
    elseif($tab==='live-shows'){ self::render_live_shows_tab($default_date); }
    elseif($tab==='rentals'){ self::render_rentals_tab(); }
    elseif($tab==='logs'){ self::render_logs_tab(); }
    elseif($tab==='legacy-weekly'){ self::render_legacy_weekly_tab(); }
    elseif($tab==='workbook'){ self::render_workbook_tab(self::workbook_year(),self::default_advertiser_month($timezone)); }
    elseif($tab==='daily'){ self::render_reports_tab($default_date, $selected_report, $saved_reports); }
    elseif($tab==='cashflow'){ self::render_cashflow_tab($default_date); }
    else { self::render_database_tab($default_date); }
    echo '</div>';
  }

  private static function workbook_year(): int {
    return isset($_GET['workbook_year']) ? max(2000, (int) $_GET['workbook_year']) : (int) wp_date('Y', null, new \DateTimeZone(self::get_report_timezone()));
  }

  private static function default_advertiser_month(\DateTimeZone $timezone): string {
    return (new \DateTimeImmutable('now', $timezone))->modify('first day of last month')->format('Y-m');
  }

  private static function render_cashflow_tab(string $default_date): void {
    $date = isset($_GET['cashflow_date']) ? sanitize_text_field(wp_unslash((string) $_GET['cashflow_date'])) : $default_date;
    echo '<h2>Daily financial cashflow</h2><p>Read-only provider snapshot. This is separate from Hollywood&#8217;s nominal ticket gross and does not alter saved reports, history, or send email.</p>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="cashflow"><input type="hidden" name="cashflow_load" value="1">';
    wp_nonce_field(self::CASHFLOW_NONCE_ACTION);
    echo '<label for="roxy-cashflow-date">Report date (' . esc_html(self::get_report_timezone()) . ')</label> <input id="roxy-cashflow-date" type="date" name="cashflow_date" value="'.esc_attr($date).'"> ';
    submit_button('Load provider totals', 'primary', 'submit', false);
    echo '</form>';
    if (empty($_GET['cashflow_load'])) {
      echo '<p>Choose a date and load provider data to calculate that day. This page makes read-only Square and WooCommerce API queries.</p>';
      return;
    }
    $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash((string) $_GET['_wpnonce'])) : '';
    if (!wp_verify_nonce($nonce, self::CASHFLOW_NONCE_ACTION)) {
      echo '<div class="notice notice-error"><p>The report request expired. Reload the page and try again.</p></div>';
      return;
    }
    try {
      $report = CashflowReport::for_day($date);
    } catch (\Throwable $error) {
      echo '<div class="notice notice-error"><p>'.esc_html($error->getMessage()).'</p></div>';
      if (strpos($error->getMessage(), 'gateway IDs') !== false) {
        echo '<p><a href="'.esc_url(admin_url('admin.php?page=roxy-grosses&tab=settings')).'">Configure payment gateway IDs in Grosses settings</a>.</p>';
      }
      return;
    }
    $totals = $report['totals'];
    $money = static fn(int $cents): string => '$' . number_format($cents / 100, 2, '.', ',');
    echo '<h3>'.esc_html($report['report_date']).' — provider cashflow snapshot</h3>';
    echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Source</th><th>Collected</th><th>Refunded</th><th>Net</th><th>Transactions</th></tr></thead><tbody>';
    echo '<tr><th>Square</th><td>'.esc_html($money((int) $totals['square_collected_cents'])).'</td><td>'.esc_html($money((int) $totals['square_refunded_cents'])).'</td><td>'.esc_html($money((int) ($totals['square_collected_cents'] - $totals['square_refunded_cents']))).'</td><td>'.esc_html((string) ($report['counts']['square_collections'] + $report['counts']['square_refunds'])).'</td></tr>';
    echo '<tr><th>WooCommerce</th><td>'.esc_html($money((int) $totals['woocommerce_collected_cents'])).'</td><td>'.esc_html($money((int) $totals['woocommerce_refunded_cents'])).'</td><td>'.esc_html($money((int) ($totals['woocommerce_collected_cents'] - $totals['woocommerce_refunded_cents']))).'</td><td>'.esc_html((string) ($report['counts']['woocommerce_collections'] + $report['counts']['woocommerce_refunds'])).'</td></tr>';
    echo '<tr><th>Combined</th><td>'.esc_html($money((int) $totals['total_collected_cents'])).'</td><td>'.esc_html($money((int) $totals['total_refunded_cents'])).'</td><td><strong>'.esc_html($money((int) $totals['net_cents'])).'</strong></td><td>—</td></tr></tbody></table>';
    echo '<p><strong>Date and amount basis:</strong> Square collections use completed payment creation time and Square payment amount (excluding tips); WooCommerce uses paid time and its recorded paid order total. Stripe orders explicitly marked as uncaptured are excluded, but amounts are not independently confirmed with payment providers or payout settlement, and processor fees are not subtracted. Refunds use a matched Square refund.updated timestamp when available, otherwise its update time; WooCommerce uses refund-record creation time. These refund dates are not bank-posting dates or settlement statements.</p>';
    $basis_labels = [
      'square_refund_completed_event' => 'matched Square refund.updated event',
      'square_updated_at_proxy' => 'Square updated_at proxy',
      'woocommerce_refund_creation_proxy' => 'WooCommerce refund-record creation proxy',
    ];
    $basis_parts = [];
    foreach (['square' => 'Square', 'woocommerce' => 'WooCommerce'] as $source => $label) {
      foreach (($report['refund_date_basis_counts'][$source] ?? []) as $basis => $count) {
        $basis_parts[] = (int) $count . ' ' . $label . ' refund' . ((int) $count === 1 ? '' : 's') . ': ' . ($basis_labels[$basis] ?? 'date basis unavailable');
      }
    }
    echo '<p><strong>Refund date evidence for this day:</strong> '.esc_html($basis_parts ? implode('; ', $basis_parts) : 'No included refunds.').'</p>';
    echo '<p>This live snapshot is not saved or emailed. Manual/offline WooCommerce gateways are excluded; only the explicitly configured online gateway IDs are included.</p>';
    $exceptions = $report['review_exceptions'] ?? [];
    $manual_refunds = $exceptions['woocommerce_manual_refunds'] ?? [];
    $square_returns = $exceptions['square_returns_and_exchanges'] ?? [];
    $unmatched_square_refunds = $exceptions['square_payment_refunds_without_itemized_returns'] ?? [];
    echo '<h3>Excluded items for review</h3><p>These records are shown for reconciliation only and are not included in collected, refunded, or net totals.</p>';
    if (!$manual_refunds && !$square_returns) {
      echo '<p>No manual WooCommerce refunds or completed Square returns/exchanges were found for this date.</p>';
    } else {
      echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Source</th><th>Record</th><th>Related order</th><th>Excluded amount</th><th>Review note</th></tr></thead><tbody>';
      foreach ($manual_refunds as $event) {
        echo '<tr><td>WooCommerce manual refund</td><td>#'.esc_html((string) $event['refund_id']).'</td><td>#'.esc_html((string) $event['order_id']).'</td><td>'.esc_html($money((int) $event['amount_cents'])).'</td><td>'.esc_html((string) $event['review']).'</td></tr>';
      }
      foreach ($square_returns as $event) {
        $tender_label = is_int($event['tender_cents'] ?? null) ? $money($event['tender_cents']).' in tenders' : 'Amount unavailable';
        echo '<tr><td>Square return / exchange</td><td>'.esc_html((string) $event['order_id']).'</td><td>—</td><td>'.esc_html($tender_label).'</td><td>'.esc_html((string) $event['review']).'</td></tr>';
      }
      echo '</tbody></table>';
    }
    $proxy_dated_square_refunds = $exceptions['square_refunds_using_update_time_proxy'] ?? [];
    echo '<h3>Included Square refunds using a proxy date</h3><p>These refunds remain included in Cashflow on Square’s update date, but the date is not confirmed by a matching refund.updated completion event. Review the provider record if the exact refund day matters; no ticket quantity is inferred here.</p>';
    if (!$proxy_dated_square_refunds) {
      echo '<p>No Square refunds on this date rely on the update-time proxy.</p>';
    } else {
      echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Refund</th><th>Payment</th><th>Associated order</th><th>Cashflow date</th><th>Included amount</th><th>Review note</th></tr></thead><tbody>';
      foreach ($proxy_dated_square_refunds as $event) {
        echo '<tr><td>'.esc_html((string) $event['refund_id']).'</td><td>'.esc_html((string) $event['payment_id']).'</td><td>'.esc_html((string) ($event['order_id'] ?: 'Unavailable')).'</td><td>'.esc_html((string) $event['refund_date']).'</td><td>'.esc_html($money((int) $event['amount_cents'])).'</td><td>'.esc_html((string) $event['review']).'</td></tr>';
      }
      echo '</tbody></table>';
    }
    echo '<h3>Included Square refunds with no matched itemized return</h3><p>These completed payment refunds are included in Cashflow, but no matching itemized return was found. If a refund was for tickets, review the related sale day; ticket quantities are not automatically deducted from the refund amount alone.</p>';
    if (!$unmatched_square_refunds) {
      echo '<p>No unmatched completed Square payment refunds were found for this date.</p>';
    } else {
      echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Refund</th><th>Payment</th><th>Associated order</th><th>Original sale date</th><th>Included amount</th><th>Review note</th></tr></thead><tbody>';
      foreach ($unmatched_square_refunds as $event) {
        echo '<tr><td>'.esc_html((string) $event['refund_id']).'</td><td>'.esc_html((string) $event['payment_id']).'</td><td>'.esc_html((string) ($event['order_id'] ?: 'Unavailable')).'</td><td>'.esc_html((string) ($event['original_sale_date'] ?: 'Unavailable')).'</td><td>'.esc_html($money((int) $event['amount_cents'])).'</td><td>'.esc_html((string) $event['review']).'</td></tr>';
      }
      echo '</tbody></table>';
    }
  }

  private static function render_database_tab(string $default_date): void {
    $per_page = 100;
    $search = isset($_GET['search']) ? sanitize_text_field(wp_unslash((string) $_GET['search'])) : '';
    $year = isset($_GET['history_year']) ? max(0, (int) $_GET['history_year']) : 0;
    $month = isset($_GET['history_month']) ? sanitize_text_field(wp_unslash((string) $_GET['history_month'])) : '';
    $day = isset($_GET['history_day']) ? sanitize_text_field(wp_unslash((string) $_GET['history_day'])) : '';
    $date_from = isset($_GET['history_from']) ? sanitize_text_field(wp_unslash((string) $_GET['history_from'])) : '';
    $date_to = isset($_GET['history_to']) ? sanitize_text_field(wp_unslash((string) $_GET['history_to'])) : '';
    $page_number = isset($_GET['movie_paged']) ? max(1, (int) $_GET['movie_paged']) : 1;
    $filters = array_filter([
      'search' => $search,
      'year' => $year ?: null,
      'month' => $month,
      'day' => $day,
      'date_from' => $date_from,
      'date_to' => $date_to,
    ]);
    $summary = Store::entries_summary($filters);
    $rows = Store::list_entries($filters, $per_page, ($page_number - 1) * $per_page);
    $years = Store::distinct_years();
    $edit_id = self::editing_row_id('movies');

    echo '<h2>Movies</h2><p>The movie grosses database is the source of truth. Pull from Square, then search by movie title, studio, genre, year, month, or day.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    wp_nonce_field('roxy_grosses_pull_database');
    echo '<input type="hidden" name="action" value="roxy_grosses_pull_database">';
    echo '<div><label for="roxy-grosses-pull-date"><strong>Manual pull date</strong></label><br><input id="roxy-grosses-pull-date" type="date" name="report_date" value="'.esc_attr($default_date).'"></div>';
    submit_button('Pull From Square','primary','submit',false);
    echo '</form>';

    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="database">';
    echo '<div><label><strong>Search</strong></label><br><input type="text" class="regular-text" name="search" value="'.esc_attr($search).'" placeholder="Movie, studio, or genre"></div>';
    echo '<div><label><strong>From</strong></label><br><input type="date" name="history_from" value="'.esc_attr($date_from).'"></div>';
    echo '<div><label><strong>To</strong></label><br><input type="date" name="history_to" value="'.esc_attr($date_to).'"></div>';
    echo '<div><label><strong>Year</strong></label><br><select name="history_year"><option value="0">All years</option>';
    foreach ($years as $option_year) { echo '<option value="'.esc_attr((string) $option_year).'" '.selected($year, $option_year, false).'>'.esc_html((string) $option_year).'</option>'; }
    echo '</select></div>';
    echo '<div><label><strong>Month</strong></label><br><input type="month" name="history_month" value="'.esc_attr($month).'"></div>';
    echo '<div><label><strong>Day</strong></label><br><input type="date" name="history_day" value="'.esc_attr($day).'"></div>';
    submit_button('Filter','secondary','',false);
    echo '</form>';
    self::render_filter_presets('movies', [
      'tab' => 'database',
      'search' => $search,
    ]);
    self::render_export_form('movies', [
      'search' => $search,
      'history_from' => $date_from,
      'history_to' => $date_to,
      'history_year' => $year,
      'history_month' => $month,
      'history_day' => $day,
    ]);

    echo '<div style="display:flex; gap:16px; flex-wrap:wrap; margin:16px 0;">';
    foreach ([
      ['Rows', number_format_i18n((int) ($summary['row_count'] ?? 0))],
      ['Admissions', number_format_i18n((int) ($summary['admissions'] ?? 0))],
      ['Ticket Gross', '$' . number_format((float) ($summary['gross'] ?? 0), 2)],
      ['Concessions Gross', '$' . number_format((float) ($summary['concessions'] ?? 0), 2)],
      ['Avg Ticket Gross / Row', '$' . number_format((float) ($summary['average_gross'] ?? 0), 2)],
      ['Avg Concessions / Row', '$' . number_format((float) ($summary['average_concessions'] ?? 0), 2)],
    ] as $card) {
      echo '<div style="min-width:200px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:24px; font-weight:600; margin-top:8px;">'.esc_html($card[1]).'</div></div>';
    }
    echo '</div>';

    echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Movie</th><th>Studio</th><th>Genre</th><th>Show Time</th><th>Total</th><th>General</th><th>Discount</th><th>Group</th><th>Free</th><th>Gross</th><th>Concessions</th><th>Actions</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $row_id = (int) ($row['id'] ?? 0);
      echo '<tr><td>'.esc_html((string) ($row['report_date'] ?? '')).'</td><td>'.esc_html((string) ($row['movie_title'] ?? '')).'</td><td>'.esc_html((string) ($row['studio'] ?? '')).'</td><td>'.esc_html((string) ($row['genre'] ?? '')).'</td><td>'.esc_html((string) ($row['show_time'] ?? '')).'</td><td>'.esc_html(number_format_i18n((int) ($row['total_tickets'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['general_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['discount_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['group_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['live_qty'] ?? 0))).'</td><td>$'.esc_html(number_format((float) ($row['gross_total'] ?? 0), 2)).'</td><td>$'.esc_html(number_format((float) ($row['concessions_total'] ?? 0), 2)).'</td><td><a class="button button-small" href="'.esc_url(self::edit_url('movies', $row_id, [
        'tab' => 'database',
        'search' => $search,
        'history_from' => $date_from,
        'history_to' => $date_to,
        'history_year' => $year ?: null,
        'history_month' => $month,
        'history_day' => $day,
      ])).'">Edit</a></td></tr>';
      if ($edit_id === $row_id) {
        self::render_movie_edit_row($row, $search, $year, $month, $day, $date_from, $date_to);
      }
    }
    if (!$rows) echo '<tr><td colspan="13">No grosses rows match the current filters.</td></tr>';
    echo '</tbody></table>';
    self::render_pagination($summary['row_count'] ?? 0, $per_page, $page_number, 'movie_paged', [
      'page' => 'roxy-grosses',
      'tab' => 'database',
      'search' => $search,
      'history_from' => $date_from,
      'history_to' => $date_to,
      'history_year' => $year ?: null,
      'history_month' => $month,
      'history_day' => $day,
    ]);
  }

  private static function render_live_shows_tab(string $default_date): void {
    $per_page = 100;
    $search = isset($_GET['live_search']) ? sanitize_text_field(wp_unslash((string) $_GET['live_search'])) : '';
    $year = isset($_GET['live_year']) ? max(0, (int) $_GET['live_year']) : 0;
    $month = isset($_GET['live_month']) ? sanitize_text_field(wp_unslash((string) $_GET['live_month'])) : '';
    $day = isset($_GET['live_day']) ? sanitize_text_field(wp_unslash((string) $_GET['live_day'])) : '';
    $date_from = isset($_GET['live_from']) ? sanitize_text_field(wp_unslash((string) $_GET['live_from'])) : '';
    $date_to = isset($_GET['live_to']) ? sanitize_text_field(wp_unslash((string) $_GET['live_to'])) : '';
    $page_number = isset($_GET['live_paged']) ? max(1, (int) $_GET['live_paged']) : 1;
    $filters = array_filter([
      'search' => $search,
      'year' => $year ?: null,
      'month' => $month,
      'day' => $day,
      'date_from' => $date_from,
      'date_to' => $date_to,
    ]);
    $summary = Store::live_entries_summary($filters);
    $rows = Store::list_live_entries($filters, $per_page, ($page_number - 1) * $per_page);
    $years = Store::distinct_live_years();
    $edit_id = self::editing_row_id('live');

    echo '<h2>Live Shows</h2><p>Track live show attendance and gross with online tickets from Show Tickets and door tickets from Square.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    wp_nonce_field('roxy_grosses_pull_live_database');
    echo '<input type="hidden" name="action" value="roxy_grosses_pull_live_database">';
    echo '<div><label for="roxy-grosses-live-pull-date"><strong>Manual pull date</strong></label><br><input id="roxy-grosses-live-pull-date" type="date" name="report_date" value="'.esc_attr($default_date).'"></div>';
    submit_button('Pull From Square','primary','submit',false);
    echo '</form>';

    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="live-shows">';
    echo '<div><label><strong>Search</strong></label><br><input type="text" class="regular-text" name="live_search" value="'.esc_attr($search).'" placeholder="Show title"></div>';
    echo '<div><label><strong>From</strong></label><br><input type="date" name="live_from" value="'.esc_attr($date_from).'"></div>';
    echo '<div><label><strong>To</strong></label><br><input type="date" name="live_to" value="'.esc_attr($date_to).'"></div>';
    echo '<div><label><strong>Year</strong></label><br><select name="live_year"><option value="0">All years</option>';
    foreach ($years as $option_year) { echo '<option value="'.esc_attr((string) $option_year).'" '.selected($year, $option_year, false).'>'.esc_html((string) $option_year).'</option>'; }
    echo '</select></div>';
    echo '<div><label><strong>Month</strong></label><br><input type="month" name="live_month" value="'.esc_attr($month).'"></div>';
    echo '<div><label><strong>Day</strong></label><br><input type="date" name="live_day" value="'.esc_attr($day).'"></div>';
    submit_button('Filter','secondary','',false);
    echo '</form>';
    self::render_filter_presets('live', [
      'tab' => 'live-shows',
      'live_search' => $search,
    ]);
    self::render_export_form('live', [
      'live_search' => $search,
      'live_from' => $date_from,
      'live_to' => $date_to,
      'live_year' => $year,
      'live_month' => $month,
      'live_day' => $day,
    ]);

    echo '<div style="display:flex; gap:16px; flex-wrap:wrap; margin:16px 0;">';
    foreach ([
      ['Rows', number_format_i18n((int) ($summary['row_count'] ?? 0))],
      ['Attendance', number_format_i18n((int) ($summary['admissions'] ?? 0))],
      ['Ticket Gross', '$' . number_format((float) ($summary['gross'] ?? 0), 2)],
      ['Concessions Gross', '$' . number_format((float) ($summary['concessions'] ?? 0), 2)],
      ['Avg Ticket Gross / Row', '$' . number_format((float) ($summary['average_gross'] ?? 0), 2)],
      ['Avg Concessions / Row', '$' . number_format((float) ($summary['average_concessions'] ?? 0), 2)],
    ] as $card) {
      echo '<div style="min-width:200px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:24px; font-weight:600; margin-top:8px;">'.esc_html($card[1]).'</div></div>';
    }
    echo '</div>';

    echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Show</th><th>Show Time</th><th>Total</th><th>Presale Tickets</th><th>Online Ticket</th><th>Door Ticket</th><th>Group/Subscriber</th><th>Ticket Gross</th><th>Roxy Ticket Share</th><th>Performer Ticket Share</th><th>Flat Transfer</th><th>Roxy Net (incl. concessions)</th><th>Performer Net</th><th>Concessions</th><th>Actions</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $row_id = (int) ($row['id'] ?? 0);
      $split = Store::live_financial_split($row);
      $transfer = (float) $split['transfer_to_roxy'];
      echo '<tr><td>'.esc_html((string) ($row['report_date'] ?? '')).'</td><td>'.esc_html((string) ($row['show_title'] ?? '')).'</td><td>'.esc_html((string) ($row['show_time'] ?? '')).'</td><td>'.esc_html(number_format_i18n((int) ($row['total_tickets'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['presale_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['online_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['door_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['group_sub_qty'] ?? 0))).'</td><td>$'.esc_html(number_format($split['ticket_gross'], 2)).'</td><td>$'.esc_html(number_format($split['roxy_ticket_share'], 2)).' ('.esc_html(number_format($split['roxy_share_percent'], 2)).'%)</td><td>$'.esc_html(number_format($split['performer_ticket_share'], 2)).'</td><td>'.esc_html(($transfer > 0 ? '+' : ($transfer < 0 ? '-' : '')).'$'.number_format(abs($transfer), 2)).'</td><td>$'.esc_html(number_format($split['roxy_net'], 2)).'</td><td>$'.esc_html(number_format($split['performer_net'], 2)).'</td><td>$'.esc_html(number_format((float) ($row['concessions_total'] ?? 0), 2)).'</td><td><a class="button button-small" href="'.esc_url(self::edit_url('live', $row_id, [
        'tab' => 'live-shows',
        'live_search' => $search,
        'live_from' => $date_from,
        'live_to' => $date_to,
        'live_year' => $year ?: null,
        'live_month' => $month,
        'live_day' => $day,
      ])).'">Edit</a></td></tr>';
      if ($edit_id === $row_id) {
        self::render_live_edit_row($row, $search, $year, $month, $day, $date_from, $date_to);
      }
    }
    if (!$rows) echo '<tr><td colspan="16">No live show rows match the current filters.</td></tr>';
    echo '</tbody></table>';
    echo '<p><small>Set Roxy\'s ticket share and any flat transfer from Edit. The performer receives the remaining ticket share. Positive transfer = the performer pays Roxy; negative transfer = Roxy pays the performer. Roxy Net includes concessions gross. Taxes, processing fees, and concession costs are not deducted.</small></p>';
    self::render_pagination($summary['row_count'] ?? 0, $per_page, $page_number, 'live_paged', [
      'page' => 'roxy-grosses',
      'tab' => 'live-shows',
      'live_search' => $search,
      'live_from' => $date_from,
      'live_to' => $date_to,
      'live_year' => $year ?: null,
      'live_month' => $month,
      'live_day' => $day,
    ]);
  }

  private static function render_rentals_tab(): void {
    $per_page = 100;
    $search = isset($_GET['rental_search']) ? sanitize_text_field(wp_unslash((string) $_GET['rental_search'])) : '';
    $year = isset($_GET['rental_year']) ? max(0, (int) $_GET['rental_year']) : 0;
    $month = isset($_GET['rental_month']) ? sanitize_text_field(wp_unslash((string) $_GET['rental_month'])) : '';
    $day = isset($_GET['rental_day']) ? sanitize_text_field(wp_unslash((string) $_GET['rental_day'])) : '';
    $date_from = isset($_GET['rental_from']) ? sanitize_text_field(wp_unslash((string) $_GET['rental_from'])) : '';
    $date_to = isset($_GET['rental_to']) ? sanitize_text_field(wp_unslash((string) $_GET['rental_to'])) : '';
    $page_number = isset($_GET['rental_paged']) ? max(1, (int) $_GET['rental_paged']) : 1;
    $filters = array_filter([
      'search' => $search,
      'year' => $year ?: null,
      'month' => $month,
      'day' => $day,
      'date_from' => $date_from,
      'date_to' => $date_to,
    ]);
    $rows = Store::list_rental_entries($filters, $per_page, ($page_number - 1) * $per_page);
    $summary = Store::rental_entries_summary($filters);
    $years = Store::distinct_rental_years();
    $edit_id = self::editing_row_id('rentals');
    $report_timezone = new \DateTimeZone(Settings::get_report_timezone());
    $today = wp_date('Y-m-d', null, $report_timezone);
    $year_start = wp_date('Y-01-01', null, $report_timezone);

    echo '<h2>Rentals</h2><p>This tab stores private rentals, field trips, reward days, and other invoice-backed special bookings separately from movies and public live shows.</p>';
    echo '<div style="margin:16px 0; padding:16px; background:#fff; border:1px solid #dcdcde;">';
    echo '<h3 style="margin-top:0;">Sync private bookings</h3><p>Import private bookings from Roxy Event Booking and refresh their Square concessions for the selected dates. This does not send any email or change orders.</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    echo '<input type="hidden" name="action" value="roxy_grosses_sync_private_bookings">';
    wp_nonce_field('roxy_grosses_sync_private_bookings');
    echo '<label style="margin-right:12px;">From <input type="date" name="date_from" required value="'.esc_attr($year_start).'" max="'.esc_attr($today).'"></label>';
    echo '<label style="margin-right:12px;">Through <input type="date" name="date_to" required value="'.esc_attr($today).'" max="'.esc_attr($today).'"></label>';
    submit_button('Sync Private Bookings', 'secondary', 'submit', false);
    echo '</form></div>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="rentals">';
    echo '<div><label><strong>Search</strong></label><br><input type="text" class="regular-text" name="rental_search" value="'.esc_attr($search).'" placeholder="Rental title or customer"></div>';
    echo '<div><label><strong>From</strong></label><br><input type="date" name="rental_from" value="'.esc_attr($date_from).'"></div>';
    echo '<div><label><strong>To</strong></label><br><input type="date" name="rental_to" value="'.esc_attr($date_to).'"></div>';
    echo '<div><label><strong>Year</strong></label><br><select name="rental_year"><option value="0">All years</option>';
    foreach ($years as $option_year) { echo '<option value="'.esc_attr((string) $option_year).'" '.selected($year, $option_year, false).'>'.esc_html((string) $option_year).'</option>'; }
    echo '</select></div>';
    echo '<div><label><strong>Month</strong></label><br><input type="month" name="rental_month" value="'.esc_attr($month).'"></div>';
    echo '<div><label><strong>Day</strong></label><br><input type="date" name="rental_day" value="'.esc_attr($day).'"></div>';
    submit_button('Filter','secondary','',false);
    echo '</form>';
    self::render_filter_presets('rentals', [
      'tab' => 'rentals',
      'rental_search' => $search,
    ]);
    self::render_export_form('rentals', [
      'rental_search' => $search,
      'rental_from' => $date_from,
      'rental_to' => $date_to,
      'rental_year' => $year,
      'rental_month' => $month,
      'rental_day' => $day,
    ]);

    echo '<div style="display:flex; gap:16px; flex-wrap:wrap; margin:16px 0;">';
    foreach ([
      ['Rows', number_format_i18n((int) ($summary['row_count'] ?? 0))],
      ['Invoice Gross', '$' . number_format((float) ($summary['invoice_total'] ?? 0), 2)],
      ['Concessions Gross', '$' . number_format((float) ($summary['concessions'] ?? 0), 2)],
      ['Avg Invoice / Row', '$' . number_format((float) ($summary['average_invoice'] ?? 0), 2)],
      ['Avg Concessions / Row', '$' . number_format((float) ($summary['average_concessions'] ?? 0), 2)],
    ] as $card) {
      echo '<div style="min-width:200px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:24px; font-weight:600; margin-top:8px;">'.esc_html($card[1]).'</div></div>';
    }
    echo '</div>';

    echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Rental</th><th>Type</th><th>Customer</th><th>Status</th><th>Invoice</th><th>Concessions</th><th>Notes</th><th>Actions</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $row_id = (int) ($row['id'] ?? 0);
      echo '<tr><td>'.esc_html((string) ($row['report_date'] ?? '')).'</td><td>'.esc_html((string) ($row['rental_title'] ?? '')).'</td><td>'.esc_html((string) ($row['rental_type'] ?? '')).'</td><td>'.esc_html((string) ($row['customer_name'] ?? '')).'</td><td>'.esc_html((string) ($row['status'] ?? '')).'</td><td>$'.esc_html(number_format((float) ($row['invoice_amount'] ?? 0), 2)).'</td><td>$'.esc_html(number_format((float) ($row['concessions_total'] ?? 0), 2)).'</td><td>'.esc_html((string) ($row['notes'] ?? '')).'</td><td><a class="button button-small" href="'.esc_url(self::edit_url('rentals', $row_id, [
        'tab' => 'rentals',
        'rental_search' => $search,
        'rental_from' => $date_from,
        'rental_to' => $date_to,
        'rental_year' => $year ?: null,
        'rental_month' => $month,
        'rental_day' => $day,
      ])).'">Edit</a></td></tr>';
      if ($edit_id === $row_id) {
        self::render_rental_edit_row($row, $search, $year, $month, $day, $date_from, $date_to);
      }
    }
    if (!$rows) echo '<tr><td colspan="9">No rentals match the current filters.</td></tr>';
    echo '</tbody></table>';
    self::render_pagination($summary['row_count'] ?? 0, $per_page, $page_number, 'rental_paged', [
      'page' => 'roxy-grosses',
      'tab' => 'rentals',
      'rental_search' => $search,
      'rental_from' => $date_from,
      'rental_to' => $date_to,
      'rental_year' => $year ?: null,
      'rental_month' => $month,
      'rental_day' => $day,
    ]);
  }

  private static function render_legacy_weekly_tab(): void {
    $per_page = 100;
    $search = isset($_GET['legacy_search']) ? sanitize_text_field(wp_unslash((string) $_GET['legacy_search'])) : '';
    $year = isset($_GET['legacy_year']) ? max(0, (int) $_GET['legacy_year']) : 0;
    $month = isset($_GET['legacy_month']) ? sanitize_text_field(wp_unslash((string) $_GET['legacy_month'])) : '';
    $day = isset($_GET['legacy_day']) ? sanitize_text_field(wp_unslash((string) $_GET['legacy_day'])) : '';
    $date_from = isset($_GET['legacy_from']) ? sanitize_text_field(wp_unslash((string) $_GET['legacy_from'])) : '';
    $date_to = isset($_GET['legacy_to']) ? sanitize_text_field(wp_unslash((string) $_GET['legacy_to'])) : '';
    $page_number = isset($_GET['legacy_paged']) ? max(1, (int) $_GET['legacy_paged']) : 1;
    $filters = array_filter([
      'search' => $search,
      'year' => $year ?: null,
      'month' => $month,
      'day' => $day,
      'date_from' => $date_from,
      'date_to' => $date_to,
    ]);
    $rows = Store::list_legacy_weekly($filters, $per_page, ($page_number - 1) * $per_page);
    $summary = Store::legacy_weekly_summary($filters);
    $years = Store::distinct_legacy_weekly_years();
    $edit_id = self::editing_row_id('legacy');

    echo '<h2>Legacy Movies</h2><p>This tab stores the previous owner\'s weekly attendance workbook as a separate historical dataset. It is weekly, multi-theater legacy data and does not affect the modern daily movie database.</p>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="legacy-weekly">';
    echo '<div><label><strong>Search</strong></label><br><input type="text" class="regular-text" name="legacy_search" value="'.esc_attr($search).'" placeholder="Movie title"></div>';
    echo '<div><label><strong>From</strong></label><br><input type="date" name="legacy_from" value="'.esc_attr($date_from).'"></div>';
    echo '<div><label><strong>To</strong></label><br><input type="date" name="legacy_to" value="'.esc_attr($date_to).'"></div>';
    echo '<div><label><strong>Year</strong></label><br><select name="legacy_year"><option value="0">All years</option>';
    foreach ($years as $option_year) { echo '<option value="'.esc_attr((string) $option_year).'" '.selected($year, $option_year, false).'>'.esc_html((string) $option_year).'</option>'; }
    echo '</select></div>';
    echo '<div><label><strong>Month</strong></label><br><input type="month" name="legacy_month" value="'.esc_attr($month).'"></div>';
    echo '<div><label><strong>Week Of</strong></label><br><input type="date" name="legacy_day" value="'.esc_attr($day).'"></div>';
    submit_button('Filter','secondary','',false);
    echo '</form>';
    self::render_filter_presets('legacy', [
      'tab' => 'legacy-weekly',
      'legacy_search' => $search,
    ]);
    self::render_export_form('legacy', [
      'legacy_search' => $search,
      'legacy_from' => $date_from,
      'legacy_to' => $date_to,
      'legacy_year' => $year,
      'legacy_month' => $month,
      'legacy_day' => $day,
    ]);

    echo '<div style="display:flex; gap:16px; flex-wrap:wrap; margin:16px 0;">';
    foreach ([
      ['Rows', number_format_i18n((int) ($summary['row_count'] ?? 0))],
      ['Attendance', number_format_i18n((int) ($summary['attendance'] ?? 0))],
      ['Ticket Gross', '$' . number_format((float) ($summary['gross'] ?? 0), 2)],
      ['Concessions Gross', '$' . number_format((float) ($summary['concessions'] ?? 0), 2)],
      ['Avg Ticket Gross / Row', '$' . number_format((float) ($summary['average_gross'] ?? 0), 2)],
      ['Avg Concessions / Row', '$' . number_format((float) ($summary['average_concessions'] ?? 0), 2)],
    ] as $card) {
      echo '<div style="min-width:200px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:24px; font-weight:600; margin-top:8px;">'.esc_html($card[1]).'</div></div>';
    }
    echo '</div>';

    echo '<table class="widefat striped"><thead><tr><th>Week Of</th><th>Week End</th><th>Movie</th><th>Rating</th><th>Weeks</th><th>General</th><th>Discount</th><th>Free</th><th>Total</th><th>Ticket Gross</th><th>Concessions</th><th>Actions</th></tr></thead><tbody>';
    foreach ($rows as $row) {
      $row_id = (int) ($row['id'] ?? 0);
      echo '<tr><td>'.esc_html((string) ($row['week_start_date'] ?? '')).'</td><td>'.esc_html((string) ($row['week_end_date'] ?? '')).'</td><td>'.esc_html((string) ($row['movie_title'] ?? '')).'</td><td>'.esc_html((string) ($row['rating'] ?? '')).'</td><td>'.esc_html((string) ($row['weeks_run'] ?? '')).'</td><td>'.esc_html(number_format_i18n((int) ($row['general_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['discount_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['free_qty'] ?? 0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['total_attendance'] ?? 0))).'</td><td>$'.esc_html(number_format((float) ($row['gross_total'] ?? 0), 2)).'</td><td>$'.esc_html(number_format((float) ($row['concessions_total'] ?? 0), 2)).'</td><td><a class="button button-small" href="'.esc_url(self::edit_url('legacy', $row_id, [
        'tab' => 'legacy-weekly',
        'legacy_search' => $search,
        'legacy_from' => $date_from,
        'legacy_to' => $date_to,
        'legacy_year' => $year ?: null,
        'legacy_month' => $month,
        'legacy_day' => $day,
      ])).'">Edit</a></td></tr>';
      if ($edit_id === $row_id) {
        self::render_legacy_edit_row($row, $search, $year, $month, $day, $date_from, $date_to);
      }
    }
    if (!$rows) echo '<tr><td colspan="12">No legacy weekly rows match the current filters.</td></tr>';
    echo '</tbody></table>';
    self::render_pagination($summary['row_count'] ?? 0, $per_page, $page_number, 'legacy_paged', [
      'page' => 'roxy-grosses',
      'tab' => 'legacy-weekly',
      'legacy_search' => $search,
      'legacy_from' => $date_from,
      'legacy_to' => $date_to,
      'legacy_year' => $year ?: null,
      'legacy_month' => $month,
      'legacy_day' => $day,
    ]);
  }

  private static function render_pagination(int $total_rows, int $per_page, int $current_page, string $page_key, array $query_args): void {
    $total_pages = max(1, (int) ceil($total_rows / max(1, $per_page)));
    if ($total_pages <= 1) {
      return;
    }

    $base_args = array_filter($query_args, static function ($value) {
      return $value !== null && $value !== '';
    });
    unset($base_args[$page_key]);

    echo '<div class="tablenav"><div class="tablenav-pages" style="margin:12px 0 0 auto;">';
    echo paginate_links([
      'base' => add_query_arg(array_merge($base_args, [$page_key => '%#%']), admin_url('admin.php')),
      'format' => '',
      'prev_text' => '&laquo;',
      'next_text' => '&raquo;',
      'current' => $current_page,
      'total' => $total_pages,
    ]);
    echo '</div></div>';
  }

  private static function render_logs_tab(): void {
    $timezone = new \DateTimeZone(self::get_report_timezone());
    $default_to = wp_date('Y-m-d', null, $timezone);
    $default_from = wp_date('Y-m-d', time() - (6 * DAY_IN_SECONDS), $timezone);
    $log_default_from = wp_date('Y-m-d', time() - (29 * DAY_IN_SECONDS), $timezone);
    $search = isset($_GET['log_search']) ? sanitize_text_field(wp_unslash((string) $_GET['log_search'])) : '';
    $event_type = isset($_GET['log_event_type']) ? sanitize_key((string) wp_unslash($_GET['log_event_type'])) : '';
    $success_raw = isset($_GET['log_success']) ? sanitize_text_field(wp_unslash((string) $_GET['log_success'])) : '';
    $log_from = isset($_GET['log_from']) ? sanitize_text_field(wp_unslash((string) $_GET['log_from'])) : $log_default_from;
    $log_to = isset($_GET['log_to']) ? sanitize_text_field(wp_unslash((string) $_GET['log_to'])) : $default_to;
    $page_number = isset($_GET['logs_paged']) ? max(1, (int) $_GET['logs_paged']) : 1;
    $per_page = 100;
    $log_filters = array_filter([
      'search' => $search,
      'event_type' => $event_type,
      'date_from' => $log_from,
      'date_to' => $log_to,
    ], static function ($value) {
      return $value !== null && $value !== '';
    });
    if (in_array($success_raw, ['review', 'success', 'failed'], true)) $log_filters['result'] = $success_raw;
    $total_logs = Store::count_logs($log_filters);
    $logs = Store::list_logs($log_filters, $per_page, ($page_number - 1) * $per_page);
    $event_types = ['anomaly','send_advertiser_summary','send_live_report','send_report','send_saved_report','sync_tables','scheduled_sync','save_draft','import'];
    $run_reconciliation = !empty($_GET['run_reconciliation']);
    $rec_from = isset($_GET['reconciliation_from']) ? sanitize_text_field(wp_unslash((string) $_GET['reconciliation_from'])) : $default_from;
    $rec_to = isset($_GET['reconciliation_to']) ? sanitize_text_field(wp_unslash((string) $_GET['reconciliation_to'])) : $default_to;
    $reconciliation_error = '';
    try {
      $reconciliation = $run_reconciliation ? Reporter::reconciliation_rows($rec_from, $rec_to) : [];
    } catch (\Throwable $error) {
      $reconciliation = [];
      $reconciliation_error = 'Reconciliation could not be completed because one or more report totals could not be read. No report rows were changed.';
    }
    echo '<h2>Logs</h2><p>Review database pulls, daily email sends, advertiser sends, anomalies, and reconciliation gaps.</p>';
    echo '<h3>Log Entries</h3><p>Showing the most recent matching log entries. Use filters to narrow results and page through older activity.</p>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="logs">';
    echo '<div><label><strong>Search</strong></label><br><input type="text" class="regular-text" name="log_search" value="'.esc_attr($search).'" placeholder="Event, mode, message, date"></div>';
    echo '<div><label><strong>Event</strong></label><br><select name="log_event_type"><option value="">All events</option>';
    foreach ($event_types as $option_event_type) {
      echo '<option value="'.esc_attr($option_event_type).'" '.selected($event_type, $option_event_type, false).'>'.esc_html($option_event_type).'</option>';
    }
    echo '</select></div>';
    echo '<div><label><strong>Result</strong></label><br><select name="log_success">';
    echo '<option value="">All results</option>';
    echo '<option value="review" '.selected($success_raw, 'review', false).'>Review</option>';
    echo '<option value="success" '.selected($success_raw, 'success', false).'>Success</option>';
    echo '<option value="failed" '.selected($success_raw, 'failed', false).'>Failed</option>';
    echo '</select></div>';
    echo '<div><label><strong>From</strong></label><br><input type="date" name="log_from" value="'.esc_attr($log_from).'"></div>';
    echo '<div><label><strong>To</strong></label><br><input type="date" name="log_to" value="'.esc_attr($log_to).'"></div>';
    submit_button('Filter Logs','secondary','',false);
    echo '</form>';
    echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Time</th><th>Event</th><th>Mode</th><th>Report ID</th><th>End Date</th><th>Result</th><th>Message</th></tr></thead><tbody>';
    foreach($logs as $log_row){
      $result_label = self::log_result_label($log_row);
      echo '<tr><td>'.esc_html((string) $log_row['created_at']).'</td><td>'.esc_html((string) $log_row['event_type']).'</td><td>'.esc_html((string) $log_row['mode']).'</td><td>'.esc_html(!empty($log_row['report_id'])?(string) $log_row['report_id']:'-').'</td><td>'.esc_html((string) ($log_row['report_end_date']?:'-')).'</td><td>'.esc_html($result_label).'</td><td>'.esc_html((string) $log_row['message']).'</td></tr>';
    }
    if(!$logs) echo '<tr><td colspan="7">No log entries matched these filters.</td></tr>'; echo '</tbody></table>';
    self::render_pagination($total_logs, $per_page, $page_number, 'logs_paged', [
      'page' => 'roxy-grosses',
      'tab' => 'logs',
      'log_search' => $search,
      'log_event_type' => $event_type,
      'log_success' => $success_raw,
      'log_from' => $log_from,
      'log_to' => $log_to,
    ]);
    echo '<hr><h3>Email Send Guard</h3><p>These durable records prevent scheduled and manual reports for the same period from being sent twice. “Accepted” means WordPress accepted the message for handling, not that delivery was confirmed. “Sending” or “Uncertain” requires review; no automatic retry is available.</p>';
    try {
      $outbox_rows = EmailOutbox::recent(50);
      echo '<table class="widefat striped" style="max-width:1100px"><thead><tr><th>Created (UTC)</th><th>Type</th><th>Source</th><th>Report date</th><th>Status</th><th>Mode</th><th>Review note</th></tr></thead><tbody>';
      foreach ($outbox_rows as $outbox_row) {
        $context = json_decode((string) ($outbox_row['context_json'] ?? ''), true);
        echo '<tr><td>'.esc_html((string) ($outbox_row['created_at'] ?? '')).'</td><td>'.esc_html((string) ($outbox_row['kind'] ?? '')).'</td><td>'.esc_html((string) ($outbox_row['source_id'] ?? '0')).'</td><td>'.esc_html((string) (($outbox_row['report_date'] ?? '') ?: '-')).'</td><td><strong>'.esc_html(ucfirst((string) ($outbox_row['status'] ?? 'unknown'))).'</strong></td><td>'.esc_html((string) (is_array($context) ? ($context['mode'] ?? '') : '')).'</td><td>'.esc_html((string) (($outbox_row['error_text'] ?? '') ?: 'No exception recorded; verify through the mail provider if needed.')).'</td></tr>';
      }
      if (!$outbox_rows) echo '<tr><td colspan="7">No email attempts have been recorded.</td></tr>';
      echo '</tbody></table>';
    } catch (\Throwable $outbox_error) {
      echo '<div class="notice notice-error"><p>Email outbox could not be read. Sends fail closed while the guard is unavailable.</p></div>';
    }
    echo '<hr><h3>Reconciliation</h3><p>Compare Square In Store Purchase totals against the concessions currently assigned across Movies, Live Shows, and Rentals. This can be slower on larger date ranges, so it only runs when requested.</p>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="logs"><input type="hidden" name="run_reconciliation" value="1">';
    echo '<div><label><strong>From</strong></label><br><input type="date" name="reconciliation_from" value="'.esc_attr($rec_from).'"></div>';
    echo '<div><label><strong>To</strong></label><br><input type="date" name="reconciliation_to" value="'.esc_attr($rec_to).'"></div>';
    submit_button('Run Reconciliation','secondary','',false);
    echo '</form>';
    if ($run_reconciliation) {
      if ($reconciliation_error !== '') echo '<div class="notice notice-error inline"><p>'.esc_html($reconciliation_error).'</p></div>';
      echo '<table class="widefat striped" style="margin-bottom:24px;"><thead><tr><th>Date</th><th>Square</th><th>Movies</th><th>Live Shows</th><th>Rentals</th><th>Assigned</th><th>Difference</th></tr></thead><tbody>';
      foreach ($reconciliation as $row) {
        echo '<tr><td>'.esc_html((string) $row['date']).'</td><td>$'.esc_html(number_format((float) $row['square_total'], 2)).'</td><td>$'.esc_html(number_format((float) $row['movies'], 2)).'</td><td>$'.esc_html(number_format((float) $row['live'], 2)).'</td><td>$'.esc_html(number_format((float) $row['rentals'], 2)).'</td><td>$'.esc_html(number_format((float) $row['assigned_total'], 2)).'</td><td>$'.esc_html(number_format((float) $row['difference'], 2)).'</td></tr>';
      }
      if(!$reconciliation && $reconciliation_error === '') echo '<tr><td colspan="7">No reconciliation differences were found in this date range.</td></tr>';
      echo '</tbody></table>';
    } else {
      echo '<p><em>Reconciliation has not run yet for this page load. Use the form above when you want to check a date range.</em></p>';
    }
    echo '<hr><h3 id="roxy-unmatched-concessions">Unmatched Square Concessions</h3><p>Eligible Square concession lines that could not be assigned to a show are saved here. Resolve an item after reviewing it; this only acknowledges the queue entry and never edits a report. If a later pull still cannot match the line, it will reopen.</p>';
    $unmatched_notice = isset($_GET['unmatched_notice']) ? sanitize_key(wp_unslash((string) $_GET['unmatched_notice'])) : '';
    if ($unmatched_notice === 'resolved') echo '<div class="notice notice-success inline"><p>Unmatched concession item resolved.</p></div>';
    elseif ($unmatched_notice === 'unchanged') echo '<div class="notice notice-info inline"><p>That item was already resolved or no longer available.</p></div>';
    try {
      $unmatched_rows = Store::list_unmatched_concession_lines('all', 100);
      echo '<table class="widefat striped"><thead><tr><th>Report date</th><th>Square order</th><th>Item</th><th>Closed</th><th>Amount</th><th>Reason</th><th>Status</th><th>Last seen / occurrences</th><th>Action</th></tr></thead><tbody>';
      foreach ($unmatched_rows as $unmatched_row) {
        $id = (int) ($unmatched_row['id'] ?? 0);
        $is_open = (string) ($unmatched_row['status'] ?? '') === 'open';
        echo '<tr><td>'.esc_html((string) ($unmatched_row['report_date'] ?? '')).'</td><td>'.esc_html((string) (($unmatched_row['square_order_id'] ?? '') ?: 'Unavailable')).'</td><td>'.esc_html((string) (($unmatched_row['item_name'] ?? '') ?: 'Unnamed item')).'<br><small>Catalog ID: '.esc_html((string) (($unmatched_row['catalog_object_id'] ?? '') ?: '-')).' · Line: '.esc_html((string) (($unmatched_row['square_line_uid'] ?? '') ?: '-')).'</small></td><td>'.esc_html((string) ($unmatched_row['closed_at'] ?? '')).'</td><td>$'.esc_html(number_format(((int) ($unmatched_row['amount_cents'] ?? 0)) / 100, 2, '.', ',')).'</td><td>'.esc_html((string) ($unmatched_row['reason'] ?? '')).'</td><td>'.esc_html(ucfirst((string) ($unmatched_row['status'] ?? 'unknown'))).($is_open ? '' : '<br><small>Resolved '.esc_html((string) ($unmatched_row['resolved_at'] ?? '')).'</small>').'</td><td>'.esc_html((string) ($unmatched_row['last_seen_at'] ?? '')).' / '.esc_html((string) ($unmatched_row['occurrences'] ?? '1')).'</td><td>';
        if ($is_open && $id > 0) {
          echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
          wp_nonce_field('roxy_grosses_resolve_unmatched_concession_' . $id);
          echo '<input type="hidden" name="action" value="roxy_grosses_resolve_unmatched_concession"><input type="hidden" name="item_id" value="'.esc_attr((string) $id).'">';
          submit_button('Resolve','secondary','submit',false);
          echo '</form>';
        } else echo '—';
        echo '</td></tr>';
      }
      if (!$unmatched_rows) echo '<tr><td colspan="9">No unmatched Square concession lines have been recorded.</td></tr>';
      echo '</tbody></table>';
    } catch (\Throwable $unmatched_error) {
      echo '<div class="notice notice-error inline"><p>The unmatched-concession review queue could not be read. Allocation refreshes fail closed when an eligible line has no matching show.</p></div>';
    }
  }

  private static function render_test_tools(string $default_date, string $default_advertiser_date): void {
    $timezone = new \DateTimeZone(self::get_report_timezone());
    $default_advertiser_end = (new \DateTimeImmutable($default_advertiser_date . ' 00:00:00', $timezone))->modify('first day of last month')->format('Y-m');
    $default_advertiser_start = $default_advertiser_end;
    $live_rows = Store::list_live_entries([], 200, 0);
    echo '<hr><h2>Email Tools</h2><p>Choose a test copy or a live send. Live shows use one recipient per email.</p>';
    echo '<div style="display:flex; gap:24px; align-items:flex-start; flex-wrap:wrap;">';

    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="min-width:320px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;">';
    wp_nonce_field('roxy_grosses_send_manual');
    echo '<input type="hidden" name="action" value="roxy_grosses_send_manual">';
    echo '<input type="hidden" name="return_tab" value="settings">';
    echo '<input type="hidden" name="send_request_id" value="'.esc_attr(wp_generate_uuid4()).'">';
    echo '<h3 style="margin-top:0;">Send Daily Grosses Email</h3>';
    echo '<p>Select a report date, then send either an admin-only test email or the full daily grosses email to the saved daily recipient list.</p>';
    echo '<p><label for="roxy-grosses-test-date"><strong>Report date</strong></label><br><input id="roxy-grosses-test-date" type="date" name="report_date" value="'.esc_attr($default_date).'"></p>';
    echo '<div style="display:flex; gap:8px; flex-wrap:wrap;">';
    submit_button('Send Test Email','secondary','test_send',false,['value'=>'1']);
    submit_button('Send Daily Grosses Email','primary','submit',false);
    echo '</div>';
    echo '</form>';

    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="min-width:360px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;">';
    wp_nonce_field('roxy_grosses_send_advertiser_summary');
    echo '<input type="hidden" name="action" value="roxy_grosses_send_advertiser_summary">';
    echo '<input type="hidden" name="return_tab" value="settings">';
    echo '<input type="hidden" name="send_request_id" value="'.esc_attr(wp_generate_uuid4()).'">';
    echo '<h3 style="margin-top:0;">Send Advertiser Email</h3>';
    echo '<p>Select a month range to send. For a single month, choose the same start and end month. For the last 12 months, choose the first and last months in that span.</p>';
    echo '<p><label for="roxy-grosses-advertiser-start-month"><strong>Start month</strong></label><br><input id="roxy-grosses-advertiser-start-month" type="month" name="advertiser_start_month" value="'.esc_attr($default_advertiser_start).'"></p>';
    echo '<p><label for="roxy-grosses-advertiser-end-month"><strong>End month</strong></label><br><input id="roxy-grosses-advertiser-end-month" type="month" name="advertiser_end_month" value="'.esc_attr($default_advertiser_end).'"></p>';
    echo '<p><label><input type="checkbox" name="intentional_resend" value="1"> This is a deliberate resubmission after reviewing the Email Send Guard.</label></p>';
    echo '<div style="display:flex; gap:8px; flex-wrap:wrap;">';
    submit_button('Send Test Email','secondary','test_send',false,['value'=>'1']);
    submit_button('Send Advertiser Email','primary','submit',false);
    echo '</div>';
    echo '</form>';

    self::render_live_email_form($live_rows);
    echo '</div>';
  }

  private static function render_live_email_form(array $live_rows): void {
    $saved = self::live_email_list();
    $owner = Reporter::live_test_recipients()[0] ?? '';
    $available = class_exists('ZipArchive');
    ?>
    <form id="roxy-live-mail" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="flex:1 1 380px;max-width:620px;padding:16px;background:#fff;border:1px solid #dcdcde">
      <?php wp_nonce_field('roxy_grosses_send_live_email'); ?>
      <input type="hidden" name="action" value="roxy_grosses_send_live_email">
      <input type="hidden" name="send_request_id" value="<?php echo esc_attr(wp_generate_uuid4()); ?>">
      <h3 style="margin-top:0">Send Live Grosses Email</h3>
      <fieldset>
        <legend><strong>Saved shows (Pacific time)</strong></legend>
        <div style="max-height:210px;overflow:auto;border:1px solid #ddd;padding:8px">
          <?php foreach ($live_rows as $row) :
            $start = Reporter::live_pacific_time($row);
            $label = ($start ? $start->format('M j, Y g:i A') : 'Check saved time') . ' — ' . $row['show_title'] . ' · $' . number_format((float) $row['gross_total'], 2);
            ?>
            <label style="display:block;padding:5px">
              <input type="checkbox" name="live_entry_ids[]" value="<?php echo (int) $row['id']; ?>" data-time="<?php echo $start ? $start->getTimestamp() : 0; ?>" <?php disabled(!$start); ?>>
              <?php echo esc_html($label); ?>
            </label>
          <?php endforeach; ?>
          <?php if (!$live_rows) echo 'No saved shows available.'; ?>
        </div>
      </fieldset>
      <p><label><strong>Recipient for this email</strong><br>
        <input style="width:100%" type="email" required name="live_recipient" list="roxy-live-recipients" placeholder="Select or enter one email address" value="<?php echo esc_attr(count($saved) === 1 ? $saved[0] : ''); ?>">
      </label></p>
      <datalist id="roxy-live-recipients">
        <?php foreach ($saved as $email) echo '<option value="' . esc_attr($email) . '"></option>'; ?>
      </datalist>
      <p><label><input type="checkbox" name="include_concessions" value="1"> Include concession sales</label></p>
      <div style="padding:12px;background:#f0f6fc" aria-live="polite">
        <strong>Preview · One Excel attachment (.xlsx)</strong>
        <div id="roxy-live-selection" style="white-space:pre-line"></div>
        <p>Test only to <strong><?php echo esc_html($owner ?: 'unavailable — verify admin alert address'); ?></strong></p>
        <div id="roxy-live-destination"></div>
      </div>
      <?php if (!$available) echo '<p>Cannot send. Enable PHP ZipArchive to generate Excel files.</p>'; ?>
      <noscript>Enable JavaScript to preview and send.</noscript>
      <p>
        <button class="button" type="submit" name="test_send" value="1" formnovalidate disabled>Send Test Email</button>
        <button class="button button-primary" type="submit" name="send_live" value="1" disabled>Send Live Grosses Email</button>
      </p>
    </form>
    <script>
    (() => {
      const form = document.getElementById('roxy-live-mail');
      const fields = form.elements;
      const available = <?php echo $available ? 'true' : 'false'; ?>;
      const verified = <?php echo $owner ? 'true' : 'false'; ?>;
      function preview() {
        const shows = Array.from(form.querySelectorAll('[data-time]:checked')).sort((a,b) => a.dataset.time - b.dataset.time);
        const ready = available && shows.length > 0;
        const valid = fields.live_recipient.validity.valid;
        form.querySelector('#roxy-live-selection').textContent = [
          fields.include_concessions.checked ? 'Includes concessions' : 'Tickets only',
          shows.length ? shows.length + ' selected (Pacific time)' : 'Select one or more shows.',
          ...shows.map(input => input.parentElement.textContent.trim())
        ].join('\n');
        form.querySelector('#roxy-live-destination').textContent = valid
          ? 'Live email to ' + fields.live_recipient.value : 'Choose one recipient for a live email.';
        fields.test_send.disabled = !ready || !verified;
        fields.send_live.disabled = !ready || !valid;
      }
      form.addEventListener('input', preview);
      form.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target === fields.live_recipient) e.preventDefault(); });
      form.addEventListener('submit', e => {
        if (!e.submitter || form.dataset.sending) { e.preventDefault(); return; }
        form.dataset.sending = 'yes';
      });
      window.addEventListener('pageshow', () => { delete form.dataset.sending; preview(); });
      preview();
    })();
    </script>
    <?php
  }

  private static function render_documentation_panel(): void {
    echo '<hr><h2>Grosses Notes</h2>';
    echo '<div style="display:flex; gap:24px; align-items:flex-start; flex-wrap:wrap;">';
    echo '<div style="min-width:360px; flex:1 1 420px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;">';
    echo '<h3 style="margin-top:0;">Operating Rules</h3>';
    echo '<ul style="list-style:disc; padding-left:20px; margin:0;">';
    echo '<li>Movies sync from the Showings plugin plus Square every day at the scheduled run time.</li>';
    echo '<li>Movie gross uses configured ticket prices, not Square dollar amounts.</li>';
    echo '<li>Free tickets are tracked in the database, included in advertiser attendance, and excluded from daily grosses totals.</li>';
    echo '<li>Movie and live-show concessions use Square <code>In Store Purchase</code> values.</li>';
    echo '<li>Live Shows combine online tickets from Show Tickets with door tickets from Square. Square prepaid lines are not counted as door sales.</li>';
    echo '<li>Private Event Booking reservations sync into Rentals nightly and can be backfilled for a selected date range from the Rentals tab; Square concessions are attributed to the reserved time window.</li>';
    echo '</ul>';
    echo '</div>';
    echo '</div>';
  }

  private static function render_workbook_tab(int $workbook_year,string $default_advertiser_month): void {
    $summary=Workbook::dashboard_summary($workbook_year); $monthly_rows=Workbook::monthly_totals($workbook_year); $weekly_rows=Workbook::weekly_rows_for_year($workbook_year); $snapshot=Workbook::get_snapshot_status($workbook_year); $template=Workbook::template_status();
    echo '<h2>Workbook Dashboard</h2><p>Review the yearly workbook data stored by the plugin, download the spreadsheet, and send the monthly advertiser summary.</p>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="margin-bottom:16px;"><input type="hidden" name="page" value="roxy-grosses"><input type="hidden" name="tab" value="workbook"><label for="roxy-grosses-workbook-year" style="margin-right:8px;"><strong>Year</strong></label><input id="roxy-grosses-workbook-year" type="number" min="2000" max="2100" name="workbook_year" value="'.esc_attr((string) $workbook_year).'">';
    submit_button('Load Year','secondary','',false,['style'=>'margin-left:8px;']); echo '</form><div style="display:flex; gap:16px; flex-wrap:wrap; margin:16px 0;">';
    foreach([['Annual Admissions',number_format_i18n((int) ($summary['annual_admissions']??0))],['Annual Gross','$'.number_format((float) ($summary['annual_gross']??0),2)],['Weeks Entered',number_format_i18n((int) ($summary['weeks_entered']??0))],['Average Gross / Entered Week','$'.number_format((float) ($summary['average_gross']??0),2)]] as $card){
      echo '<div style="min-width:220px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:24px; font-weight:600; margin-top:8px;">'.esc_html($card[1]).'</div></div>';
    }
    echo '</div><p><strong>Template:</strong> '.esc_html((string) ($template['name']??'None uploaded')).' | <strong>Status:</strong> '.esc_html(!empty($template['readable'])?'Ready':'Missing').'</p><p><strong>Last workbook refresh:</strong> '.esc_html((string) ($snapshot['refreshed_at']??'Never')).'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" enctype="multipart/form-data" style="margin-bottom:16px;">'; wp_nonce_field('roxy_grosses_upload_template'); echo '<input type="hidden" name="action" value="roxy_grosses_upload_template"><label for="roxy-grosses-template-file" style="margin-right:8px;"><strong>Upload workbook template</strong></label><input id="roxy-grosses-template-file" type="file" name="workbook_template" accept=".xlsx">'; submit_button('Upload Template','secondary','submit',false,['style'=>'margin-left:8px;']); echo '</form><div style="display:flex; gap:12px; flex-wrap:wrap; margin-bottom:24px;">';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('roxy_grosses_refresh_workbook'); echo '<input type="hidden" name="action" value="roxy_grosses_refresh_workbook"><input type="hidden" name="year" value="'.esc_attr((string) $workbook_year).'">'; submit_button('Refresh Workbook Data','secondary','submit',false); echo '</form>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('roxy_grosses_download_workbook'); echo '<input type="hidden" name="action" value="roxy_grosses_download_workbook"><input type="hidden" name="year" value="'.esc_attr((string) $workbook_year).'">'; submit_button('Download Excel Workbook','primary','submit',false); echo '</form>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:8px; align-items:flex-end;">'; wp_nonce_field('roxy_grosses_send_advertiser_summary'); echo '<input type="hidden" name="action" value="roxy_grosses_send_advertiser_summary"><input type="hidden" name="send_request_id" value="'.esc_attr(wp_generate_uuid4()).'"><div><label for="roxy-grosses-advertiser-month"><strong>Advertiser month</strong></label><br><input id="roxy-grosses-advertiser-month" type="month" name="advertiser_month" value="'.esc_attr($default_advertiser_month).'"></div><label><input type="checkbox" name="intentional_resend" value="1"> Deliberate resend after review</label>'; submit_button('Send Advertiser Summary Now','secondary','submit',false); echo '</form></div>';
    echo '<h3>Monthly Totals</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th>Month</th><th>Weeks</th><th>Admissions</th><th>Gross</th><th>Avg Gross / Week</th><th>Open Days</th></tr></thead><tbody>';
    foreach($monthly_rows as $row){ echo '<tr><td>'.esc_html((string) ($row['month_name']??'')).'</td><td>'.esc_html(number_format_i18n((int) ($row['weeks']??0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['admissions']??0))).'</td><td>$'.esc_html(number_format((float) ($row['gross']??0),2)).'</td><td>$'.esc_html(number_format((float) ($row['average_gross']??0),2)).'</td><td>'.esc_html(number_format_i18n((int) ($row['open_days']??0))).'</td></tr>'; }
    echo '</tbody></table><h3 style="margin-top:24px;">Weekly Log Preview</h3><table class="widefat striped"><thead><tr><th>Week</th><th>Week Of</th><th>Film Title</th><th>Studio</th><th>Admissions</th><th>Gross</th><th>Open Days</th></tr></thead><tbody>';
    foreach($weekly_rows as $row){ echo '<tr><td>'.esc_html((string) ($row['week_number']??'')).'</td><td>'.esc_html((string) ($row['week_of']??'')).'</td><td>'.esc_html((string) ($row['film_title']??'')).'</td><td>'.esc_html((string) ($row['studio']??'')).'</td><td>'.esc_html(number_format_i18n((int) ($row['admissions']??0))).'</td><td>$'.esc_html(number_format((float) ($row['gross']??0),2)).'</td><td>'.esc_html(number_format_i18n((int) ($row['open_days']??0))).'</td></tr>'; }
    if(!$weekly_rows) echo '<tr><td colspan="7">No yearly workbook rows have been stored yet.</td></tr>'; echo '</tbody></table>';
  }

  private static function render_reports_tab(string $default_date,?array $selected_report,array $saved_reports): void {
    if ($selected_report && !empty($selected_report['refund_review'])) {
      echo '<div class="notice notice-warning inline"><p><strong>Report changes need review.</strong> A later Square refresh changed the saved figures for ' . esc_html(implode(', ', array_keys($selected_report['refund_review']))) . '. This emailed snapshot has not been changed or automatically resent. Pull a fresh draft for the affected sale day, review it, and deliberately email a correction if needed.</p></div>';
    }
    foreach ($saved_reports as &$review_row) {
      if (($review_row['mode'] ?? '') === 'scheduled-provisional') $review_row['status'] .= ' — Provisional';
      if (!empty($review_row['refund_review'])) $review_row['status'] .= ' — Review required';
    }
    unset($review_row);
    echo '<h2>Pull Report Data</h2><p>Studio reports use only General, Discount and Group tickets. The email format is fixed. Review the paid totals before sending.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    wp_nonce_field('roxy_grosses_pull_report'); echo '<input type="hidden" name="action" value="roxy_grosses_pull_report"><table class="form-table"><tbody><tr><th scope="row"><label for="roxy-grosses-report-date">Report end date</label></th><td><input id="roxy-grosses-report-date" type="date" name="report_date" value="'.esc_attr($default_date).'"></td></tr></tbody></table>'; submit_button('Pull And Save Draft','primary'); echo '</form>';
    if($selected_report){ $summary=is_array($selected_report['summary']??null)?$selected_report['summary']:[]; $status=(string) ($selected_report['status']??''); if(($selected_report['mode']??'')==='scheduled-provisional') $status.=' — Provisional'; echo '<hr><h2>Review Saved Report #'.esc_html((string) $selected_report['id']).'</h2><p>Created: '.esc_html((string) $selected_report['created_at']).' | Status: '.esc_html($status).'</p><table class="widefat striped" style="max-width:980px"><thead><tr><th>Report Date</th><th>Show Time</th><th>Theater</th><th>Film Title</th><th>General</th><th>Discount</th><th>Group</th><th>Total Tickets</th><th>Gross</th></tr></thead><tbody>';
      foreach((array) ($selected_report['rows']??[]) as $row){ echo '<tr><td>'.esc_html((string) ($row['report_date']??'')).'</td><td>'.esc_html((string) ($row['show_time']??'')).'</td><td>'.esc_html((string) ($row['theater_name']??'')).'</td><td>'.esc_html((string) ($row['film_title']??'')).'</td><td>'.esc_html(number_format_i18n((int) ($row['general_qty']??0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['discount_qty']??0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['group_qty']??0))).'</td><td>'.esc_html(number_format_i18n((int) ($row['total_tickets']??0))).'</td><td>$'.esc_html(number_format((float) ($row['gross_total']??0),2)).'</td></tr>'; }
      echo '</tbody></table><p style="margin-top:12px;"><strong>Total Gross:</strong> $'.esc_html(number_format((float) ($summary['gross_total']??0),2)).' | <strong>Total Tickets:</strong> '.esc_html(number_format_i18n((int) ($summary['total_tickets']??0))).'</p>';
      echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:12px;">'; wp_nonce_field('roxy_grosses_send_saved_report'); echo '<input type="hidden" name="action" value="roxy_grosses_send_saved_report"><input type="hidden" name="report_id" value="'.esc_attr((string) $selected_report['id']).'"><input type="hidden" name="send_request_id" value="'.esc_attr(wp_generate_uuid4()).'">';
      if(($selected_report['status']??'')==='emailed'){ echo '<p><label><input type="checkbox" name="intentional_resend" value="1" required> I intentionally want to resend this exact saved report.</label></p>'; submit_button('Deliberately Resend Saved Report','secondary','submit',false); }
      else { echo '<p><label><input type="checkbox" name="intentional_resend" value="1"> This is a reviewed correction or resend after checking the Email Send Guard.</label></p>'; submit_button('Email Saved Report','secondary','submit',false); }
      echo '</form>';
    }
    echo '<hr><h2>Saved Reports</h2><table class="widefat striped" style="max-width:980px"><thead><tr><th>ID</th><th>End Date</th><th>Status</th><th>Rows</th><th>Tickets</th><th>Gross</th><th>Created</th><th>Action</th></tr></thead><tbody>';
    foreach($saved_reports as $report_row){ $view_url=add_query_arg(['page'=>'roxy-grosses','tab'=>'daily','report_id'=>(int) $report_row['id']],admin_url('admin.php')); echo '<tr><td>'.esc_html((string) $report_row['id']).'</td><td>'.esc_html((string) $report_row['report_end_date']).'</td><td>'.esc_html((string) $report_row['status']).'</td><td>'.esc_html(number_format_i18n((int) $report_row['row_count'])).'</td><td>'.esc_html(number_format_i18n((int) $report_row['summary_tickets'])).'</td><td>$'.esc_html(number_format((float) $report_row['summary_gross'],2)).'</td><td>'.esc_html((string) $report_row['created_at']).'</td><td><a class="button button-small" href="'.esc_url($view_url).'">Review</a></td></tr>'; }
    if(!$saved_reports) echo '<tr><td colspan="8">No saved reports yet.</td></tr>'; echo '</tbody></table>';
  }

  private static function saved_reports_for_tab(): array {
    try {
      if (method_exists(Store::class, 'list_saved_reports')) {
        $rows = Store::list_saved_reports(100);
        return is_array($rows) ? $rows : [];
      }
      if (method_exists(Store::class, 'list_reports')) {
        $rows = Store::list_reports(100);
        return is_array($rows) ? $rows : [];
      }
    } catch (\Throwable $e) {
      Store::insert_log('saved_reports_tab', 'daily-tab', null, null, false, $e->getMessage());
    }
    return [];
  }

  private static function selected_report_for_tab(int $report_id): ?array {
    try {
      if (method_exists(Store::class, 'get_saved_report')) {
        $row = Store::get_saved_report($report_id);
        return is_array($row) ? $row : null;
      }
      if (method_exists(Store::class, 'get_report')) {
        $row = Store::get_report($report_id);
        return is_array($row) ? $row : null;
      }
    } catch (\Throwable $e) {
      Store::insert_log('saved_reports_tab', 'daily-tab', $report_id, null, false, $e->getMessage());
    }
    return null;
  }

  public static function render_dashboard_panel(string $page_slug = 'roxy-suite', ?string $page_tab = null): void {
    $timezone = new \DateTimeZone(self::get_report_timezone());
    $default_date = wp_date('Y-m-d', null, $timezone);
    $scope = isset($_GET['grosses_dashboard_scope']) ? sanitize_key((string) wp_unslash($_GET['grosses_dashboard_scope'])) : 'last12';
    if (!in_array($scope, ['all', 'last12', 'year'], true)) {
      $scope = 'last12';
    }
    $dashboard_year = isset($_GET['grosses_dashboard_year']) ? max(0, (int) $_GET['grosses_dashboard_year']) : (int) wp_date('Y');
    try {
      $snapshot = Store::dashboard_snapshot($scope, $dashboard_year);
    } catch (\Throwable $error) {
      echo '<div class="notice notice-error"><p>Grosses dashboard data is unavailable. Please try again. No complete analytics could be calculated.</p></div>';
      return;
    }
    $year_options = Store::distinct_years();
    echo '<div style="margin:16px 0 24px; padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:4px;">';
    echo '<h2 style="margin-top:0;">Grosses Dashboard</h2>';
    echo '<form method="get" action="'.esc_url(admin_url('admin.php')).'" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap; margin-bottom:16px;">';
    echo '<input type="hidden" name="page" value="'.esc_attr($page_slug).'">';
    if ($page_tab !== null && $page_tab !== '') {
      echo '<input type="hidden" name="tab" value="'.esc_attr($page_tab).'">';
    }
    echo '<div><label><strong>Dashboard Window</strong></label><br><select name="grosses_dashboard_scope">';
    foreach (['all' => 'All time', 'last12' => 'Last 12 months', 'year' => 'Specific year'] as $value => $label) {
      echo '<option value="'.esc_attr($value).'" '.selected($scope, $value, false).'>'.esc_html($label).'</option>';
    }
    echo '</select></div>';
    echo '<div><label><strong>Year</strong></label><br><select name="grosses_dashboard_year"><option value="0">Select year</option>';
    foreach ($year_options as $year_option) {
      echo '<option value="'.esc_attr((string) $year_option).'" '.selected($dashboard_year, (int) $year_option, false).'>'.esc_html((string) $year_option).'</option>';
    }
    echo '</select></div>';
    submit_button('Apply Dashboard Range', 'secondary', '', false);
    echo '</form>';
    echo '<div style="display:flex; gap:16px; flex-wrap:wrap; align-items:flex-start; justify-content:space-between;">';
    echo '<div style="display:flex; gap:16px; flex-wrap:wrap;">';
    foreach ([
      ['Movies Ticket Gross', '$' . number_format((float) ($snapshot['movies']['gross'] ?? 0), 2)],
      ['Movies Concessions', '$' . number_format((float) ($snapshot['movies']['concessions'] ?? 0), 2)],
      ['Live Ticket Gross', '$' . number_format((float) ($snapshot['live']['gross'] ?? 0), 2)],
      ['Live Concessions', '$' . number_format((float) ($snapshot['live']['concessions'] ?? 0), 2)],
      ['Rentals Invoice', '$' . number_format((float) ($snapshot['rentals']['invoice_total'] ?? 0), 2)],
      ['Rentals Concessions', '$' . number_format((float) ($snapshot['rentals']['concessions'] ?? 0), 2)],
      ['Legacy Ticket Gross', '$' . number_format((float) ($snapshot['legacy']['gross'] ?? 0), 2)],
      ['Legacy Concessions', '$' . number_format((float) ($snapshot['legacy']['concessions'] ?? 0), 2)],
    ] as $card) {
      echo '<div style="min-width:170px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:22px; font-weight:600; margin-top:6px;">'.esc_html($card[1]).'</div></div>';
    }
    foreach ([
      ['Avg Ticket Gross / Studio', (array) ($snapshot['studio_avg_gross'] ?? [])],
      ['Avg Concessions / Studio', (array) ($snapshot['studio_avg_concessions'] ?? [])],
      ['Avg Ticket Gross / Genre', (array) ($snapshot['genre_avg_gross'] ?? [])],
      ['Avg Concessions / Genre', (array) ($snapshot['genre_avg_concessions'] ?? [])],
    ] as $card) {
      $label = (string) ($card[1]['label'] ?? '');
      $average = '$' . number_format((float) ($card[1]['average_value'] ?? 0), 2);
      $note = $label !== '' ? $label . ' • ' . number_format_i18n((int) ($card[1]['row_count'] ?? 0)) . ' rows' : 'No movie metadata yet';
      echo '<div style="min-width:170px;"><div style="font-size:12px; color:#50575e; text-transform:uppercase;">'.esc_html($card[0]).'</div><div style="font-size:22px; font-weight:600; margin-top:6px;">'.esc_html($average).'</div><div style="margin-top:4px; color:#646970; font-size:12px;">'.esc_html($note).'</div></div>';
    }
    echo '</div><div style="min-width:260px;">';
    echo '<p style="margin-top:0;"><strong>Last Sync:</strong> '.esc_html((string) ($snapshot['last_sync']['created_at'] ?? 'Never')).'</p>';
    echo '<p><strong>Last Grosses Email:</strong> '.esc_html((string) ($snapshot['last_grosses_email']['created_at'] ?? 'Never')).'</p>';
    echo '<p><strong>Last Advertiser Email:</strong> '.esc_html((string) ($snapshot['last_advertiser_email']['created_at'] ?? 'Never')).'</p>';
    echo '<p><strong>Recent Anomalies (30 days):</strong> '.esc_html(number_format_i18n((int) ($snapshot['recent_anomalies'] ?? 0))).'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin-top:12px;">';
    wp_nonce_field('roxy_grosses_run_now');
    echo '<input type="hidden" name="action" value="roxy_grosses_run_now">';
    echo '<label for="roxy-grosses-run-now-date"><strong>Run automation now</strong></label><br><input id="roxy-grosses-run-now-date" type="date" name="report_date" value="'.esc_attr($default_date).'"> ';
    submit_button('Run Now','secondary','submit',false);
    echo '</form></div></div>';
    echo '<div style="margin-top:20px;"><h2 style="margin:0 0 12px;">Top Performers</h2><p style="margin-top:0;">Based on: '.esc_html((string) ($snapshot['top_window_label'] ?? '')).'.</p><div style="display:flex; gap:16px; flex-wrap:wrap;">';
    self::render_top_performer_list('Movies By Ticket Gross', (array) ($snapshot['top_movies_by_gross'] ?? []), 'movie_title', 'Ticket Gross', 'gross', 'Concessions', 'concessions');
    self::render_top_performer_list('Movies By Concessions', (array) ($snapshot['top_movies_by_concessions'] ?? []), 'movie_title', 'Concessions', 'concessions', 'Ticket Gross', 'gross');
    self::render_top_performer_list('Studios By Ticket Gross', (array) ($snapshot['top_studios_by_gross'] ?? []), 'label', 'Ticket Gross', 'primary_total', 'Concessions', 'secondary_total');
    self::render_top_performer_list('Studios By Concessions', (array) ($snapshot['top_studios_by_concessions'] ?? []), 'label', 'Concessions', 'primary_total', 'Ticket Gross', 'secondary_total');
    self::render_top_performer_list('Genres By Ticket Gross', (array) ($snapshot['top_genres_by_gross'] ?? []), 'label', 'Ticket Gross', 'primary_total', 'Concessions', 'secondary_total');
    self::render_top_performer_list('Genres By Concessions', (array) ($snapshot['top_genres_by_concessions'] ?? []), 'label', 'Concessions', 'primary_total', 'Ticket Gross', 'secondary_total');
    self::render_top_performer_list('Live Shows By Ticket Gross', (array) ($snapshot['top_live_by_gross'] ?? []), 'show_title', 'Ticket Gross', 'gross', 'Concessions', 'concessions');
    self::render_top_performer_list('Rentals By Concessions', (array) ($snapshot['top_rentals_by_concessions'] ?? []), 'rental_title', 'Concessions', 'concessions', 'Invoice', 'invoice_total');
    echo '</div></div></div>';
  }

  private static function render_top_performer_list(string $title, array $rows, string $label_key, string $primary_label, string $primary_key, string $secondary_label, string $secondary_key): void {
    echo '<div style="min-width:260px; flex:1; padding:14px; background:#fff; border:1px solid #dcdcde; border-radius:4px;"><h3 style="margin-top:0;">'.esc_html($title).'</h3><ol style="margin:0; padding-left:20px;">';
    foreach ($rows as $row) {
      $label = (string) ($row[$label_key] ?? '');
      $primary = '$' . number_format((float) ($row[$primary_key] ?? 0), 2);
      $secondary = '$' . number_format((float) ($row[$secondary_key] ?? 0), 2);
      echo '<li style="margin-bottom:8px;"><strong>'.esc_html($label !== '' ? $label : 'Untitled').'</strong><br><span style="color:#50575e;">'.esc_html($primary_label).' '.esc_html($primary).' | '.esc_html($secondary_label).' '.esc_html($secondary).'</span></li>';
    }
    if (!$rows) {
      echo '<li>No rows yet.</li>';
    }
    echo '</ol></div>';
  }

  private static function render_filter_presets(string $dataset, array $base_query): void {
    $timezone = new \DateTimeZone(self::get_report_timezone());
    $today = new \DateTimeImmutable('now', $timezone);
    $presets = [
      'This Month' => [$today->format('Y-m-01'), $today->format('Y-m-d')],
      'Last Month' => [$today->modify('first day of last month')->format('Y-m-d'), $today->modify('last day of last month')->format('Y-m-d')],
      'Current Year' => [$today->format('Y-01-01'), $today->format('Y-m-d')],
      'Last 12 Months' => [$today->modify('first day of -11 months')->format('Y-m-d'), $today->format('Y-m-d')],
    ];
    echo '<div style="display:flex; gap:8px; flex-wrap:wrap; margin:-4px 0 16px;">';
    foreach ($presets as $label => [$from, $to]) {
      $query = $base_query;
      switch ($dataset) {
        case 'live':
          $query['live_from'] = $from;
          $query['live_to'] = $to;
          $query['live_year'] = null;
          $query['live_month'] = '';
          $query['live_day'] = '';
          break;
        case 'rentals':
          $query['rental_from'] = $from;
          $query['rental_to'] = $to;
          $query['rental_year'] = null;
          $query['rental_month'] = '';
          $query['rental_day'] = '';
          break;
        case 'legacy':
          $query['legacy_from'] = $from;
          $query['legacy_to'] = $to;
          $query['legacy_year'] = null;
          $query['legacy_month'] = '';
          $query['legacy_day'] = '';
          break;
        default:
          $query['history_from'] = $from;
          $query['history_to'] = $to;
          $query['history_year'] = null;
          $query['history_month'] = '';
          $query['history_day'] = '';
          break;
      }
      $query = array_filter(array_merge(['page' => 'roxy-grosses'], $query), static fn($value) => $value !== null && $value !== '');
      echo '<a class="button button-secondary" href="'.esc_url(add_query_arg($query, admin_url('admin.php'))).'">'.esc_html($label).'</a>';
    }
    echo '</div>';
  }

  private static function render_export_form(string $dataset, array $hidden_fields): void {
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="margin:-4px 0 16px;">';
    wp_nonce_field('roxy_grosses_export_csv');
    echo '<input type="hidden" name="action" value="roxy_grosses_export_csv"><input type="hidden" name="dataset" value="'.esc_attr($dataset).'">';
    foreach ($hidden_fields as $key => $value) {
      if ($value === null || $value === '' || $value === 0) {
        continue;
      }
      echo '<input type="hidden" name="'.esc_attr((string) $key).'" value="'.esc_attr((string) $value).'">';
    }
    submit_button('Export CSV', 'secondary', 'submit', false);
    echo '</form>';
  }

  private static function editing_row_id(string $dataset): int {
    $requested_dataset = isset($_GET['edit_dataset']) ? sanitize_key((string) wp_unslash($_GET['edit_dataset'])) : '';
    if ($requested_dataset !== $dataset) {
      return 0;
    }
    return isset($_GET['edit_id']) ? max(0, (int) $_GET['edit_id']) : 0;
  }

  private static function edit_url(string $dataset, int $row_id, array $query): string {
    $args = array_filter(array_merge([
      'page' => 'roxy-grosses',
      'edit_dataset' => $dataset,
      'edit_id' => $row_id,
    ], $query), static fn($value) => $value !== null && $value !== '');
    return add_query_arg($args, admin_url('admin.php'));
  }

  private static function render_movie_edit_row(array $row, string $search, int $year, string $month, string $day, string $date_from = '', string $date_to = ''): void {
    echo '<tr><td colspan="16"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:8px; flex-wrap:wrap; align-items:end;">';
    wp_nonce_field('roxy_grosses_update_row');
    echo '<input type="hidden" name="action" value="roxy_grosses_update_row"><input type="hidden" name="dataset" value="movies"><input type="hidden" name="entry_id" value="'.esc_attr((string) ($row['id'] ?? 0)).'">';
    echo '<input type="hidden" name="search" value="'.esc_attr($search).'"><input type="hidden" name="history_from" value="'.esc_attr($date_from).'"><input type="hidden" name="history_to" value="'.esc_attr($date_to).'"><input type="hidden" name="history_year" value="'.esc_attr((string) $year).'"><input type="hidden" name="history_month" value="'.esc_attr($month).'"><input type="hidden" name="history_day" value="'.esc_attr($day).'">';
    self::text_input('report_date', 'Date', (string) ($row['report_date'] ?? ''), 'date');
    self::text_input('movie_title', 'Movie', (string) ($row['movie_title'] ?? ''));
    self::text_input('studio', 'Studio', (string) ($row['studio'] ?? ''));
    self::text_input('genre', 'Genre', (string) ($row['genre'] ?? ''));
    self::text_input('show_time', 'Show Time', (string) ($row['show_time'] ?? ''));
    self::number_input('general_qty', 'General', (int) ($row['general_qty'] ?? 0));
    self::number_input('discount_qty', 'Discount', (int) ($row['discount_qty'] ?? 0));
    self::number_input('group_qty', 'Group', (int) ($row['group_qty'] ?? 0));
    self::number_input('live_qty', 'Free', (int) ($row['live_qty'] ?? 0));
    self::number_input('total_tickets', 'Total', (int) ($row['total_tickets'] ?? 0));
    self::text_input('gross_total', 'Ticket Gross', (string) ($row['gross_total'] ?? '0.00'), 'number', '0.01');
    self::text_input('concessions_total', 'Concessions', (string) ($row['concessions_total'] ?? '0.00'), 'number', '0.01');
    self::row_protection_input($row);
    submit_button('Save Row', 'primary', 'submit', false);
    echo '</form></td></tr>';
  }

  private static function render_live_edit_row(array $row, string $search, int $year, string $month, string $day, string $date_from = '', string $date_to = ''): void {
    echo '<tr><td colspan="13"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:8px; flex-wrap:wrap; align-items:end;">';
    wp_nonce_field('roxy_grosses_update_row');
    echo '<input type="hidden" name="action" value="roxy_grosses_update_row"><input type="hidden" name="dataset" value="live"><input type="hidden" name="entry_id" value="'.esc_attr((string) ($row['id'] ?? 0)).'">';
    echo '<input type="hidden" name="live_search" value="'.esc_attr($search).'"><input type="hidden" name="live_from" value="'.esc_attr($date_from).'"><input type="hidden" name="live_to" value="'.esc_attr($date_to).'"><input type="hidden" name="live_year" value="'.esc_attr((string) $year).'"><input type="hidden" name="live_month" value="'.esc_attr($month).'"><input type="hidden" name="live_day" value="'.esc_attr($day).'">';
    self::text_input('report_date', 'Date', (string) ($row['report_date'] ?? ''), 'date');
    self::text_input('show_title', 'Show', (string) ($row['show_title'] ?? ''));
    self::text_input('show_time', 'Show Time', (string) ($row['show_time'] ?? ''));
    self::number_input('presale_qty', 'Presale', (int) ($row['presale_qty'] ?? 0));
    self::number_input('online_qty', 'Online', (int) ($row['online_qty'] ?? 0));
    self::number_input('door_qty', 'Door', (int) ($row['door_qty'] ?? 0));
    self::number_input('group_sub_qty', 'Group/Sub', (int) ($row['group_sub_qty'] ?? 0));
    self::number_input('total_tickets', 'Total', (int) ($row['total_tickets'] ?? 0));
    self::text_input('gross_total', 'Ticket Gross', (string) ($row['gross_total'] ?? '0.00'), 'number', '0.01');
    self::text_input('concessions_total', 'Concessions', (string) ($row['concessions_total'] ?? '0.00'), 'number', '0.01');
    self::text_input('roxy_ticket_share_percent', 'Roxy ticket share (%)', (string) ($row['roxy_ticket_share_percent'] ?? (((string) ($row['settlement_type'] ?? 'none') === 'percent') ? max(0, min(100, ((float) ($row['settlement_value'] ?? 0) > 0 ? (float) ($row['settlement_value'] ?? 0) : 100 + (float) ($row['settlement_value'] ?? 0)))) : 100)), 'number', '0.01');
    self::text_input('settlement_value', 'Signed flat transfer ($)', (string) (((string) ($row['settlement_type'] ?? 'none') === 'flat') ? ($row['settlement_value'] ?? '0') : '0'), 'number', '0.01');
    echo '<p style="flex-basis:100%;margin:0"><small>Roxy keeps the selected percentage of ticket gross; the performer receives the rest. Flat transfer: +$300 means the performer owes Roxy $300; -$300 means Roxy owes the performer $300. Roxy Net adds concessions gross. Performer Net is their ticket share plus/minus the flat transfer.</small></p>';
    self::row_protection_input($row);
    submit_button('Save Row', 'primary', 'submit', false);
    echo '</form></td></tr>';
  }

  private static function render_rental_edit_row(array $row, string $search, int $year, string $month, string $day, string $date_from = '', string $date_to = ''): void {
    echo '<tr><td colspan="9"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:8px; flex-wrap:wrap; align-items:end;">';
    wp_nonce_field('roxy_grosses_update_row');
    echo '<input type="hidden" name="action" value="roxy_grosses_update_row"><input type="hidden" name="dataset" value="rentals"><input type="hidden" name="entry_id" value="'.esc_attr((string) ($row['id'] ?? 0)).'">';
    echo '<input type="hidden" name="rental_search" value="'.esc_attr($search).'"><input type="hidden" name="rental_from" value="'.esc_attr($date_from).'"><input type="hidden" name="rental_to" value="'.esc_attr($date_to).'"><input type="hidden" name="rental_year" value="'.esc_attr((string) $year).'"><input type="hidden" name="rental_month" value="'.esc_attr($month).'"><input type="hidden" name="rental_day" value="'.esc_attr($day).'">';
    self::text_input('report_date', 'Date', (string) ($row['report_date'] ?? ''), 'date');
    self::text_input('rental_title', 'Rental', (string) ($row['rental_title'] ?? ''));
    self::text_input('rental_type', 'Type', (string) ($row['rental_type'] ?? ''));
    self::text_input('customer_name', 'Customer', (string) ($row['customer_name'] ?? ''));
    self::text_input('status', 'Status', (string) ($row['status'] ?? ''));
    self::text_input('show_time', 'Show Time', (string) ($row['show_time'] ?? ''));
    self::text_input('invoice_amount', 'Invoice', (string) ($row['invoice_amount'] ?? '0.00'), 'number', '0.01');
    self::text_input('concessions_total', 'Concessions', (string) ($row['concessions_total'] ?? '0.00'), 'number', '0.01');
    self::text_input('notes', 'Notes', (string) ($row['notes'] ?? ''));
    self::row_protection_input($row);
    submit_button('Save Row', 'primary', 'submit', false);
    echo '</form></td></tr>';
  }

  private static function render_legacy_edit_row(array $row, string $search, int $year, string $month, string $day, string $date_from = '', string $date_to = ''): void {
    echo '<tr><td colspan="12"><form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="display:flex; gap:8px; flex-wrap:wrap; align-items:end;">';
    wp_nonce_field('roxy_grosses_update_row');
    echo '<input type="hidden" name="action" value="roxy_grosses_update_row"><input type="hidden" name="dataset" value="legacy"><input type="hidden" name="entry_id" value="'.esc_attr((string) ($row['id'] ?? 0)).'">';
    echo '<input type="hidden" name="legacy_search" value="'.esc_attr($search).'"><input type="hidden" name="legacy_from" value="'.esc_attr($date_from).'"><input type="hidden" name="legacy_to" value="'.esc_attr($date_to).'"><input type="hidden" name="legacy_year" value="'.esc_attr((string) $year).'"><input type="hidden" name="legacy_month" value="'.esc_attr($month).'"><input type="hidden" name="legacy_day" value="'.esc_attr($day).'">';
    self::text_input('week_start_date', 'Week Of', (string) ($row['week_start_date'] ?? ''), 'date');
    self::text_input('week_end_date', 'Week End', (string) ($row['week_end_date'] ?? ''), 'date');
    self::text_input('movie_title', 'Movie', (string) ($row['movie_title'] ?? ''));
    self::text_input('rating', 'Rating', (string) ($row['rating'] ?? ''));
    self::text_input('weeks_run', 'Weeks', (string) ($row['weeks_run'] ?? ''));
    self::number_input('general_qty', 'General', (int) ($row['general_qty'] ?? 0));
    self::number_input('discount_qty', 'Discount', (int) ($row['discount_qty'] ?? 0));
    self::number_input('free_qty', 'Free', (int) ($row['free_qty'] ?? 0));
    self::number_input('total_attendance', 'Total', (int) ($row['total_attendance'] ?? 0));
    self::text_input('gross_total', 'Ticket Gross', (string) ($row['gross_total'] ?? '0.00'), 'number', '0.01');
    self::text_input('concessions_total', 'Concessions', (string) ($row['concessions_total'] ?? '0.00'), 'number', '0.01');
    self::row_protection_input($row);
    submit_button('Save Row', 'primary', 'submit', false);
    echo '</form></td></tr>';
  }

  private static function row_protection_input(array $row): void {
    echo '<div><input type="hidden" name="is_locked" value="0"><label><input type="checkbox" name="is_locked" value="1" checked> Protect my changes from automatic pulls</label><br><small>';
    echo !empty($row['is_locked']) ? 'This row is currently protected. Uncheck and save to allow automatic updates.' : 'This row is not currently protected. Saving with this checked protects your corrections.';
    echo '</small></div>';
  }

  private static function text_input(string $name, string $label, string $value, string $type = 'text', string $step = ''): void {
    echo '<div><label><strong>'.esc_html($label).'</strong></label><br><input type="'.esc_attr($type).'" name="'.esc_attr($name).'" value="'.esc_attr($value).'"'.($step !== '' ? ' step="'.esc_attr($step).'"' : '').'></div>';
  }

  private static function number_input(string $name, string $label, int $value): void {
    echo '<div><label><strong>'.esc_html($label).'</strong></label><br><input type="number" min="0" step="1" name="'.esc_attr($name).'" value="'.esc_attr((string) $value).'"></div>';
  }

  public static function sanitize_line_list(string $value): string {
    $lines=preg_split('/[\r\n,]+/',$value); $lines=array_filter(array_map(static fn($line): string=>sanitize_text_field(trim((string) $line)),(array) $lines));
    return implode("\n",array_values(array_unique($lines)));
  }
  public static function line_list(string $value): array {
    $lines=preg_split('/[\r\n,]+/',$value);
    return array_values(array_filter(array_map(static fn($line): string=>trim((string) $line),(array) $lines)));
  }
  public static function sanitize_email_list(string $value): string {
    $emails=preg_split('/[\r\n,;]+/',$value); $emails=array_filter(array_map(static fn($email): string=>sanitize_email(trim((string) $email)),(array) $emails));
    return implode(',',array_values(array_unique($emails)));
  }
  public static function email_list(): array { return array_values(array_filter(array_map('sanitize_email',array_map('trim',explode(',',(string) self::get('recipient_emails','')))))); }
  public static function advertiser_email_list(): array { return array_values(array_filter(array_map('sanitize_email',array_map('trim',explode(',',(string) self::get('advertiser_emails','')))))); }
  public static function live_email_list(): array { return array_values(array_filter(array_map('sanitize_email',array_map('trim',explode(',',(string) self::get('live_email_recipients','')))))); }
  public static function admin_email(): string { return sanitize_email((string) self::get('admin_email',get_option('admin_email'))); }
  public static function square_access_token(): string { return trim((string) self::get('square_access_token','')); }
  public static function has_square_access_token(): bool { return self::square_access_token() !== ''; }
  public static function sanitize_mappings(string $value): string {
    $clean=[]; foreach((array) preg_split('/\r\n|\r|\n/',$value) as $line){ $parts=array_map('trim',explode('|',(string) $line)); if(count($parts)<2||$parts[0]===''||$parts[1]==='') continue; $clean[]=sanitize_text_field($parts[0]).'|'.sanitize_text_field($parts[1]).'|'.sanitize_text_field($parts[2]??''); }
    return implode("\n",$clean);
  }
  public static function mappings(): array {
    $mappings=[]; foreach((array) preg_split('/\r\n|\r|\n/',(string) self::get('film_mappings','')) as $line){ $parts=array_map('trim',explode('|',(string) $line)); if(count($parts)<2||$parts[0]===''||$parts[1]==='') continue; $mappings[]=['match'=>mb_strtolower($parts[0]),'title'=>$parts[1],'code'=>$parts[2]??'']; }
    return $mappings;
  }
  public static function sanitize_studio_mappings(string $value): string {
    $clean=[]; foreach((array) preg_split('/\r\n|\r|\n/',$value) as $line){ $parts=array_map('trim',explode('|',(string) $line)); if(count($parts)<2||$parts[0]===''||$parts[1]==='') continue; $clean[]=sanitize_text_field($parts[0]).'|'.sanitize_text_field($parts[1]); }
    return implode("\n",$clean);
  }
  public static function studio_mappings(): array {
    $mappings=[]; foreach((array) preg_split('/\r\n|\r|\n/',(string) self::get('studio_mappings','')) as $line){ $parts=array_map('trim',explode('|',(string) $line)); if(count($parts)<2||$parts[0]===''||$parts[1]==='') continue; $mappings[]=['match'=>mb_strtolower($parts[0]),'studio'=>$parts[1]]; }
    return $mappings;
  }
  public static function sanitize_time(string $time): string { return preg_match('/^\d{2}:\d{2}$/',$time)?$time:'20:00'; }
  public static function sanitize_timezone(string $timezone): string {
    $timezone=sanitize_text_field($timezone); try { new \DateTimeZone($timezone); return $timezone; } catch (\Exception $e) { return wp_timezone_string()?:'America/Los_Angeles'; }
  }
  private static function encryption_key(): string {
    return hash('sha256', (defined('AUTH_SALT') ? AUTH_SALT : 'roxy-grosses') . '|' . (defined('SECURE_AUTH_SALT') ? SECURE_AUTH_SALT : 'roxy-grosses'), true);
  }

  private static function encrypt_secret(string $plain): string {
    $plain = trim($plain);
    if ($plain === '') {
      return '';
    }
    if (!function_exists('openssl_encrypt')) throw new \RuntimeException('Secure token encryption is unavailable.');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256',wp_salt('auth').'|roxy-grosses:v2',true), OPENSSL_RAW_DATA, $iv, $tag, 'roxy-grosses:v2',16);
    if (!is_string($cipher) || strlen($tag)!==16) {
      throw new \RuntimeException('Secure token encryption failed.');
    }
    return self::ENCRYPTION_PREFIX_V2 . base64_encode($iv . $tag . $cipher);
  }

  private static function decrypt_secret(string $value): string {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    if (!str_starts_with($value, self::ENCRYPTION_PREFIX)) {
      if (str_contains($value,':')) return '';
      return $value;
    }
    if (!function_exists('openssl_decrypt')) return '';
    $v2=str_starts_with($value,self::ENCRYPTION_PREFIX_V2);
    $raw = base64_decode(substr($value, strlen($v2?self::ENCRYPTION_PREFIX_V2:self::ENCRYPTION_PREFIX)), true);
    if ($raw === false || strlen($raw) < 29) {
      return '';
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $v2?hash('sha256',wp_salt('auth').'|roxy-grosses:v2',true):self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag, $v2?'roxy-grosses:v2':'');
    return $plain === false ? '' : $plain;
  }
}



