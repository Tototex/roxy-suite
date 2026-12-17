<?php
// Read-only candidate rendering against production queues, no publishing actions.
if (!defined('ABSPATH')) exit;
global $wpdb;
$root=$args[0]??dirname(__DIR__);
$base=$root.'/includes/modules/social-publisher/includes/';
$queue=str_replace('final class GoogleQueue {','final class SharedRenderGoogleQueue {',file_get_contents($base.'class-roxy-social-google-queue.php'));
eval(substr($queue,5));
$google=str_replace('final class GoogleAdmin {','final class UnifiedRenderGoogleAdmin {',file_get_contents($base.'class-roxy-social-google-admin.php'));
eval(substr($google,5));
$controls=str_replace(['final class Unified {','GoogleAdmin::','GoogleQueue::'],['final class UnifiedRenderControls {','UnifiedRenderGoogleAdmin::','SharedRenderGoogleQueue::'],file_get_contents($base.'class-roxy-social-unified.php'));
eval(substr($controls,5));
$admin=str_replace(['final class Admin {','GoogleAdmin::','Unified::','dirname(__DIR__)'],['final class UnifiedRenderAdmin {','UnifiedRenderGoogleAdmin::','UnifiedRenderControls::',var_export($root.'/includes/modules/social-publisher',true)],file_get_contents($base.'class-roxy-social-admin.php'));
eval(substr($admin,5));
$before=hash('sha256',serialize([$wpdb->get_results('SELECT * FROM '.RoxySocial\Store::table_name().' ORDER BY id',ARRAY_A),RoxySocial\GoogleQueue::all(),RoxySocial\Google::option('enabled')]));
$admins=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
if (!$admins) throw new RuntimeException('Administrator context required.');
wp_set_current_user((int)$admins[0]);
$checks=0;
$assert=static function($ok,$label)use(&$checks){$checks++;if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";};
foreach ([['status'=>'approved'],['status'=>'all'],['status'=>'needs_review'],[],['tab'=>'settings'],['tab'=>'settings','section'=>'google'],['tab'=>'settings','section'=>'hangar'],['tab'=>'settings','section'=>'meta'],['tab'=>'settings','section'=>'ai'],['tab'=>'settings','section'=>'video'],['tab'=>'google']] as $query) {
    $_GET=$query; ob_start(); RoxySocial\UnifiedRenderAdmin::render_page(); $html=ob_get_clean();
    $assert(str_contains($html,'>Settings</a>') && !str_contains($html,'>Meta Connection</a>'), 'Unified navigation: '.json_encode($query));
    if (($query['status']??'')==='approved') {
        $assert(str_contains($html,'<th>Status</th>') && str_contains($html,'<th>Platforms</th>'), 'Status and Platforms columns render.');
        $assert(!str_contains($html,'Use shared caption and time for Google') && !str_contains($html,'name="sync_google"'), 'Shared-default opt-in checkbox removed.');
        $assert(str_contains($html,'Google customization'), 'Optional Google customization is available.');
        $assert(substr_count($html,'name="send_google"')>=3 && str_contains($html,'Un-approve selected platforms'), 'Per-post platform selectors and combined approval controls render.');
    }
    if (($query['status']??'')==='all') $assert(str_contains($html,'Other Google posts') && str_contains($html,'Google: Removed'), 'Orphan/test history retained in shared drafts view.');
    if (($query['section']??'')==='google') $assert(str_contains($html,'Enable approved Google posts') && !str_contains($html,'Google Posts</h2>'), 'Google settings contain connection controls without a second drafts list.');
    if (($query['section']??'')==='hangar') $assert(str_contains($html,'Save Hangar Connection') && !str_contains($html,'Search Assets'), 'Hangar settings separated from asset workflow.');
}
$after=hash('sha256',serialize([$wpdb->get_results('SELECT * FROM '.RoxySocial\Store::table_name().' ORDER BY id',ARRAY_A),RoxySocial\GoogleQueue::all(),RoxySocial\Google::option('enabled')]));
$assert($before===$after,'Rendering all tabs preserves publishing records and enablement.');
echo "Unified rendering checks passed: $checks\n";
