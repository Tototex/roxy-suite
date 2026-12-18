<?php
/** Subprocess regression for Inventory handlers whose redirects terminate execution. */
$candidate = ($argv[1] ?? '') === '--worker' ? ($argv[2] ?? '') : ($argv[1] ?? dirname(__DIR__).'/includes/modules/inventory/includes/class-roxy-inventory-admin.php');
if (!is_file($candidate)) throw new RuntimeException('Inventory Admin candidate missing: '.$candidate);

if (($argv[1] ?? '') === '--worker') {
  define('ABSPATH', __DIR__);
  define('DAY_IN_SECONDS', 86400);
  $candidate = $argv[2] ?? '';
  $case = $argv[3] ?? '';
  $namespace = 'InventoryHandlerFixture_'.bin2hex(random_bytes(4));
  $GLOBALS['inventory_worker_case'] = $case;
  $GLOBALS['inventory_worker_events'] = [];
  $GLOBALS['inventory_worker_update_option'] = true;
  $GLOBALS['inventory_worker_option'] = null;
  $GLOBALS['inventory_worker_schedule_calls'] = 0;
  $GLOBALS['inventory_worker_mail_calls'] = 0;
  $GLOBALS['inventory_worker_mail_to'] = '';
  $GLOBALS['inventory_worker_order_status'] = '';
  $GLOBALS['inventory_worker_created_lines'] = [];

  eval('namespace '.$namespace.';
    final class Store {
      public static array $calls=[];
      public static function update_product(int $id,array $data):void { $GLOBALS["inventory_worker_events"][]="product-write"; if($GLOBALS["inventory_worker_case"]==="product_fail") throw new \\RuntimeException("product storage failure"); self::$calls[]=["product",$id,$data]; }
      public static function update_vendor(int $id,array $data):void { $GLOBALS["inventory_worker_events"][]="vendor-write"; if($GLOBALS["inventory_worker_case"]==="vendor_fail") throw new \\RuntimeException("vendor storage failure"); self::$calls[]=["vendor",$id,$data]; }
      public static function log(string $type,string $status,string $message):bool { self::$calls[]=["log",$type,$status]; return in_array($GLOBALS["inventory_worker_case"],["zero_qty_unknown_cost","direct_send_success","cancel_during_mail","reconcile_manager","reconcile_vendor","reconcile_not_delivered"],true); }
      public static function vendors():array { $delivery_case=in_array($GLOBALS["inventory_worker_case"],["manager_to_vendor","vendor_to_manager","manager_recipient_changed","direct_send_success"],true); return [["name"=>"Fixture Vendor","order_method"=>$delivery_case?"email":"phone","email"=>$delivery_case?"vendor@example.test":"","minimum_amount"=>0.0]]; }
      public static function all_vendors():array { return self::vendors(); }
      public static function products():array {
        $products=[["id"=>4,"name"=>"Fixture Item","vendor"=>"Fixture Vendor","square_variation_id"=>"var-4","on_hand"=>2,"pack_size"=>1,"unit_cost"=>5,"minimum_amount"=>0]];
        if($GLOBALS["inventory_worker_case"]==="unknown_cost")$products[0]["unit_cost"]=0;
        if($GLOBALS["inventory_worker_case"]==="malformed_cost")$products[0]["unit_cost"]="not-a-price";
        if($GLOBALS["inventory_worker_case"]==="overflowing_cost")$products[0]["unit_cost"]="1e309";
        if($GLOBALS["inventory_worker_case"]==="zero_qty_unknown_cost")$products[]=["id"=>5,"name"=>"Unknown Cost Item","vendor"=>"Fixture Vendor","square_variation_id"=>"var-5","on_hand"=>2,"pack_size"=>1,"unit_cost"=>0,"minimum_amount"=>0];
        return $products;
      }
      public static function transaction(callable $callback) { return $callback(); }
      public static function order_for_submission(string $key):?array { $GLOBALS["inventory_worker_events"][]="submission-lookup"; return $GLOBALS["inventory_worker_case"]==="samekey_replay"?["id"=>73]:null; }
      public static function create_order(string $vendor,array $lines,float $total,float $minimum,string $status="pending_manager",?string $key=null):int { $GLOBALS["inventory_worker_created_lines"]=$lines; $GLOBALS["inventory_worker_order_status"]=$status; self::$calls[]=["create_order",$status]; return 73; }
      public static function order(int $id):?array { $case=$GLOBALS["inventory_worker_case"]; $status=$case==="cancel_log_failure"?"ordered":(str_starts_with($case,"reconcile_")?"email_sending":($GLOBALS["inventory_worker_order_status"]?:"approval_emailed")); $created_at=$case==="reconcile_too_young"?date("Y-m-d H:i:s"):($case==="reconcile_malformed"?"not-a-date":"2000-01-01 00:00:00"); return ["id"=>$id,"vendor"=>"Fixture Vendor","status"=>$status,"created_at"=>$created_at]; }
      public static function update_order_status(int $id,string $status):bool { if(str_contains($GLOBALS["inventory_worker_case"],"status_failure"))throw new \\RuntimeException("status storage failure"); $GLOBALS["inventory_worker_order_status"]=$status; self::$calls[]=["status",$id,$status]; return true; }
    }
    final class Settings {
      public const OPTION_KEY="fixture_inventory_settings";
      public static function sanitize(array $input):array { return ["schedule_enabled"=>empty($input["schedule_enabled"])?"0":"1","direct_vendor_sending_enabled"=>empty($input["direct_vendor_sending_enabled"])?"0":"1"]; }
      public static function get(string $key,$default="") { $case=$GLOBALS["inventory_worker_case"]; if($key==="jason_email")return $case==="manager_recipient_changed"?"newmanager@example.test":"manager@example.test"; if($key==="direct_vendor_sending_enabled")return in_array($case,["manager_to_vendor","direct_send_success"],true)?"1":"0"; return $default; }
    }
    final class Scheduler { public static function sync_schedule():void { $GLOBALS["inventory_worker_schedule_calls"]++; if($GLOBALS["inventory_worker_case"]==="settings_schedule_failure") throw new \\RuntimeException("schedule failure"); } }
  ');

  final class InventoryWorkerRedirect extends RuntimeException { public string $url; public function __construct(string $url){$this->url=$url;} }
  final class InventoryWorkerDie extends RuntimeException {}
  function roxy_suite_user_can_access_admin():bool { $GLOBALS['inventory_worker_events'][]='guard'; return true; }
  function check_admin_referer($action) { $GLOBALS['inventory_worker_events'][]='nonce:'.$action; return true; }
  function wp_die($message='') { throw new InventoryWorkerDie((string)$message); }
  function wp_safe_redirect($url) { throw new InventoryWorkerRedirect((string)$url); }
  function admin_url($path=''):string { return '/wp-admin/'.$path; }
  function add_query_arg($args,$url=''):string { return $url.(str_contains($url,'?')?'&':'?').http_build_query($args); }
  function sanitize_text_field($value):string { return trim((string)$value); }
  function sanitize_textarea_field($value):string { return trim((string)$value); }
  function sanitize_email($value):string { return trim((string)$value); }
  function sanitize_key($value):string { return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$value)); }
  function wp_unslash($value) { return $value; }
  function current_time($type):string { return '2039-01-02 03:04:05'; }
  function wp_timezone():DateTimeZone { return new DateTimeZone('UTC'); }
  function get_current_user_id():int { return 7; }
  function is_email($value):bool { return filter_var($value,FILTER_VALIDATE_EMAIL)!==false; }
  function wp_json_encode($value):string { return json_encode($value); }
  function wp_salt($scheme='auth'):string { return 'fixture-hmac-key'; }
  function absint($value):int { return abs((int)$value); }
  function update_option($key,$value):bool { $GLOBALS['inventory_worker_events'][]='option-write'; if($GLOBALS['inventory_worker_update_option']) $GLOBALS['inventory_worker_option']=$value; return (bool)$GLOBALS['inventory_worker_update_option']; }
  function get_option($key,$default=false) { return $GLOBALS['inventory_worker_option'] ?? $default; }
  function wp_mail($to,$subject,$body):bool { $GLOBALS['inventory_worker_mail_calls']++; $GLOBALS['inventory_worker_mail_to']=(string)$to; if($GLOBALS['inventory_worker_case']==='cancel_during_mail') { $_POST['order_id']=73; try { ($GLOBALS['inventory_worker_admin'])::cancel_order(); } catch (InventoryWorkerRedirect $e) { $GLOBALS['inventory_worker_cancel_redirect']=$e->url; } } if($GLOBALS['inventory_worker_case']==='throw_mail_uncertain')throw new RuntimeException('transport response lost'); return !in_array($GLOBALS['inventory_worker_case'],['unsent_status_failure','samekey_replay'],true); }

  require_once dirname($candidate).'/class-roxy-inventory-scheduler.php';
  class_alias(\RoxyInventory\StockAlerts::class,$namespace.'\\StockAlerts');
  $source=file_get_contents($candidate);
  if(!is_string($source)) throw new RuntimeException('Could not read candidate source.');
  $source=str_replace('namespace RoxyInventory;','namespace '.$namespace.';',$source);
  eval('?>'.$source);
  $admin='\\'.$namespace.'\\Admin';
  $GLOBALS['inventory_worker_admin']=$admin;
  $_POST=[]; $_SERVER['REQUEST_METHOD']='POST';
  $settings_post=static fn()=>['inventory_settings_complete'=>'1','jason_email'=>'manager@example.test','timezone'=>'America/Los_Angeles','schedule_time'=>'23:00','tripp_order_instructions'=>'Bottle instructions','odom_order_instructions'=>'Wine instructions'];
  switch($case) {
    case 'product_fail': case 'product_missing': case 'product_fraction': case 'product_bad_cost': case 'product_bad_vendor': case 'product_bad_id': case 'product_bad_status': case 'product_success': case 'product_untracked':
      $_POST=['id'=>9,'vendor'=>'Fixture Vendor','pack_size'=>'12','reorder_point'=>'20','target_stock'=>'60','unit_cost'=>'1.50','unit_cost_status'=>'estimate','unit_cost_source'=>'legacy estimate','unit_cost_checked_at'=>'','supplier_sku'=>'','override_qty'=>''];
      if($case==='product_missing')unset($_POST['target_stock']);
      if($case==='product_fraction')$_POST['pack_size']='1.5';
      if($case==='product_bad_cost')$_POST['unit_cost']='1.555';
      if($case==='product_bad_vendor')$_POST['vendor']='Unknown';
      if($case==='product_bad_id')$_POST['id']=['9'];
      if($case==='product_bad_status')$_POST['tracking_status']='maybe';
      if($case==='product_untracked')$_POST['tracking_status']='not_tracked';
      $call=static fn()=>$admin::save_product();break;
    case 'vendor_fail': case 'vendor_missing': case 'vendor_bad_method': case 'vendor_bad_email': case 'vendor_bad_minimum': case 'vendor_success':
      $_POST=['id'=>6,'order_method'=>'email','email'=>'vendor@example.invalid','minimum_amount'=>'25.00','delivery_notes'=>''];
      if($case==='vendor_missing')unset($_POST['email']);
      if($case==='vendor_bad_method')$_POST['order_method']='bitcoin';
      if($case==='vendor_bad_email')$_POST['email']='invalid';
      if($case==='vendor_bad_minimum')$_POST['minimum_amount']='-1';
      $call=static fn()=>$admin::save_vendor();break;
    case 'settings_unchanged': $GLOBALS['inventory_worker_update_option']=false; $GLOBALS['inventory_worker_option']=['schedule_enabled'=>'0','direct_vendor_sending_enabled'=>'0']; $_POST=$settings_post(); $call=static fn()=>$admin::save_settings(); break;
    case 'settings_not_saved': $GLOBALS['inventory_worker_update_option']=false; $GLOBALS['inventory_worker_option']=['fixture'=>'old']; $_POST=$settings_post(); $call=static fn()=>$admin::save_settings(); break;
    case 'settings_schedule_failure': $_POST=$settings_post(); $call=static fn()=>$admin::save_settings(); break;
    case 'settings_missing_tail': $_POST=$settings_post(); unset($_POST['odom_order_instructions']); $call=static fn()=>$admin::save_settings(); break;
    case 'settings_missing_marker': $_POST=$settings_post(); unset($_POST['inventory_settings_complete']); $call=static fn()=>$admin::save_settings(); break;
    case 'settings_array_required': $_POST=$settings_post(); $_POST['timezone']=['America/Los_Angeles']; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_array_alert': $_POST=$settings_post(); $_POST['admin_alert_email']=['alerts@example.test']; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_array_checkbox': $_POST=$settings_post(); $_POST['schedule_enabled']=['1']; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_bad_email': $_POST=$settings_post(); $_POST['jason_email']='invalid'; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_bad_alert_email': $_POST=$settings_post(); $_POST['admin_alert_email']='invalid'; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_bad_timezone': $_POST=$settings_post(); $_POST['timezone']='Not/A_Timezone'; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_timezone_offset': $_POST=$settings_post(); $_POST['timezone']='+05:00'; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_bad_time': $_POST=$settings_post(); $_POST['schedule_time']='25:90'; $call=static fn()=>$admin::save_settings(); break;
    case 'settings_checkboxes_absent': $_POST=$settings_post(); $call=static fn()=>$admin::save_settings(); break;
    case 'settings_checkboxes_on': $_POST=$settings_post(); $_POST['schedule_enabled']='1'; $_POST['direct_vendor_sending_enabled']='1'; $call=static fn()=>$admin::save_settings(); break;
    case 'send_log_failure':
    case 'sent_status_failure':
    case 'unsent_status_failure':
    case 'throw_mail_uncertain':
    case 'samekey_replay':
    case 'manager_to_vendor':
    case 'vendor_to_manager':
    case 'manager_recipient_changed':
    case 'direct_send_success':
    case 'unknown_cost':
    case 'malformed_cost':
    case 'overflowing_cost':
    case 'zero_qty_unknown_cost':
    case 'cancel_during_mail':
      $store=$namespace.'\\Store';
      $vendor_row=$store::vendors()[0];$products=$store::products();
      $review_direct=in_array($case,['vendor_to_manager','direct_send_success'],true);
      $review_recipient=$review_direct?'vendor@example.test':'manager@example.test';
      $review_token=$admin::review_token($vendor_row,$products,$review_direct,$review_recipient);
      $_POST=['vendor'=>'Fixture Vendor','submission_key'=>str_repeat('a',64),'review_complete'=>'1','review_token'=>$review_token,'order_qty'=>['4'=>'1']];
      if($case==='zero_qty_unknown_cost')$_POST['order_qty']['5']='0';
      $call=static fn()=>$admin::send_draft(); break;
    case 'cancel_log_failure': $_POST=['order_id'=>73]; $call=static fn()=>$admin::cancel_order(); break;
    case 'reconcile_manager': case 'reconcile_vendor': case 'reconcile_not_delivered': case 'reconcile_no_attestation': case 'reconcile_too_young': case 'reconcile_malformed': case 'reconcile_invalid':
      $_POST=['order_id'=>73,'checked_inbox'=>$case==='reconcile_no_attestation'?'':'1','delivery_outcome'=>match($case){'reconcile_manager'=>'manager_received','reconcile_vendor'=>'vendor_received','reconcile_not_delivered'=>'not_delivered','reconcile_invalid'=>'other',default=>'vendor_received'}];
      $call=static fn()=>$admin::reconcile_email_send(); break;
    case 'decision_log_failure':
      $expires=time()+600; $decision_method=new ReflectionMethod($admin,'decision_token'); if (PHP_VERSION_ID < 80100) $decision_method->setAccessible(true); $token=$decision_method->invoke(null,73,'ordered',$expires);
      $_POST=['order_id'=>73,'decision'=>'ordered','expires'=>$expires,'token'=>$token,'_wpnonce'=>'fixture'];
      $call=static fn()=>$admin::order_decision(); break;
    default: throw new RuntimeException('Unknown subprocess case: '.$case);
  }
  $redirect=''; $died='';
  try { $call(); } catch(InventoryWorkerRedirect $e) { $redirect=$e->url; } catch(InventoryWorkerDie $e) { $died=$e->getMessage(); }
  $store='\\'.$namespace.'\\Store';
  echo json_encode(['case'=>$case,'redirect'=>$redirect,'cancel_redirect'=>$GLOBALS['inventory_worker_cancel_redirect']??'','died'=>$died,'events'=>$GLOBALS['inventory_worker_events'],'store_calls'=>$store::$calls,'schedule_calls'=>$GLOBALS['inventory_worker_schedule_calls'],'mail_calls'=>$GLOBALS['inventory_worker_mail_calls'],'mail_to'=>$GLOBALS['inventory_worker_mail_to'],'order_status'=>$GLOBALS['inventory_worker_order_status'],'created_lines'=>$GLOBALS['inventory_worker_created_lines'],'option'=>$GLOBALS['inventory_worker_option']]);
  exit;
}

