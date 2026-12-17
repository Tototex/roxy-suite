<?php
// Run with wp eval-file and a candidate source root. Temporary tables only; blocks outbound HTTP.
if (!defined('ABSPATH')) exit;
global $wpdb;
$root = $args[0] ?? dirname(__DIR__);
$base = $root . '/includes/modules/social-publisher/includes/';
$queue = str_replace('final class GoogleQueue {', 'final class UnifiedFixtureQueue {', file_get_contents($base . 'class-roxy-social-google-queue.php'));
eval(substr($queue, 5));
$store = str_replace('final class Store {', 'final class UnifiedFixtureStore {', file_get_contents($base . 'class-roxy-social-store.php'));
eval(substr($store, 5));
$unified = str_replace(['final class Unified {','Store::','GoogleQueue::'], ['final class UnifiedFixture {','UnifiedFixtureStore::','UnifiedFixtureQueue::'], file_get_contents($base . 'class-roxy-social-unified.php'));
eval(substr($unified, 5));
use RoxySocial\UnifiedFixtureStore as S;
use RoxySocial\UnifiedFixture as U;
use RoxySocial\UnifiedFixtureQueue as G;
$checks = 0; $http = 0;
$assert = static function ($ok, $message) use (&$checks) { $checks++; if (!$ok) throw new RuntimeException($message); echo 'PASS: ' . $message . "\n"; };
$prefix = $wpdb->prefix;
$temp = 'roxy_unified_' . bin2hex(random_bytes(5)) . '_';
$tables = [S::table_name(), G::table(), S::cleanup_table_name()];
$before = hash('sha256', serialize([$wpdb->get_results('SELECT * FROM ' . S::table_name() . ' ORDER BY id', ARRAY_A), G::all()]));
$block = static function ($pre, $args, $url) use (&$http) { $http++; return new WP_Error('fixture_blocked', 'No outbound requests in unified tests.'); };
add_filter('pre_http_request', $block, 1, 3);
$input = static function ($id, $extra = []) {
    $r = S::find($id); $g = U::google_for($id);
    return array_merge(['id'=>$id, 'draft_revision'=>S::draft_revision($r), 'google_id'=>$g['id']??0,'google_revision'=>$g['revision']??0,
        'post_text'=>$r['post_text'],'scheduled_for'=>str_replace(' ','T',substr($r['scheduled_for'],0,16)),
        'send_facebook'=>'1','send_instagram'=>'1','send_google'=>'1','shared_defaults'=>'1','intent'=>'save'], $extra);
};
try {
    foreach ($tables as $table) {
        $name = $temp . substr($table, strlen($prefix));
        $assert($wpdb->query("CREATE TEMPORARY TABLE `$name` LIKE `$table`") !== false, 'Clone temporary table ' . substr($table, strlen($prefix)));
        if ($table === G::table() && !$wpdb->get_var("SHOW COLUMNS FROM `$name` LIKE 'content_mode'")) $wpdb->query("ALTER TABLE `$name` ADD content_mode VARCHAR(16) NOT NULL DEFAULT 'legacy'");
    }
    $wpdb->prefix = $temp;
    remove_action('roxy_social_draft_saved', [RoxySocial\GoogleQueue::class, 'source_saved']);
    add_action('roxy_social_draft_saved', [G::class, 'source_saved']);
    $assert(RoxySocial\Google::ready(), 'Connection ready for fixture approvals, without sending.');
    $id = S::create_manual(['post_text'=>'Unified private fixture', 'scheduled_for'=>'2032-10-30 10:00:00','platform'=>'both','media_type'=>'image','media_url'=>'https://example.com/fixture.jpg']);
    $assert($id > 0, 'Create fixture source.');
    G::from_source($id);
    $assert((bool) U::google_for($id), 'Google copy exists.');
    $assert(U::platform(true,true)==='both' && U::platform(true,false)==='facebook' && U::platform(false,true)==='instagram' && U::platform(false,false)==='none', 'All platform selections map correctly.');
    $r = S::find($id); $g = U::google_for($id);
    U::save($id,$input($id));
    $assert(S::find($id)===$r && U::google_for($id)===$g, 'No-op shared save preserves snapshots.');
    U::save($id,$input($id,['intent'=>'approve']));
    $assert(S::find($id)['status']==='approved' && U::google_for($id)['status']==='approved', 'Single action approves Meta and Google independently.');
    $r = S::find($id); $g = U::google_for($id);
    U::save($id,$input($id,['intent'=>'approve']));
    $assert(S::find($id)===$r && U::google_for($id)===$g, 'Repeated approval is idempotent.');
    $assert(U::matches($r,'approved'), 'Approved filter includes shared row.');
    U::save($id,$input($id,['intent'=>'unapprove']));
    $assert(S::find($id)['status']==='draft' && U::google_for($id)['status']==='draft', 'One action unapproves both selected queues.');
    U::save($id,$input($id,['intent'=>'approve']));
    $stale = $input($id);
    U::save($id,$input($id,['post_text'=>'Edited together','scheduled_for'=>'2032-10-31T10:00']));
    $assert(S::find($id)['post_text']==='Edited together' && U::google_for($id)['post_text']==='Edited together', 'Shared caption updates both drafts.');
    $assert(S::find($id)['scheduled_for']==='2032-10-31 10:00:00' && U::google_for($id)['scheduled_for']==='2032-10-31 10:00:00', 'Shared schedule updates both drafts.');
    $assert(S::find($id)['status']==='draft' && U::google_for($id)['status']==='draft', 'Shared changes invalidate both approvals.');
    $failed = false; try { U::save($id,$stale); } catch (Throwable $e) { $failed = true; }
    $assert($failed && S::find($id)['post_text']==='Edited together', 'Stale source save rejected.');
    $stale = $input($id); $g = U::google_for($id);
    $data = array_intersect_key($g,array_flip(['post_text','photo_url','link_url','topic_type','event_title','event_start','event_end','scheduled_for']));
    $data['post_text']='Google-specific caption';
    G::save((int)$g['id'],(int)$g['revision'],$data);
    $failed = false; try { U::save($id,$stale); } catch (Throwable $e) { $failed = true; }
    $assert($failed, 'Stale Google revision rejects the whole save.');
    U::save($id,$input($id,['post_text'=>'Meta-only edit','customize_google'=>'1']));
    $assert(U::google_for($id)['post_text']==='Google-specific caption', 'Platform-specific Google caption preserved.');
    $assert(U::google_for($id)['content_mode']==='custom', 'Explicit customization is persisted.');
    U::save($id,$input($id,['post_text'=>'Shared without an opt-in checkbox']));
    $assert(U::google_for($id)['post_text']==='Shared without an opt-in checkbox' && U::google_for($id)['content_mode']==='shared', 'Unchecking customization restores shared defaults.');
    U::save($id,$input($id,['media_changed'=>'1','media_type'=>'image','media_url'=>'https://example.com/new.jpg','media_urls'=>'["https://example.com/new.jpg","https://example.com/second.jpg"]']));
    $assert(U::google_for($id)['photo_url']==='https://example.com/new.jpg', 'Shared image selection uses the first carousel image for Google.');
    S::update_draft($id,'AI or media worker update',S::find($id)['scheduled_for'],null,null,S::draft_revision(S::find($id)));
    $assert(U::google_for($id)['post_text']==='AI or media worker update', 'Automatic source saves update shared Google copy.');
    U::save($id,$input($id,['media_changed'=>'1','media_type'=>'video','media_url'=>'https://example.com/trailer.mp4','media_urls'=>'[]']));
    $assert(U::google_for($id)['photo_url']==='https://example.com/new.jpg', 'Video keeps its associated still image for Google, not an MP4 image.');
    $g=U::google_for($id); $data=array_intersect_key($g,array_flip(['post_text','photo_url','link_url','topic_type','event_title','event_start','event_end','scheduled_for']));
    $data['post_text']='Customized Google copy'; G::save((int)$g['id'],(int)$g['revision'],$data);
    S::update_draft($id,'Automatic shared update after customization',S::find($id)['scheduled_for'],null,null,S::draft_revision(S::find($id)));
    $assert(U::google_for($id)['post_text']==='Customized Google copy', 'Automatic updates preserve explicitly customized Google copy.');
    U::save($id,$input($id));
    $snapshot=[S::find($id),U::google_for($id)]; $failed=false;
    try { U::save($id,$input($id,['post_text'=>str_repeat('Long caption ',160)])); } catch (Throwable $e) { $failed=true; }
    $assert($failed && $snapshot===[S::find($id),U::google_for($id)], 'Google-incompatible shared caption rolls back atomically.');
    U::save($id,$input($id,['send_google'=>'','sync_google'=>'']));
    $assert(U::google_for($id)['status']==='cancelled', 'Deselect Google cancels only its queue record.');
    U::save($id,$input($id,['send_facebook'=>'','send_instagram'=>'','intent'=>'approve']));
    $assert(S::find($id)['platform']==='none' && S::find($id)['status']==='draft' && U::google_for($id)['status']==='approved', 'Google-only selection never approves Meta.');
    $assert(!S::update_status($id,'approved',S::draft_revision(S::find($id))) && !S::approve_snapshot(S::find($id)), 'Legacy and automatic approvals reject a Google-only source.');
    $assert(U::matches(S::find($id),'approved'), 'Google-only approval appears in Approved filter.');
    U::save($id,$input($id,['send_instagram'=>'','send_google'=>'','sync_google'=>'','intent'=>'approve']));
    $assert(S::find($id)['platform']==='facebook' && S::find($id)['status']==='approved' && U::google_for($id)['status']==='cancelled', 'Facebook-only approval leaves Google cancelled.');
    $snapshot = [S::find($id),U::google_for($id)];
    $failed = false; try { U::save($id,$input($id,['send_facebook'=>'','send_instagram'=>'','send_google'=>''])); } catch (Throwable $e) { $failed=true; }
    $assert($failed && $snapshot===[S::find($id),U::google_for($id)], 'Empty selection rolls back without changes.');
    $failed = false; try { U::save($id,$input($id,['post_text'=>'Must roll back','scheduled_for'=>'2020-01-01T10:00','intent'=>'approve'])); } catch (Throwable $e) { $failed=true; }
    $assert($failed && $snapshot===[S::find($id),U::google_for($id)], 'Failed Google approval rolls back source edits and Google reopening.');
    $wpdb->update(S::table_name(),['status'=>'needs_review'],['id'=>$id]);
    $failed=false; try { U::save($id,$input($id,['intent'=>'approve'])); } catch (Throwable $e) { $failed=true; }
    $assert($failed, 'Review state requires explicit remote-review confirmation.');
    $wpdb->update(S::table_name(),['facebook_post_id'=>'fixture-remote','status'=>'posted'],['id'=>$id]);
    $assert(!U::editable(S::find($id)), 'Posted receipts lock shared edits.');
    $failed=false; try { U::save($id,$input($id)); } catch (Throwable $e) { $failed=true; }
    $assert($failed, 'Posted source cannot be reapproved or saved.');
    $g=U::google_for($id);
    G::action((int)$g['id'],(int)$g['revision'],'reopen'); $g=U::google_for($id);
    G::action((int)$g['id'],(int)$g['revision'],'approve');
    $assert(U::delete_local($id) && !S::find($id) && U::google_for($id)['status']==='cancelled', 'Local deletion cancels unposted Google approval but retains its audit record.');
    $assert($http===0,'No HTTP publishing or media requests made.');
    echo 'Unified checks passed: ' . $checks . "\n";
} finally {
    $wpdb->query('ROLLBACK'); $wpdb->prefix=$prefix;
    foreach ($tables as $table) $wpdb->query('DROP TEMPORARY TABLE IF EXISTS `' . $temp . substr($table,strlen($prefix)) . '`');
    remove_filter('pre_http_request',$block,1);
    remove_action('roxy_social_draft_saved', [G::class, 'source_saved']);
    add_action('roxy_social_draft_saved', [RoxySocial\GoogleQueue::class, 'source_saved']);
    $assert($before===hash('sha256',serialize([$wpdb->get_results('SELECT * FROM ' . S::table_name() . ' ORDER BY id',ARRAY_A),G::all()])), 'Production Meta and Google records unchanged.');
}
