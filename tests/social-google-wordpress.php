<?php
// Run with wp eval-file. Creates and deletes only its own unapproved Google fixture.
if (!defined('ABSPATH')) exit;
use RoxySocial\Google;
use RoxySocial\GoogleQueue;
global $wpdb;
$checks = 0; $id = 0; $http = 0;
$assert = static function ($condition, $message) use (&$checks) { $checks++; if (!$condition) throw new RuntimeException($message); };
$block = static function ($pre, $args, $url) use (&$http) {
    if (str_contains($url, 'googleapis.com')) { $http++; return new WP_Error('fixture_blocked','External Google requests disabled during database tests.'); }
    return $pre;
};
add_filter('pre_http_request', $block, 10, 3);
try {
    $assert(!Google::ready(), 'Run this pre-approval database test only while Google is paused.');
    $assert(GoogleQueue::install(), 'Google schema verified.');
    $now = current_time('mysql');
    $data = ['post_text'=>'Roxy Google database fixture - never approved', 'photo_url'=>home_url('/fixture.png'), 'link_url'=>home_url('/showings/'),
        'topic_type'=>'STANDARD', 'event_title'=>'', 'event_start'=>null, 'event_end'=>null,
        'scheduled_for'=>wp_date('Y-m-d H:i:s',time()+DAY_IN_SECONDS,wp_timezone()), 'created_at'=>$now,'updated_at'=>$now];
    $assert($wpdb->insert(GoogleQueue::table(),$data) === 1, 'Insert private fixture.');
    $id = (int) $wpdb->insert_id;
    $row = GoogleQueue::get($id);
    $assert($row && $row['status']==='draft' && (int)$row['revision']===1, 'Database defaults verified.');
    $assert(GoogleQueue::save($id,1,$data), 'Save current draft.');
    $assert(!GoogleQueue::save($id,1,$data), 'Stale save blocked.');
    $assert(!GoogleQueue::publish($id), 'Paused draft cannot publish.');
    $blocked = false;
    try { GoogleQueue::action($id,2,'approve'); } catch (RuntimeException $error) { $blocked = true; }
    $assert($blocked, 'Approval blocked until connection ready.');
    $assert(GoogleQueue::action($id,2,'cancel'), 'Cancel fixture.');
    $assert(GoogleQueue::get($id)['status']==='cancelled','Cancelled status persisted.');
    $assert($http===0,'No Google HTTP requests sent.');
    echo 'Google WordPress checks passed: ' . $checks . PHP_EOL;
} finally {
    if ($id) $wpdb->delete(GoogleQueue::table(),['id'=>$id]);
    remove_filter('pre_http_request',$block,10);
}
