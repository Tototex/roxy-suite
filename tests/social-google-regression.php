<?php
// Offline Google client/queue checks. All HTTP and database operations are fixtures.
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
$options = []; $transients = []; $responses = []; $calls = []; $checks = 0;
function get_option($key, $default = '') { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; return true; }
function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient($key, $value, $expiry) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function wp_salt($key) { return 'google-offline-test-only'; }
function wp_timezone() { return new DateTimeZone('America/Los_Angeles'); }
function current_time($format) { return '2026-10-27 09:00:00'; }
function wp_date($format, $time, $timezone) { return (new DateTimeImmutable('@' . $time))->setTimezone($timezone)->format($format); }
function wp_parse_url($url, $part = -1) { return parse_url($url, $part); }
function wp_http_validate_url($url) { $host = parse_url($url, PHP_URL_HOST); return $host && !in_array($host, ['localhost','127.0.0.1','10.0.0.1','169.254.169.254'], true) ? $url : false; }
function wp_json_encode($value) { return json_encode($value); }
function esc_url_raw($url) { return $url; }
function add_query_arg($key, $value = null, $url = null) {
    if (is_array($key)) return $value . (str_contains($value, '?') ? '&' : '?') . http_build_query($key);
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query([$key => $value]);
}
function admin_url($url) { return 'https://newportroxy.com/wp-admin/' . $url; }
function wp_generate_uuid4() { return 'fixture-worker-' . bin2hex(random_bytes(8)); }
class WP_Error {}
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
function wp_remote_retrieve_response_code($response) { return $response['code'] ?? 0; }
function fixture_http($url, $args) {
    $GLOBALS['calls'][] = [$url, $args];
    if (!$GLOBALS['responses']) throw new RuntimeException('Unexpected fixture HTTP request.');
    return array_shift($GLOBALS['responses']);
}
function wp_remote_post($url, $args) { return fixture_http($url, $args); }
function wp_remote_request($url, $args) { return fixture_http($url, $args); }
class GoogleFixtureDB {
    public $prefix = 'wp_';
    public $rows = [];
    public $fail_finish = false;
    public function prepare($sql, ...$args) {
        foreach ($args as $arg) $sql = preg_replace('/%[sd]/', is_int($arg) ? (string) $arg : "'" . str_replace("'", "''", $arg) . "'", $sql, 1);
        return $sql;
    }
    public function query($sql) {
        if (str_contains($sql, "SET status='publishing'")) {
            preg_match('/WHERE id=(\d+)/', $sql, $id); preg_match("/worker_token='([^']+)'/", $sql, $token);
            $row = $this->rows[(int) $id[1]] ?? null;
            if (!$row || $row['status'] !== 'approved' || $row['remote_name'] !== '' || $row['scheduled_for'] > current_time('mysql')) return 0;
            $this->rows[$id[1]]['status'] = 'publishing'; $this->rows[$id[1]]['worker_token'] = $token[1]; $this->rows[$id[1]]['revision']++;
            return 1;
        }
        if (str_contains($sql, "WHERE status='publishing'")) {
            foreach ($this->rows as &$row) if ($row['status'] === 'publishing') { $row['status'] = 'needs_review'; $row['revision']++; }
        }
        return 0;
    }
    public function get_row($sql, $mode) { preg_match('/WHERE id=(\d+)/', $sql, $id); return $this->rows[(int) $id[1]] ?? null; }
    public function get_col($sql) { return []; }
    public function get_results($sql, $mode) { return []; }
    public function update($table, $data, $where) {
        $id = $where['id']; $row = $this->rows[$id] ?? null;
        if (!$row) return 0;
        foreach ($where as $key => $value) if (($row[$key] ?? null) !== $value) return 0;
        if ($this->fail_finish && isset($where['worker_token'])) return false;
        $this->rows[$id] = array_merge($row, $data); return 1;
    }
}
$wpdb = new GoogleFixtureDB();
require __DIR__ . '/../includes/modules/social-publisher/includes/class-roxy-social-secrets.php';
require __DIR__ . '/../includes/modules/social-publisher/includes/class-roxy-social-google.php';
require __DIR__ . '/../includes/modules/social-publisher/includes/class-roxy-social-google-queue.php';
use RoxySocial\Google;
use RoxySocial\GoogleQueue;
function check($condition, $message) { $GLOBALS['checks']++; if (!$condition) throw new RuntimeException($message); }
function rejects(callable $work, $message) { try { $work(); } catch (RuntimeException $error) { check(true, $message); return; } check(false, $message); }
function response($code, $data) { return ['code' => $code, 'body' => json_encode($data)]; }
function row($id = 1) {
    return ['id' => $id, 'revision' => 1, 'post_text' => 'See you at the Roxy!', 'photo_url' => 'https://newportroxy.com/uploads/flyer.png',
        'link_url' => 'https://newportroxy.com/showings/', 'topic_type' => 'EVENT', 'event_title' => 'Halloween Marathon',
        'event_start' => '2026-10-31 12:10:00', 'event_end' => '2026-10-31 16:40:00', 'scheduled_for' => '2026-10-27 08:00:00',
        'target_parent' => 'accounts/123/locations/456', 'remote_name' => '', 'remote_state' => '', 'status' => 'approved', 'worker_token' => null];
}
check(!Google::ready(), 'Default must be paused.');
$source = ['status'=>'draft','campaign_key'=>'movie','ai_status'=>'pending','post_text'=>'Waiting for AI'];
check(!GoogleQueue::eligible_source($source), 'Do not copy the unfinished AI placeholder.');
check(GoogleQueue::eligible_source(array_merge($source,['ai_status'=>'ready'])), 'Completed AI caption is eligible.');
check(GoogleQueue::eligible_source(array_merge($source,['campaign_key'=>'manual'])), 'Manual caption does not wait for AI.');
check(!GoogleQueue::eligible_source(array_merge($source,['campaign_key'=>'manual','post_text'=>'  '])), 'Blank manual caption is not copied.');
foreach (['posted','publishing','removed','cancelled'] as $status) check(!GoogleQueue::eligible_source(array_merge($source,['status'=>$status,'ai_status'=>'ready'])), 'Terminal or busy source is not auto-prepared.');
GoogleQueue::source_saved(999);
check(true, 'An unavailable Google schema does not interrupt source saves.');
$r = row(); $payload = Google::payload($r);
check($payload['topicType'] === 'EVENT', 'Event payload.');
check($payload['event']['schedule']['startTime']['hours'] === 12, 'Local event hours must not shift to UTC.');
check($payload['event']['schedule']['endTime']['minutes'] === 40, 'Event end minutes.');
check($payload['media'][0]['mediaFormat'] === 'PHOTO', 'Flyers use photos.');
check($payload['callToAction']['url'] === $r['link_url'], 'Ticket link retained.');
$standard = $r; $standard['topic_type'] = 'STANDARD';
check(!isset(Google::payload($standard)['event']), 'Update omits event dates.');
check(Google::date('2026-02-30T10:00') === null, 'Invalid dates rejected.');
check(Google::date('2026-10-31T12:10')->format('H:i') === '12:10', 'Browser datetime parsed.');
foreach (['http://newportroxy.com/flyer.png','https://localhost/flyer.png','https://127.0.0.1/flyer.png','https://user:pass@newportroxy.com/flyer.png','https://newportroxy.com/flyer.mov','https://newportroxy.com/flyer.mp4'] as $url) {
    $bad = $r; $bad['photo_url'] = $url; rejects(fn() => Google::payload($bad), 'Unsafe or video photo rejected.');
}
$bad = $r; $bad['post_text'] = str_repeat('x',1501); rejects(fn() => Google::payload($bad), 'Overlong caption rejected.');
$bad = $r; $bad['event_end'] = $bad['event_start']; rejects(fn() => Google::payload($bad), 'Zero length event rejected.');
$bad = $r; $bad['event_title'] = str_repeat('x',59); rejects(fn() => Google::payload($bad), 'Overlong title rejected.');
check(!Google::valid_parent('accounts/1/locations/2/../../evil'), 'Unsafe parent rejected.');
check(!Google::valid_name('accounts/999/locations/456/localPosts/abc', $r['target_parent']), 'Wrong receipt target rejected.');
$live = ['name' => $r['target_parent'] . '/localPosts/abc_123', 'state' => 'LIVE', 'searchUrl' => 'https://www.google.com/search?q=Roxy'];
check(GoogleQueue::receipt($live, $r['target_parent'])['status'] === 'posted', 'LIVE is posted.');
check(GoogleQueue::receipt(array_merge($live, ['state'=>'PROCESSING']), $r['target_parent'])['status'] === 'processing', 'Processing is not live.');
check(GoogleQueue::receipt(array_merge($live, ['state'=>'REJECTED']), $r['target_parent'])['status'] === 'rejected', 'Rejection is visible.');
check(GoogleQueue::receipt([], $r['target_parent'])['status'] === 'needs_review', 'Missing receipt never retries automatically.');
Google::save_secret('refresh_token','refresh-fixture'); Google::save_secret('client_secret','client-fixture');
check(Google::option('refresh_token') !== 'refresh-fixture', 'Refresh token encrypted.');
check(Google::secret('refresh_token') === 'refresh-fixture', 'Encrypted credential readable.');
update_option('roxy_social_google_client_id','test.apps.googleusercontent.com');
update_option('roxy_social_google_enabled',true); update_option('roxy_social_google_parent',$r['target_parent']);
check(!Google::ready(), 'Unverified target blocked.');
update_option('roxy_social_google_verified_parent',$r['target_parent']);
check(Google::ready(), 'Verified enabled connection ready.');
$responses = [response(200,['access_token'=>'access-fixture','expires_in'=>3600]),response(200,$live)];
$wpdb->rows[1] = $r;
check(GoogleQueue::publish(1), 'Publish finishes.');
check($wpdb->rows[1]['status'] === 'posted', 'Posted state saved.');
check($wpdb->rows[1]['remote_name'] === $live['name'], 'Remote identity persisted.');
check(count($calls) === 2, 'One refresh and one create only.');
check($calls[1][1]['headers']['Authorization'] === 'Bearer access-fixture', 'Bearer header used.');
check(!str_contains($calls[1][0],'access-fixture'), 'Token never in URL.');
check(!GoogleQueue::publish(1) && count($calls) === 2, 'Second worker cannot duplicate.');
check($transients['roxy_social_google_access'] !== 'access-fixture', 'Cached access token encrypted.');
$responses = [new WP_Error()]; $wpdb->rows[2] = row(2);
check(GoogleQueue::publish(2), 'Timeout result persisted.');
check($wpdb->rows[2]['status'] === 'needs_review', 'Timeout requires remote review.');
check(!GoogleQueue::publish(2), 'Timeout cannot resend.');
$responses = [response(503,[])]; $wpdb->rows[3] = row(3); GoogleQueue::publish(3);
check($wpdb->rows[3]['status'] === 'needs_review', 'Server error ambiguous.');
$responses = [response(403,[])]; $wpdb->rows[4] = row(4); GoogleQueue::publish(4);
check($wpdb->rows[4]['status'] === 'failed', 'Definitive permission rejection is failed.');
check(str_contains($wpdb->rows[4]['last_error'],'approval'), 'Access error actionable.');
$responses = [response(200,[])]; $wpdb->rows[5] = row(5); GoogleQueue::publish(5);
check($wpdb->rows[5]['status'] === 'needs_review', 'Malformed success protected.');
$responses = [response(200,array_merge($live,['state'=>'PROCESSING']))]; $wpdb->rows[6] = row(6); GoogleQueue::publish(6);
check($wpdb->rows[6]['status'] === 'processing', 'Created processing saved.');
$responses = [response(200,$live)]; GoogleQueue::check_remote($wpdb->rows[6]);
check($wpdb->rows[6]['status'] === 'posted', 'GET advances to live without another create.');
check(end($calls)[1]['method'] === 'GET', 'Status check is read only.');
$wpdb->rows[7] = row(7); $wpdb->rows[7]['target_parent'] = 'accounts/9/locations/9'; $before = count($calls); GoogleQueue::publish(7);
check($wpdb->rows[7]['status'] === 'failed' && count($calls) === $before, 'Changed destination cannot silently retarget.');
$wpdb->rows[8] = row(8); $wpdb->rows[8]['event_end'] = '2026-10-26 18:00:00'; $wpdb->rows[8]['event_start'] = '2026-10-26 12:00:00'; GoogleQueue::publish(8);
check($wpdb->rows[8]['status'] === 'failed' && count($calls) === $before, 'Ended event not sent.');
$wpdb->rows[9] = row(9); $wpdb->rows[9]['scheduled_for'] = '2026-10-28 10:00:00';
check(!GoogleQueue::publish(9), 'Future schedule not sent early.');
$wpdb->rows[10] = row(10); $wpdb->fail_finish = true; $responses = [response(200,$live)];
check(!GoogleQueue::publish(10), 'Lost receipt persistence reported.');
check($wpdb->rows[10]['status'] === 'publishing', 'Lost receipt cannot become retryable.');
$wpdb->fail_finish = false; GoogleQueue::due();
check($wpdb->rows[10]['status'] === 'needs_review', 'Interrupted write quarantined.');
$draft = row(11); $draft['status'] = 'draft'; $draft['scheduled_for'] = '2026-10-28 10:00:00'; $wpdb->rows[11] = $draft;
check(GoogleQueue::action(11,1,'approve'), 'Approve valid future draft.');
check(!GoogleQueue::action(11,1,'unapprove'), 'Stale revision rejected.');
check(GoogleQueue::action(11,2,'unapprove'), 'Unapprove current revision.');
check(GoogleQueue::save(11,3,array_intersect_key($draft,array_flip(['post_text','photo_url','link_url','topic_type','event_title','event_start','event_end','scheduled_for']))), 'Save resets approval.');
check($wpdb->rows[11]['status'] === 'draft' && $wpdb->rows[11]['target_parent'] === '', 'Edited draft requires reapproval.');
check(GoogleQueue::action(11,4,'cancel'), 'Unsent draft can be cancelled.');
check(GoogleQueue::action(11,5,'reopen'), 'Cancelled draft can be reopened.');
$responses = [response(204,[])]; check(GoogleQueue::remove($wpdb->rows[1]), 'Remove recorded Google post.');
check($wpdb->rows[1]['status'] === 'removed' && $wpdb->rows[1]['remote_name'] !== '', 'Removal keeps receipt for audit.');
$responses = [response(404,[])]; GoogleQueue::check_remote($wpdb->rows[6]);
check($wpdb->rows[6]['status'] === 'removed', 'Missing remote post marked removed.');
update_option('roxy_social_google_enabled',false); $wpdb->rows[12] = row(12); $before = count($calls);
check(!GoogleQueue::publish(12) && count($calls) === $before, 'Paused queue sends nothing.');
rejects(fn()=>GoogleQueue::action(11,6,'approve'),'Cannot approve while paused.');
check(GoogleQueue::action(2,2,'review_absent'), 'Explicit remote review can restore draft without sending.');
$responses = [response(200,['accounts'=>[['name'=>'accounts/123']],'nextPageToken'=>'next']),response(200,['accounts'=>[]]),response(200,['locations'=>[['name'=>'locations/456','title'=>'Roxy']]])];
$locations = Google::discover();
check(isset($locations['accounts/123/locations/456']), 'Discovery combines v1 location with account.');
check(str_contains($calls[count($calls)-2][0],'pageToken=next'), 'Discovery follows pagination.');
$responses = [response(200,['access_token'=>'a','refresh_token'=>'b','scope'=>Google::SCOPE])];
Google::exchange_code('fixture-code');
check(!Google::ready() && Google::secret('refresh_token') === 'b', 'Reconnect pauses and invalidates verification.');
check(!get_transient('roxy_social_google_access'), 'Reconnect invalidates cached token.');
check(!$responses, 'All expected fixture responses consumed.');
echo 'Google regression checks passed: ' . $checks . PHP_EOL;