$cases=['product_fail','vendor_fail','settings_unchanged','settings_not_saved','settings_schedule_failure','settings_missing_tail','settings_missing_marker','settings_array_required','settings_array_alert','settings_array_checkbox','settings_bad_email','settings_bad_alert_email','settings_bad_timezone','settings_timezone_offset','settings_bad_time','settings_checkboxes_absent','settings_checkboxes_on','send_log_failure','cancel_log_failure','decision_log_failure','reconcile_manager','reconcile_vendor','reconcile_not_delivered','reconcile_no_attestation','reconcile_too_young','reconcile_malformed','reconcile_invalid'];
$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException('FAIL: '.$label);echo 'PASS: '.$label."\n";$checks++;};
$run=static function(string $case)use($candidate):array{
  $pipes=[]; $process=proc_open([PHP_BINARY,__FILE__,'--worker',$candidate,$case],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  if(!is_resource($process))throw new RuntimeException('Could not start isolated Inventory handler subprocess.');
  fclose($pipes[0]); $stdout=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);
  if($status!==0)throw new RuntimeException('Handler subprocess failed ('.$case.'): '.$stderr.' '.$stdout);
  $decoded=json_decode(trim($stdout),true); if(!is_array($decoded))throw new RuntimeException('Invalid subprocess result ('.$case.'): '.$stdout.' '.$stderr);
  return $decoded;
};
$url_args=static function(array $result):array{parse_str((string)parse_url($result['redirect'],PHP_URL_QUERY),$query);return $query;};

