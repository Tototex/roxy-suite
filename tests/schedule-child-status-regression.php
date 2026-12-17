<?php
/** Standalone schedule-child status tests. Run with: php tests/schedule-child-status-regression.php */
namespace RoxyST {
  final class Reservations {
    public static function quantity_for_showing(int $showing_id, int $exclude_order_id = 0, int $subscriber_user_id = 0): int { return 0; }
  }
  final class Issuance {
    public function __construct($order_ids, $scope = '') {}
    public function run(callable $operation) { return $operation($this); }
    public function member_walkup_quantity(int $showing_id, int $subscription_id = 0): int { return 0; }
    public function post_meta(int $id, string $key, $value, bool $remove = false): void { \update_post_meta($id, $key, $value); }
    public function post_meta_value(int $id, string $key) { return \get_post_meta($id, $key, true); }
  }
}
namespace {
  define('ABSPATH', __DIR__ . '/');
  define('MINUTE_IN_SECONDS', 60);
  $GLOBALS['schedule_meta'] = [];
  $GLOBALS['schedule_posts'] = [];
  $GLOBALS['schedule_insert_args'] = [];
  $GLOBALS['schedule_fail_at'] = 0;
  $GLOBALS['schedule_fail_false'] = false;
  $GLOBALS['schedule_publish_allowed'] = false;
  $GLOBALS['schedule_deleted'] = [];
  $GLOBALS['schedule_fail_meta_id'] = 0;
  $GLOBALS['schedule_fail_meta_key'] = '';
  $GLOBALS['schedule_fail_terms'] = false;
  $GLOBALS['schedule_fail_thumbnail'] = false;
  $GLOBALS['schedule_taxonomy_terms'] = [];
  $GLOBALS['schedule_thumbnail_id'] = 0;
  $GLOBALS['schedule_nested_save_calls'] = 0;
  $GLOBALS['schedule_next_id'] = 8000;
  $GLOBALS['schedule_transients'] = [];

