<?php
// wp eval-file: private unapproved fixtures only; no real social posts are sent.
if (!defined('ABSPATH')) exit;
use RoxySocial\Google;
use RoxySocial\GoogleQueue;
use RoxySocial\Store;
global $wpdb;
$checks = 0; $sources = []; $http = 0; $isolate = null; $fail_insert = null;
$assert = static function ($ok, $message) use (&$checks) { $checks++; if (!$ok) throw new RuntimeException($message); };
$google_for = static function ($source) use ($wpdb) { return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . GoogleQueue::table() . ' WHERE source_id=%d', $source), ARRAY_A); };
$block = static function ($pre, $args, $url) use (&$http) { $http++; return new WP_Error('offline_fixture','External requests blocked for automatic draft tests.'); };
add_filter('pre_http_request',$block,10,3);
try {
    $assert(!Google::ready(), 'Google must remain paused.');
    $enabled = get_option('roxy_social_google_enabled',false);
    $future = wp_date('Y-m-d H:i:s',time()+2*DAY_IN_SECONDS,wp_timezone());
    $manual = Store::create_manual(['platform'=>'both','scheduled_for'=>$future,'post_text'=>'Google automatic fixture manual caption','media_type'=>'image','media_url'=>home_url('/fixture.png')]);
    if ($manual) $sources[] = $manual;
    $assert($manual>0,'Manual source saved.');
    $google = $google_for($manual);
    $assert($google && $google['status']==='draft','Manual save automatically creates an unapproved Google draft.');
    $assert($google['post_text']==='Google automatic fixture manual caption' && $google['photo_url']===home_url('/fixture.png'),'Caption and flyer copied.');
    GoogleQueue::source_saved($manual); GoogleQueue::source_saved($manual);
    $assert((int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.GoogleQueue::table().' WHERE source_id=%d',$manual))===1,'Repeated notifications do not duplicate drafts.');
    $edit = ['post_text'=>'Manager Google-only caption','photo_url'=>home_url('/fixture.png'),'link_url'=>home_url('/showings/'),'topic_type'=>'STANDARD','event_title'=>'','event_start'=>null,'event_end'=>null,'scheduled_for'=>$future];
    $assert(GoogleQueue::save((int)$google['id'],(int)$google['revision'],$edit),'Manager can edit Google independently.');
    GoogleQueue::source_saved($manual);
    $assert($google_for($manual)['post_text']==='Manager Google-only caption','Automatic preparation preserves Google edits.');
    $assert(GoogleQueue::action((int)$google['id'],2,'cancel'),'Google fixture cancelled.');
    GoogleQueue::source_saved($manual);
    $assert($google_for($manual)['status']==='cancelled','Automatic preparation never reopens a cancelled Google copy.');
    $generated = Store::upsert(['post_key'=>'google-auto-fixture-'.wp_generate_uuid4(),'campaign_key'=>'google-auto-fixture','showing_ids'=>'','scheduled_for'=>$future,'post_text'=>'Pending AI placeholder','media_type'=>'image','media_url'=>home_url('/fixture.png')]);
    if ($generated) $sources[] = $generated;
    $assert($generated>0 && !$google_for($generated),'Generated caption waits for AI completion.');
    $assert(Store::save_ai_result(Store::find($generated),'Completed fixture AI caption'),'AI completion saves normally.');
    $assert($google_for($generated)['post_text']==='Completed fixture AI caption','AI completion hook automatically prepares the Google draft.');
    $missed = ['campaign_key'=>'manual','post_key'=>'google-missed-fixture-'.wp_generate_uuid4(),'showing_ids'=>'','platform'=>'both','scheduled_for'=>$future,'status'=>'draft','post_text'=>'Missed hook fixture','media_type'=>'image','media_url'=>home_url('/fixture.png'),'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')];
    $assert($wpdb->insert(Store::table_name(),$missed)===1,'Insert recovery fixture without a hook.');
    $missed_id = (int)$wpdb->insert_id; $sources[] = $missed_id;
    // Keep the reconciliation fixture scoped to its own source; real backfill runs separately.
    $isolate = static function ($sql) use ($missed_id) {
        if (str_contains($sql,'SELECT s.id FROM '.Store::table_name().' s LEFT JOIN '.GoogleQueue::table())) return str_replace('ORDER BY s.scheduled_for,s.id','AND s.id='.(int)$missed_id.' ORDER BY s.scheduled_for,s.id',$sql);
        return $sql;
    };
    add_filter('query',$isolate);
    $result = GoogleQueue::sync_upcoming();
    $assert($result['created']===1 && $result['failed']===0 && $google_for($missed_id),'Reconciliation recovers a missed automatic copy.');
    $assert(GoogleQueue::sync_upcoming()['created']===0,'Repeated reconciliation is idempotent.');
    remove_filter('query',$isolate); $isolate = null;
    $fail_insert = static function ($sql) {
        return str_contains($sql,'INSERT INTO `'.GoogleQueue::table().'`') ? 'SELECT 1 WHERE 0' : $sql;
    };
    add_filter('query',$fail_insert);
    $recovery = Store::create_manual(['platform'=>'both','scheduled_for'=>$future,'post_text'=>'Google insert failure fixture','media_type'=>'image','media_url'=>home_url('/fixture.png')]);
    if ($recovery) $sources[] = $recovery;
    remove_filter('query',$fail_insert); $fail_insert = null;
    $assert($recovery>0 && Store::find($recovery),'Google insert failure does not fail the Meta save or corrupt its returned ID.');
    $assert(!$google_for($recovery),'Failed Google insert created no partial copy.');
    GoogleQueue::source_saved($recovery);
    $assert($google_for($recovery)['status']==='draft','Retry recovers Google copy without changing Meta state.');
    $assert(get_option('roxy_social_google_enabled',false)===$enabled && !Google::ready(),'No preparation or recovery enables Google publishing.');
    $assert($http===0,'Automatic preparation makes no external requests.');
    echo 'Automatic Google WordPress checks passed: '.$checks.PHP_EOL;
} finally {
    if ($isolate) remove_filter('query',$isolate);
    if ($fail_insert) remove_filter('query',$fail_insert);
    foreach ($sources as $source) {
        $wpdb->delete(GoogleQueue::table(),['source_id'=>$source]);
        $wpdb->delete(Store::table_name(),['id'=>$source]);
    }
    remove_filter('pre_http_request',$block,10);
}