foreach(['product_fail'=>'roxy_inventory_save_product','vendor_fail'=>'roxy_inventory_save_vendor'] as $case=>$nonce){
  $result=$run($case);$query=$url_args($result);
  $check(($query['ok']??'')==='0'&&str_contains(rawurldecode($query['message']??''),'could not be saved'),$case.' reports failure rather than success');
  $check(array_slice($result['events'],0,2)===['guard','nonce:'.$nonce],$case.' retains authorization and nonce checks before storage');
  $check(in_array($case==='product_fail'?'product-write':'vendor-write',$result['events'],true),$case.' reaches injected storage failure with a valid complete form');
}
$unchanged=$run('settings_unchanged');$q=$url_args($unchanged);
$check(($q['ok']??'')==='1'&&str_contains(rawurldecode($q['message']??''),'saved')&&$unchanged['schedule_calls']===1,'unchanged sanitized settings (false update_option with equal stored value) are accepted and schedule sync runs');
$not_saved=$run('settings_not_saved');$q=$url_args($not_saved);
$check(($q['ok']??'')==='0'&&str_contains(rawurldecode($q['message']??''),'not saved')&&$not_saved['schedule_calls']===0,'false update_option with different stored settings reports failure and skips scheduling');
$schedule=$run('settings_schedule_failure');$q=$url_args($schedule);$message=rawurldecode($q['message']??'');
$check(($q['ok']??'')==='0'&&str_contains($message,'settings were saved')&&str_contains($message,'schedule synchronization failed'), 'schedule exception reports saved settings and distinct scheduling failure');
$check(array_slice($schedule['events'],0,2)===['guard','nonce:roxy_inventory_save_settings'],'settings guard and nonce remain before option mutation');
foreach(['settings_missing_tail','settings_missing_marker','settings_array_required','settings_array_alert','settings_array_checkbox','settings_bad_email','settings_bad_alert_email','settings_bad_timezone','settings_timezone_offset','settings_bad_time'] as $case) {
  $result=$run($case); $q=$url_args($result);
  $check(($q['ok']??'')==='0' && !in_array('option-write',$result['events'],true) && $result['schedule_calls']===0,$case.' rejects malformed settings before option write and schedule sync');
}
foreach(['settings_checkboxes_absent'=>['0','0'],'settings_checkboxes_on'=>['1','1']] as $case=>$expected) {
  $result=$run($case); $q=$url_args($result);
  $check(($q['ok']??'')==='1' && $result['schedule_calls']===1 && [$result['option']['schedule_enabled'],$result['option']['direct_vendor_sending_enabled']] === $expected,$case.' preserves absent/off or explicit/on checkbox semantics');
}
foreach(['send_log_failure','cancel_log_failure','decision_log_failure'] as $case){
  $result=$run($case);$q=$url_args($result);$message=rawurldecode($q['message']??'');
  $check(($q['ok']??'')==='0'&&str_contains($message,'activity log could not be saved')&&str_contains($message,$case==='send_log_failure'?'Do not submit':'Do not repeat')&&($q['order_id']??'')==='73',$case.' warns action completed, prevents duplicate retry, and preserves order ID');
  if($case==='send_log_failure')$check($result['mail_calls']===1&&$result['order_status']==='approval_emailed','mail-log failure reports the already-sent email and persisted order state');
  if($case==='cancel_log_failure')$check($result['order_status']==='cancelled','cancel-log failure reports the already-completed cancellation');
  if($case==='decision_log_failure')$check($result['order_status']==='ordered','decision-log failure reports the already-completed vendor decision');
}
foreach(['reconcile_manager'=>'approval_emailed','reconcile_vendor'=>'ordered','reconcile_not_delivered'=>'email_failed'] as $case=>$status){
  $result=$run($case);$q=$url_args($result);$events=$result['events'];
  $check(($q['ok']??'')==='1'&&$result['order_status']===$status&&in_array(['status',73,$status],$result['store_calls'],true),'stale send reconciles '.$case.' into '.$status);
  $check(array_slice($events,0,2)===['guard','nonce:roxy_inventory_reconcile_email_send']&&in_array(['log','email_delivery_reconciled','success'],$result['store_calls'],true)&&$result['mail_calls']===0,'reconciliation '.$case.' is authorized, audited, and never sends email');
}
foreach(['reconcile_no_attestation','reconcile_too_young','reconcile_malformed','reconcile_invalid'] as $case){
  $result=$run($case);$q=$url_args($result);
  $check(($q['ok']??'')==='0'&&!array_filter($result['store_calls'],static fn($call)=>($call[0]??'')==='status')&&$result['mail_calls']===0,$case.' refuses unsafe recovery without changing state or sending email');
}
foreach(['unknown_cost','malformed_cost','overflowing_cost'] as $case) {
  $invalid_cost=$run($case);$q=$url_args($invalid_cost);
  $check(($q['ok']??'')==='0'&&str_contains(rawurldecode($q['message']??''),'explicitly mark the item Free')&&$invalid_cost['mail_calls']===0&&!in_array(['create_order','email_sending'],$invalid_cost['store_calls'],true),'positive quantity with '.$case.' is rejected before order creation or mail');
}
foreach(['manager_to_vendor','vendor_to_manager','manager_recipient_changed'] as $case) {
  $stale_delivery=$run($case);$q=$url_args($stale_delivery);$message=rawurldecode($q['message']??'');
  $check(($q['ok']??'')==='0'&&str_contains($message,'review is incomplete')&&$stale_delivery['mail_calls']===0&&!in_array(['create_order','email_sending'],$stale_delivery['store_calls'],true),$case.' rejects changed delivery mode/recipient before order creation or email');
}
$direct_success=$run('direct_send_success');
$check(($url_args($direct_success)['ok']??'')==='1'&&$direct_success['mail_calls']===1&&$direct_success['mail_to']==='vendor@example.test'&&$direct_success['order_status']==='ordered','freshly reviewed direct delivery still emails the vendor and marks the order Ordered');
$cancel_during_mail=$run('cancel_during_mail');
$check(($url_args($cancel_during_mail)['ok']??'')==='1'&&$cancel_during_mail['mail_calls']===1&&$cancel_during_mail['order_status']==='approval_emailed'&&str_contains(rawurldecode(rawurldecode($cancel_during_mail['cancel_redirect']??'')),'already closed or its email is still being sent'),'concurrent cancel during wp_mail is rejected while vendor remains locked; successful send records approval: '.json_encode($cancel_during_mail));
$zero_unknown=$run('zero_qty_unknown_cost');
$check(($url_args($zero_unknown)['ok']??'')==='1'&&$zero_unknown['mail_calls']===1&&$zero_unknown['mail_to']==='manager@example.test'&&in_array(['create_order','email_sending'],$zero_unknown['store_calls'],true)&&count($zero_unknown['created_lines'])===1&&$zero_unknown['created_lines'][0]['product']==='Fixture Item','unknown-cost row at zero quantity is omitted while a separately priced order is created and mailed to the manager');
foreach(['sent_status_failure'] as $case) {
  $result=$run($case); $q=$url_args($result); $message=rawurldecode($q['message']??'');
  $check(($q['ok']??'')==='0' && ($q['order_id']??'')==='73' && str_contains($message,'Order email sent'),'status failure preserves actual mail outcome: '.$case);
  $check($result['mail_calls']===1 && $result['order_status']==='email_sending','status failure does not repeat email and keeps vendor locked for reconciliation: '.$case);
}
foreach(['unsent_status_failure','throw_mail_uncertain'] as $case) {
  $result=$run($case); $q=$url_args($result); $message=rawurldecode($q['message']??'');
  $safe_recovery=$case==='unsent_status_failure'?str_contains($message,'Do not resubmit or cancel'):str_contains($message,'cancel only if the order was not placed');
  $check(($q['ok']??'')==='0' && ($q['order_id']??'')==='73' && str_contains($message,'delivery could not be confirmed') && str_contains($message,'Do not resubmit') && $safe_recovery,$case.' warns against retry and follows the correct locked/unlocked recovery path: '.$message);
  $expected_status=$case==='throw_mail_uncertain'?'pending_manager':'email_sending';
  $check($result['mail_calls']===1 && $result['order_status']===$expected_status && in_array(['create_order','email_sending'],$result['store_calls'],true) && !in_array(['status',73,'email_failed'],$result['store_calls'],true),$case.' returns to pending only after failed send resolves, or retains lock if status storage fails');
}
$replay=$run('samekey_replay'); $q=$url_args($replay);
$check(($q['ok']??'')==='1' && ($q['order_id']??'')==='73' && str_contains(rawurldecode($q['message']??''),'No second email was sent') && $replay['mail_calls']===0 && !in_array(['create_order','email_sending'],$replay['store_calls'],true),'same submission-key replay never sends another email');
foreach(['product_missing','product_fraction','product_bad_cost','product_bad_vendor','product_bad_id','product_bad_status','vendor_missing','vendor_bad_method','vendor_bad_email','vendor_bad_minimum']as$case){
  $result=$run($case);$q=$url_args($result);
  $check(($q['ok']??'')==='0' && !$result['store_calls'],$case.' rejects before any storage write');
}
foreach(['product_success','product_untracked','vendor_success']as$case){
  $result=$run($case);$q=$url_args($result);
  $check(($q['ok']??'')==='1' && count($result['store_calls'])===1,$case.' complete valid save remains available');
  if($case==='product_success')$check(!array_key_exists('tracking_status',$result['store_calls'][0][2]),'legacy rule save without status cannot reset Not tracked');
  if($case==='product_untracked')$check($result['store_calls'][0][2]['tracking_status']==='not_tracked','explicit Not tracked status retained');
}
echo "Passed {$checks} isolated Inventory handler error checks.\n";