  class WP_Error {
    private $code; private $message;
    public function __construct($code, $message = '') { $this->code=$code; $this->message=$message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
  }
  function is_wp_error($value) { return $value instanceof WP_Error; }
  function check_schedule($condition, $message) { if (!$condition) throw new \RuntimeException($message); }
  function schedule_test($name, $callback) { $callback(); echo "ok - $name\n"; }
  function wp_get_object_terms($post_id, $taxonomy, $args = []) {
    if ($taxonomy === 'roxy_show_type' && !empty($GLOBALS['schedule_taxonomy_terms'])) return $GLOBALS['schedule_taxonomy_terms'];
    return $GLOBALS['schedule_meta'][$post_id]['_fixture_terms']??[];
  }
  function get_post_thumbnail_id($post_id) {
    if ((int)$post_id===7001) return (int)$GLOBALS['schedule_thumbnail_id'];
    return (int)($GLOBALS['schedule_meta'][$post_id]['_thumbnail_id']??0);
  }
  function get_post_type_object($post_type) { return (object)['cap'=>(object)['publish_posts'=>'publish_roxy_showings']]; }
  function current_user_can($capability, ...$args) {
    if ($capability === 'edit_post') return true;
    return $capability === 'publish_roxy_showings' && $GLOBALS['schedule_publish_allowed'];
  }
  function wp_verify_nonce($nonce, $action) { return $nonce === 'valid'; }
  function sanitize_text_field($value) { return trim((string)$value); }
  function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value)); }
  function wp_unslash($value) { return $value; }
  function wp_timezone() { return new DateTimeZone('America/Los_Angeles'); }
  function get_current_user_id() { return 42; }
  function set_transient($key, $value, $expiration) { $GLOBALS['schedule_transients'][$key] = $value; return true; }
  function esc_url_raw($value) { return (string)$value; }
  function esc_html($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
  function date_i18n($format, $timestamp) {
    // WordPress's legacy date_i18n() can use a stale GMT offset that disagrees
    // with the site timezone; zero reproduces the admin's observed UTC display.
    return gmdate($format, $timestamp);
  }
  function wp_date($format, $timestamp = null, $timezone = null) {
    return (new DateTimeImmutable('@'.$timestamp))->setTimezone($timezone ?: wp_timezone())->format($format);
  }
  function get_post_meta($post_id, $key = null, $single = true) {
    if ($key === null) {
      $all=[];
      foreach ($GLOBALS['schedule_meta'][$post_id] ?? [] as $meta_key=>$value) $all[$meta_key]=is_array($value)?$value:[$value];
      return $all;
    }
    $value=$GLOBALS['schedule_meta'][$post_id][$key] ?? ($single?'':[]);
    if ($single && is_array($value)) return $value[0] ?? '';
    return $single?$value:(is_array($value)?$value:[$value]);
  }
  function update_post_meta($post_id, $key, $value) {
    if ((int)$post_id === (int)$GLOBALS['schedule_fail_meta_id'] && (string)$key === (string)$GLOBALS['schedule_fail_meta_key']) return false;
    $GLOBALS['schedule_meta'][$post_id][$key]=$value;
    return true;
  }
  function delete_post_meta($post_id, $key) { unset($GLOBALS['schedule_meta'][$post_id][$key]); return true; }
  function add_post_meta($post_id,$key,$value) { $GLOBALS['schedule_meta'][$post_id][$key]=$value; return true; }
  function maybe_unserialize($value) { return $value; }
  function get_post($post_id) { return $GLOBALS['schedule_posts'][$post_id] ?? null; }
  function get_post_type($post_id) { return $GLOBALS['schedule_posts'][$post_id]->post_type ?? ''; }
  function get_post_status($post_id) { return $GLOBALS['schedule_posts'][$post_id]->post_status ?? ''; }
  function wp_set_object_terms($post_id, $terms, $taxonomy, $append = false) {
    if ($GLOBALS['schedule_fail_terms']) return new WP_Error('terms_failed','simulated term assignment failure');
    $GLOBALS['schedule_meta'][$post_id]['_fixture_terms']=array_map('intval',$terms);
    return $terms;
  }
  function set_post_thumbnail($post_id, $thumbnail_id) {
    if ($GLOBALS['schedule_fail_thumbnail']) return false;
    return update_post_meta($post_id,'_thumbnail_id',(int)$thumbnail_id);
  }
  function wp_delete_post($post_id, $force = false) { $GLOBALS['schedule_deleted'][]=(int)$post_id; unset($GLOBALS['schedule_meta'][$post_id]); return (object)['ID'=>(int)$post_id]; }
  function wp_insert_post($postarr, $wp_error = false) {
    $GLOBALS['schedule_insert_args'][]=$postarr;
    $call=count($GLOBALS['schedule_insert_args']);
    if ($GLOBALS['schedule_fail_at']===$call) return $GLOBALS['schedule_fail_false'] ? 0 : new WP_Error('insert_failed','simulated insert failure');
    $id=++$GLOBALS['schedule_next_id'];
    $GLOBALS['schedule_posts'][$id]=(object)array_merge($postarr,['ID'=>$id]);
    $GLOBALS['schedule_nested_save_calls']++;
    \RoxyST\CPT::save($id,(object)$postarr); // Mirrors save_post firing synchronously during wp_insert_post.
    return $id;
  }

  $GLOBALS['schedule_cpt_source']=$argv[1] ?? dirname(__DIR__) . '/includes/modules/show-tickets/includes/class-roxy-st-cpt.php';
  require_once $GLOBALS['schedule_cpt_source'];

  function reset_schedule_fixture($status, $can_publish, $fail_at = 0, $return_false = false) {
    $GLOBALS['schedule_meta']=[]; $GLOBALS['schedule_posts']=[]; $GLOBALS['schedule_insert_args']=[]; $GLOBALS['schedule_fail_at']=$fail_at;
    $GLOBALS['schedule_fail_false']=$return_false; $GLOBALS['schedule_publish_allowed']=$can_publish;
    $GLOBALS['schedule_fail_meta_id']=0; $GLOBALS['schedule_fail_meta_key']=''; $GLOBALS['schedule_fail_terms']=false; $GLOBALS['schedule_fail_thumbnail']=false;
    $GLOBALS['schedule_taxonomy_terms']=[]; $GLOBALS['schedule_thumbnail_id']=0;
    $GLOBALS['schedule_deleted']=[]; $GLOBALS['schedule_nested_save_calls']=0; $GLOBALS['schedule_transients']=[]; $_POST=[
      'roxy_showing_nonce'=>'valid', 'roxy_use_schedule_builder'=>'1',
      'roxy_capacity'=>'100', 'roxy_pricing_profile'=>'movie_evening',
      'roxy_schedule_date'=>['2031-06-01','2031-06-02','2031-06-03'],
      'roxy_schedule_time'=>['18:00','18:00','14:00'],
      'roxy_schedule_profile'=>['movie_evening','movie_evening','movie_matinee'],
    ];
    $post=(object)['ID'=>7001,'post_type'=>'roxy_showing','post_status'=>$status,'post_title'=>'Test show','post_content'=>'','post_excerpt'=>'','post_author'=>9];
    $GLOBALS['schedule_posts'][7001]=$post;
    return $post;
  }

  schedule_test('published source publishes children only with its CPT publish capability and recursion is guarded', function() {
    $source=reset_schedule_fixture('publish',true);
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule(count($GLOBALS['schedule_insert_args'])===2,'two child rows should be inserted');
    foreach ($GLOBALS['schedule_insert_args'] as $i=>$args) {
      $id=8001+$i;
      check_schedule((int)($GLOBALS['schedule_meta'][$id]['_roxy_capacity']??0)===100,'each generated showing retains the entered seat capacity');
    }
    check_schedule($GLOBALS['schedule_insert_args'][0]['post_status']==='publish' && $GLOBALS['schedule_insert_args'][1]['post_status']==='publish','authorized publish source should publish children');
    check_schedule($GLOBALS['schedule_nested_save_calls']===2,'insert should invoke child save callback');
    check_schedule(($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_generated']??'')==='1','successful batch should be marked generated');
    check_schedule(!isset($GLOBALS['schedule_meta'][$source->ID]['_roxy_pending_schedule']), 'successful schedule clears retained input');
  });

  schedule_test('nonpublic source statuses never create published children', function() {
    foreach (['draft'=>'draft','private'=>'private','pending'=>'pending','future'=>'draft'] as $source_status=>$expected_child_status) {
      $source=reset_schedule_fixture($source_status,true); \RoxyST\CPT::save($source->ID,$source);
      check_schedule(count($GLOBALS['schedule_insert_args'])===2,'expected child rows for '.$source_status);
      foreach ($GLOBALS['schedule_insert_args'] as $args) check_schedule($args['post_status']===$expected_child_status,'child should preserve nonpublic source status');
    }
  });

  schedule_test('published source without publish capability creates drafts', function() {
    $source=reset_schedule_fixture('publish',false); \RoxyST\CPT::save($source->ID,$source);
    foreach ($GLOBALS['schedule_insert_args'] as $args) check_schedule($args['post_status']==='draft','missing CPT publish capability must prevent publishing child');
  });

  schedule_test('shared duplicate-weekend publication decision checks authority and source state', function() {
    $status=new \ReflectionMethod(\RoxyST\CPT::class,'generated_post_status'); if (PHP_VERSION_ID < 80100) $status->setAccessible(true);
    foreach ([['publish',true,'publish'],['publish',false,'draft'],['private',true,'private'],['pending',true,'pending'],['future',true,'draft']] as [$source_status,$allowed,$expected]) {
      $GLOBALS['schedule_publish_allowed']=$allowed;
      check_schedule($status->invoke(null,(object)['post_status'=>$source_status])===$expected,'shared generation status should preserve publication boundary');
    }
    $source=file_get_contents($GLOBALS['schedule_cpt_source']);
    check_schedule(strpos($source,"'post_status' => self::generated_post_status(\$source)")!==false,'weekend duplication must use shared status gate');
  });

  schedule_test('WP_Error or false insert rolls back batch and leaves source unmarked', function() {
    foreach ([false,true] as $return_false) {
      $source=reset_schedule_fixture('publish',true,2,$return_false); \RoxyST\CPT::save($source->ID,$source);
      check_schedule(!isset($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_generated']),'failed child insert must not mark schedule generated');
      check_schedule(count($GLOBALS['schedule_deleted'])===1,'earlier child from a failed batch should be removed');
      check_schedule($GLOBALS['schedule_nested_save_calls']===1,'recursion guard should prevent child save from generating descendants');
      $pending=json_decode($GLOBALS['schedule_meta'][$source->ID]['_roxy_pending_schedule']??'',true);
      check_schedule(count($pending??[])===3 && $pending[2]['start']==='2031-06-03T14:00','failed generation retains all original schedule rows');
      check_schedule(!empty($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_error']),'failed generation retains a visible metabox error');
    }
  });

  schedule_test('failed child metadata persistence deletes the incomplete child and leaves batch retryable', function() {
    $source=reset_schedule_fixture('publish',true);
    $GLOBALS['schedule_meta'][$source->ID]=['_roxy_duration_minutes'=>'60'];
    $child_id=$GLOBALS['schedule_next_id']+1;
    $GLOBALS['schedule_fail_meta_id']=$child_id;
    $GLOBALS['schedule_fail_meta_key']='_roxy_duration_minutes';
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule(count($GLOBALS['schedule_deleted'])===1 && $GLOBALS['schedule_deleted'][0]===$child_id,'incomplete generated child is deleted after a failed metadata write');
    check_schedule(!isset($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_generated']),'failed child metadata does not mark the schedule batch complete');
    check_schedule(count($GLOBALS['schedule_insert_args'])===1,'later children are not created after persistence failure');
  });

  schedule_test('generated child retains verified shared metadata, taxonomy, and thumbnail', function() {
    $source=reset_schedule_fixture('publish',true);
    $GLOBALS['schedule_taxonomy_terms']=[41,42];
    $GLOBALS['schedule_thumbnail_id']=91;
    $child_id=$GLOBALS['schedule_next_id']+1;
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule(($GLOBALS['schedule_meta'][$child_id]['_roxy_start']??'')==='2031-06-02T18:00','child showing time persists');
    check_schedule(($GLOBALS['schedule_meta'][$child_id]['_roxy_pricing_profile']??'')==='movie_evening','child pricing profile persists');
    check_schedule(($GLOBALS['schedule_meta'][$child_id]['_fixture_terms']??[])===[41,42],'child taxonomy assignments persist');
    check_schedule((int)($GLOBALS['schedule_meta'][$child_id]['_thumbnail_id']??0)===91,'child thumbnail persists');
    check_schedule(($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_generated']??'')==='1','batch is marked generated only after child verification');
  });

  schedule_test('failed taxonomy and thumbnail propagation delete incomplete generated children', function() {
    foreach (['terms','thumbnail'] as $failure) {
      $source=reset_schedule_fixture('publish',true);
      // The fixture supplies one taxonomy term and one image only for this case.
      $GLOBALS['schedule_taxonomy_terms']=[41];
      $GLOBALS['schedule_thumbnail_id']=91;
      if ($failure==='terms') $GLOBALS['schedule_fail_terms']=true;
      else $GLOBALS['schedule_fail_thumbnail']=true;
      \RoxyST\CPT::save($source->ID,$source);
      check_schedule(count($GLOBALS['schedule_deleted'])===1,'incomplete child is deleted after '.$failure.' propagation failure');
      check_schedule(!isset($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_generated']),$failure.' failure leaves schedule batch retryable');
    }
  });

  schedule_test('invalid single showing date preserves previous date and all module settings', function() {
    $source=reset_schedule_fixture('draft',false);
    unset($_POST['roxy_use_schedule_builder']);
    $_POST['roxy_start']='2026-02-30T18:00';
    $GLOBALS['schedule_meta'][$source->ID]=['_roxy_start'=>'2031-06-01T18:00','_roxy_capacity'=>'60'];
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule($GLOBALS['schedule_meta'][$source->ID]['_roxy_start']==='2031-06-01T18:00','impossible calendar date does not replace last valid showing date');
    check_schedule($GLOBALS['schedule_meta'][$source->ID]['_roxy_capacity']==='60','invalid date rejects unrelated module settings in the same submission');
    check_schedule(isset($GLOBALS['schedule_transients']['roxy_st_invalid_start_42']),'invalid date requests a visible admin notice');
    check_schedule($GLOBALS['schedule_insert_args']===[],'invalid single date creates no scheduled child');
  });

  schedule_test('valid leap-day local start saves in site timezone', function() {
    $source=reset_schedule_fixture('draft',false);
    unset($_POST['roxy_use_schedule_builder']);
    $_POST['roxy_start']='2032-02-29T18:30';
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule(($GLOBALS['schedule_meta'][$source->ID]['_roxy_start']??'')==='2032-02-29T18:30','valid leap-day showing time is retained exactly as local wall time');
  });

  schedule_test('weekend admin selection rejects impossible and DST-gap local dates', function() {
    $anchor=new \ReflectionMethod(\RoxyST\CPT::class,'weekend_anchor_from_start'); if (PHP_VERSION_ID < 80100) $anchor->setAccessible(true);
    check_schedule($anchor->invoke(null,'2026-02-30T19:30')===null,'impossible saved date has no weekend anchor');
    check_schedule($anchor->invoke(null,'2026-03-08T02:30')===null,'nonexistent spring DST time has no weekend anchor');
    check_schedule($anchor->invoke(null,'2026-03-06T19:30') instanceof \DateTimeImmutable,'valid Friday retains local weekend anchor');
  });

  schedule_test('admin date column refuses to normalize an invalid saved start', function() {
    $GLOBALS['schedule_meta'][991]=['_roxy_start'=>'2026-02-30T19:30'];
    ob_start(); \RoxyST\CPT::render_admin_column('roxy_start',991); $invalid=ob_get_clean();
    check_schedule($invalid==='&mdash;','invalid legacy date renders as unavailable instead of a normalized date');
    $GLOBALS['schedule_meta'][992]=['_roxy_start'=>'2028-02-29T19:30'];
    ob_start(); \RoxyST\CPT::render_admin_column('roxy_start',992); $valid=ob_get_clean();
    check_schedule(str_contains($valid,'Feb 29, 2028 7:30pm'),'admin column shows the exact site-local wall time, not an offset-shifted time');
  });

  schedule_test('one invalid schedule row rejects the entire schedule batch', function() {
    $source=reset_schedule_fixture('draft',false);
    $_POST['roxy_schedule_date'][1]='2026-02-30';
    $GLOBALS['schedule_meta'][$source->ID]=['_roxy_start'=>'2031-06-01T18:00','_roxy_capacity'=>'60'];
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule($GLOBALS['schedule_insert_args']===[],'invalid row prevents partial schedule creation');
    check_schedule($GLOBALS['schedule_meta'][$source->ID]['_roxy_start']==='2031-06-01T18:00','invalid batch preserves original start date');
    check_schedule($GLOBALS['schedule_meta'][$source->ID]['_roxy_capacity']==='60','invalid batch preserves shared settings');
    check_schedule(!isset($GLOBALS['schedule_meta'][$source->ID]['_roxy_schedule_generated']),'invalid batch remains retryable after correction');
  });

  schedule_test('scheduled ticket price change dates shift seven local days across DST', function() {
    $shift=new \ReflectionMethod(\RoxyST\CPT::class,'shift_local_datetime_days'); if (PHP_VERSION_ID < 80100) $shift->setAccessible(true);
    check_schedule($shift->invoke(null,'2026-03-01T19:30',7)==='2026-03-08T19:30','spring DST transition preserves local price-change time');
    check_schedule($shift->invoke(null,'2026-10-25T19:30',7)==='2026-11-01T19:30','fall DST transition preserves local price-change time');
    check_schedule($shift->invoke(null,'2026-02-30T19:30',7)===null,'invalid saved price-change date refuses to create a shifted value');
  });

  schedule_test('next-weekend duplicate writes shifted price dates instead of copying originals', function() {
    $source=reset_schedule_fixture('draft',false);
    $_POST=[];
    $GLOBALS['schedule_meta'][$source->ID]=[
      '_roxy_start'=>'2026-03-01T19:30',
      '_roxy_pid_adult'=>'910001',
      '_roxy_pid_discount'=>'910002',
      '_roxy_pid_matinee'=>'910003',
      '_roxy_pid_live1'=>'910004',
      '_roxy_pid_live2'=>'910005',
      '_roxy_pid_subscriber'=>'910006',
      '_roxy_legacy_product_ids'=>"910001\n910099",
      '_roxy_sales_stats'=>['legacy_buyer_email@example.test'=>['adult'=>2]],
      '_roxy_live_change_at_1'=>'2026-03-01T18:00',
      '_roxy_live_future_price_1'=>'25',
      '_roxy_live_change_at_2'=>'2026-03-01T18:30',
      '_roxy_live_future_price_2'=>'30',
    ];
    $duplicate=new \ReflectionMethod(\RoxyST\CPT::class,'duplicate_showing_to_next_weekend'); if (PHP_VERSION_ID < 80100) $duplicate->setAccessible(true);
    $id=$duplicate->invoke(null,$source->ID);
    check_schedule($id>0,'valid source showing creates one duplicate');
    check_schedule(($GLOBALS['schedule_meta'][$id]['_roxy_start']??'')==='2026-03-08T19:30','duplicate showing date advances seven local days');
    foreach (['_roxy_pid_adult','_roxy_pid_discount','_roxy_pid_matinee','_roxy_pid_live1','_roxy_pid_live2','_roxy_pid_subscriber','_roxy_legacy_product_ids','_roxy_sales_stats'] as $event_data_key) {
      check_schedule(($GLOBALS['schedule_meta'][$id][$event_data_key]??'')==='','duplicate omits event-specific product mappings and cached sales stats: '.$event_data_key);
    }
    check_schedule(($GLOBALS['schedule_meta'][$id]['_roxy_live_change_at_1']??'')==='2026-03-08T18:00','first scheduled price change shifts with duplicate');
    check_schedule(($GLOBALS['schedule_meta'][$id]['_roxy_live_change_at_2']??'')==='2026-03-08T18:30','second scheduled price change shifts with duplicate');
  });

  schedule_test('invalid scheduled price-change date preserves prior values and shared settings', function() {
    $source=reset_schedule_fixture('draft',false);
    unset($_POST['roxy_use_schedule_builder']);
    $_POST['roxy_start']='2031-06-01T18:00';
    $_POST['roxy_live_change_at_1']='2026-02-30T19:30';
    $GLOBALS['schedule_meta'][$source->ID]=['_roxy_start'=>'2031-06-01T18:00','_roxy_capacity'=>'60','_roxy_live_change_at_1'=>'2026-02-28T19:30'];
    \RoxyST\CPT::save($source->ID,$source);
    check_schedule($GLOBALS['schedule_meta'][$source->ID]['_roxy_live_change_at_1']==='2026-02-28T19:30','impossible price change date leaves old date intact');
    check_schedule($GLOBALS['schedule_meta'][$source->ID]['_roxy_capacity']==='60','invalid price date rejects unrelated settings in the submission');
  });

  echo "All schedule child status regressions passed.\n";
}
