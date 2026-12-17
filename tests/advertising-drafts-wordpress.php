<?php
/** WordPress integration checks; mail intercepted, fixture removed. */
if (!defined('WP_CLI') || !WP_CLI) exit(1);
$checks=0; $id=0; $sent=0;
$assert=static function($ok,$label) use (&$checks) { if (!$ok) throw new RuntimeException($label); $checks++; };
$gate=static function() use (&$sent) { $sent++; return true; };
add_filter('pre_wp_mail',$gate,PHP_INT_MAX);
$before=RoxyAdvertising\Module::settings();
try {
    $id=RoxyAdvertising\Store::save('advertiser',['name'=>'Draft fixture '.wp_generate_uuid4(),'stage'=>'prospect','email'=>'draft@example.invalid']);
    $assert(RoxyAdvertising\Store::outreach_draft($id)===[],'No invented draft');
    $draft=RoxyAdvertising\Store::save_outreach_draft($id,'prospect','Hello <b>local</b> business',"Hello\n\nJason's invitation.",'');
    $assert($draft['subject']==='Hello local business','Subject sanitized');
    $assert(str_contains($draft['body'],"Jason's"),'Apostrophe preserved');
    $assert(RoxyAdvertising\Store::outreach_draft($id)===$draft,'Draft persisted');
    $assert(RoxyAdvertising\Store::save_outreach_draft($id,'prospect',$draft['subject'],$draft['body'],$draft['modified'])===$draft,'Identical save is idempotent');
    try { RoxyAdvertising\Store::save_outreach_draft($id,'prospect','Other','Changed',''); $assert(false,'Stale edit accepted'); }
    catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'changed'),'Stale draft rejected'); }
    try { RoxyAdvertising\Store::save_outreach_draft(0,'prospect','Other','Changed'); $assert(false,'Missing advertiser accepted'); }
    catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'advertiser'),'Missing advertiser rejected'); }
    try { RoxyAdvertising\Store::save_outreach_draft($id,'unknown','Other','Changed'); $assert(false,'Invalid message type accepted'); }
    catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'type'),'Invalid type rejected'); }
    $changed=RoxyAdvertising\Store::save_outreach_draft($id,'prospect','Updated',$draft['body'],$draft['modified']);
    $assert($changed['request_id']!==$draft['request_id'],'Changed draft gets a fresh send claim');
    $assert($sent===0,'Saving drafts never invokes mail');
    $assert(RoxyAdvertising\Module::settings()===$before,'Drafting preserves mail and report settings');
    $admins=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
    $previous=get_current_user_id(); wp_set_current_user((int)$admins[0]);
    $old_get=$_GET; $_GET=['page'=>'roxy-advertising','tab'=>'outreach','advertiser_id'=>$id];
    ob_start(); RoxyAdvertising\Admin::render(); $html=ob_get_clean();
    $_GET=$old_get; wp_set_current_user($previous);
    $assert(str_contains($html,'Review draft') && str_contains($html,'Save draft'),'Draft list and save controls rendered');
    $assert(str_contains($html,'value="Updated"') && str_contains($html,esc_textarea($draft['body'])),'Saved subject/body loaded for editing');
    echo wp_json_encode(['passed'=>$checks,'mail_attempts'=>$sent])."\n";
} finally {
    remove_filter('pre_wp_mail',$gate,PHP_INT_MAX);
    foreach (RoxyAdvertising\Store::all('activity',['record_id'=>$id]) as $a) wp_delete_post($a['id'],true);
    if ($id) wp_delete_post($id,true);
}
