<?php
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/class-roxy-suite-weekly-newsletter.php';

use RoxySuite\WeeklyNewsletter;

class NewsletterSquareSettingsFixture {
    public static function has_square_access_token() { return true; }
    public static function get_all() { return ['square_environment' => 'production']; }
    public static function square_access_token() { return 'square-fixture-token'; }
}
class_alias(NewsletterSquareSettingsFixture::class, 'RoxyGrosses\\Settings');

$now = new DateTimeImmutable('2026-11-12 10:00', new DateTimeZone('America/Los_Angeles'));
$fixtures = [
    1 => ['Family & Friends', '2026-11-12T09:59'],
    2 => ['Family & Friends', '2026-11-13T19:30'],
    3 => ['Family & Friends', '2026-11-14T14:30:00'],
    4 => ['Screening A', '2026-11-14T17:00', 20],
    5 => ['Screening B', '2026-11-15T17:00', 20],
    6 => ['Private screening', '2026-11-16T17:00', 21],
    7 => ['Not this week', '2026-11-19T10:00'],
    8 => ['Malformed', '2026-11-15T25:00'],
    20 => ['Festival'],
    21 => ['Private event'],
];
$mail = [];
$scheduled = [];
function check($ok, $label) { if (!$ok) throw new RuntimeException($label); }
function get_posts($args) {
    if (($args['post_type'] ?? '') === 'shop_order') {
        check($args['meta_key']==='_wc_order_attribution_utm_campaign' && $args['meta_value']==='roxy-weekly-2026-11-15','Exact campaign filter');
        return [1,2,3,4];
    }
    check($args['post_status'] === 'publish' && $args['has_password'] === false, 'Only public showings');
    check($args['meta_query'][0]['value'] === '2026-11-12T10:00', 'Query uses local date');
    return array_map(static fn($id) => (object) ['ID' => $id], range(1, 8));
}
function get_post_meta($id, $key, $single) {
    if ($key==='_roxy_showing_id') return [100=>2,101=>5][$id]??0;
    global $fixtures;
    return $key === '_roxy_start' ? $fixtures[$id][1] : ($key === '_roxy_event_id' ? ($fixtures[$id][2] ?? '') : '');
}
function get_post_type($id) { return 'roxy_st_event'; }
function get_post_status($id) { return $id === 21 ? 'draft' : 'publish'; }
function get_post_field($field, $id) { return ''; }
function get_the_title($id) { return $GLOBALS['fixtures'][$id][0]; }
function wp_strip_all_tags($value) { return strip_tags($value); }
function get_permalink($id) { return 'https://example.test/show/' . $id; }
function get_the_post_thumbnail_url($id, $size) { return $id === 3 ? 'https://example.test/poster.jpg' : false; }
function wp_date($format, $ts, $zone) { return (new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format($format); }
function home_url($path) { return 'https://example.test' . $path; }
function add_query_arg($args,$url) { return $url.'?'.http_build_query($args); }
function esc_html($value) { return htmlspecialchars($value); }
function esc_url($value) { return esc_html($value); }
function current_datetime() { return $GLOBALS['now']; }
function current_time($type) { return $type === 'mysql' ? $GLOBALS['now']->format('Y-m-d H:i:s') : $GLOBALS['now']->getTimestamp(); }
function roxy_suite_module_enabled($module) { return $module === 'show_tickets'; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_single_event($ts, $hook) { $GLOBALS['scheduled'][$hook] = $ts; }
function wp_mail(...$args) { $GLOBALS['mail'][] = $args; return true; }
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function add_option($name,$value,...$args) { if(isset($GLOBALS['options'][$name]))return false; $GLOBALS['options'][$name]=$value;return true; }
function update_option($name, $value, $autoload) { $GLOBALS['options'][$name] = $value; return true; }
function delete_option($name) { unset($GLOBALS['options'][$name]); return true; }
function wp_salt($scheme) { return 'fixture-salt'; }
function wp_json_encode($value) { return json_encode($value); }
function wp_remote_request($url, $args) {
    if (str_contains($url,'contacts/lists?')) return [200,json_encode(['lists'=>array_map(fn($n)=>['name'=>'Roxy Weekly Newsletter Batch '.$n,'id'=>10+$n],range(1,6))])];
    if (str_contains($url,'contacts/folders?')) return [200,'{"folders":[{"id":1}]}'];
    if (isset($GLOBALS['request_handler'])) return ($GLOBALS['request_handler'])($url, $args);
    $GLOBALS['requests'][] = [$url, $args];
    return array_shift($GLOBALS['responses']);
}
function wp_remote_post($url, $args) { return wp_remote_request($url, $args + ['method' => 'POST']); }
function wp_remote_get($url, $args = []) {
    if (isset($GLOBALS['mailchimp_handler'])) return ($GLOBALS['mailchimp_handler'])($url, $args);
    return array_shift($GLOBALS['mailchimp_responses']);
}
function sanitize_email($value) { return filter_var($value, FILTER_SANITIZE_EMAIL); }
function is_email($value) { return (bool) filter_var($value, FILTER_VALIDATE_EMAIL); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $value)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function is_wp_error($value) { return $value instanceof RuntimeException; }
function wp_remote_retrieve_response_code($response) { return $response[0]; }
function wp_remote_retrieve_body($response) { return $response[1] ?? ''; }

$draft = WeeklyNewsletter::build($now);
check(count($draft['groups']) === 2, 'Group repeat dates, exclude private and out-of-range rows');
[$movie, $event] = $draft['groups'];
check($movie['title'] === 'Family & Friends' && count($movie['times']) === 2, 'Two movie showtimes');
check($movie['times'][0]['label'] === 'Fri, Nov 13 at 7:30 pm', 'Local evening showtime');
check($movie['times'][1]['url'] === get_permalink(3) && $movie['poster'] === get_the_post_thumbnail_url(3, 'medium'), 'Distinct ticket URL and shared poster');
check($event['title'] === 'Festival' && count($event['times']) === 2, 'Festival grouped by event');
check($event['times'][0]['url'] === get_permalink(20) && strpos($event['times'][1]['label'], 'Screening B') !== false, 'Festival links and labels');
$html = WeeklyNewsletter::email($draft, false);
check(strpos($html, 'Family &amp; Friends') !== false && strpos($html, 'Tickets &amp; Schedule') !== false, 'Safe HTML and main link');
check(strpos($html, 'Staff test') === false, 'Preview has no test banner');
check(!WeeklyNewsletter::send_test(['groups' => []]) && $mail === [], 'No test with empty schedule');
check(WeeklyNewsletter::send_test($draft) && count($mail) === 1, 'One test message');
check($mail[0][0] === 'newportroxy@gmail.com' && strpos($mail[0][1], '[TEST] ') === 0 && strpos($mail[0][2], 'Staff test') !== false, 'Only fixed inbox with test labels');
WeeklyNewsletter::schedule();
check($scheduled['roxy_weekly_newsletter_draft'] === $now->modify('saturday this week')->setTime(11, 0)->getTimestamp(), 'Saturday draft and queue job uses the configured morning time');

$plan = WeeklyNewsletter::batch_plan($now, 1158);
check(array_column($plan['days'], 'count') === [300, 300, 300, 258, 0, 0] && $plan['overflow'] === 0, 'Split a large audience across six free-plan send days');
check(array_map(static fn($day) => $day['date']->format('D Y-m-d H:i'), $plan['days']) === [
    'Sun 2026-11-15 15:00', 'Mon 2026-11-16 10:00', 'Tue 2026-11-17 10:00', 'Wed 2026-11-18 10:00', 'Thu 2026-11-19 10:00', 'Fri 2026-11-20 10:00',
], 'Sunday afternoon then weekday mornings');
check(array_column(WeeklyNewsletter::batch_plan($now, 1305)['days'], 'count') === [300, 300, 300, 300, 105, 0], 'Merged 1,305-contact audience fits without exceeding 300 per day');
check(WeeklyNewsletter::batch_plan($now, 1801)['overflow'] === 1, 'No overflow beyond the six available days');
check(array_column(WeeklyNewsletter::batch_plan($now, 1)['days'], 'count') === [1, 0, 0, 0, 0, 0], 'Single recipient uses one batch');
check(WeeklyNewsletter::batch_plan(new DateTimeImmutable('2026-11-15 16:00', new DateTimeZone('America/Los_Angeles')), 1)['days'][0]['date']->format('D Y-m-d H:i') === 'Sun 2026-11-22 15:00', 'Missed Sunday slot rolls to the following Sunday');

$requests = [];
$responses = [];
$options = [];
check(WeeklyNewsletter::send_brevo_test($draft) === 'brevo_missing' && $requests === [], 'No request without a credential');
$key = 'xkeysib-fixture-credential-for-test';
$save = new ReflectionMethod(WeeklyNewsletter::class, 'save_brevo_key');
check($save->invoke(null, $key) && strpos(reset($options), $key) === false, 'Credential not stored as plaintext');
$responses = [[201, '{"id":42}'], [204]];
check(WeeklyNewsletter::send_brevo_test($draft) === 'brevo_sent' && count($requests) === 2, 'Creates one draft and sends one test');
[$create, $test] = $requests;
$campaign = json_decode($create[1]['body'], true);
check($create[0] === 'https://api.brevo.com/v3/emailCampaigns' && $create[1]['headers']['api-key'] === $key, 'Brevo campaign API only');
check(!isset($campaign['recipients'], $campaign['scheduledAt']) && !array_key_exists('recipients', $campaign) && !array_key_exists('scheduledAt', $campaign), 'No recipient list or schedule in test draft');
check(strpos($campaign['htmlContent'], '{{ unsubscribe }}') !== false && strpos($campaign['subject'], '[BREVO TEST] ') === 0, 'Test identification and unsubscribe footer');
check($test[0] === 'https://api.brevo.com/v3/emailCampaigns/42/sendTest'
    && json_decode($test[1]['body'], true) === ['emailTo' => ['newportroxy@gmail.com']], 'Test recipient cannot be supplied by the caller');
$requests = [];
$responses = [[403]];
check(WeeklyNewsletter::send_brevo_test($draft) === 'brevo_http_403' && count($requests) === 1, 'Stops after provider rejection');
check(count($mail) === 1, 'Brevo never falls back to Gmail');

// Exercise the automatic audience-to-campaign path without contacting either provider.
$options['roxy_weekly_newsletter_lists'] = [11, 12, 13, 14];
function mailchimp_get_api_key() { return 'fixture-us1'; }
function mailchimp_get_list_id() { return 'list123'; }
$GLOBALS['mailchimp_handler'] = static function ($url) {
    $members = [];
    for ($i = 0; $i < 601; $i++) $members[] = ['email_address' => 'fresh' . $i . '@example.test', 'status' => 'subscribed'];
    $members[] = ['email_address' => 'blocked@example.test', 'status' => 'subscribed'];
    $members[] = ['email_address' => 'listunsub@example.test', 'status' => 'subscribed'];
    $members[] = ['email_address'=>'removed@example.test','status'=>'unsubscribed'];
    return [200, json_encode(['members' => $members])];
};
$GLOBALS['newsletter_request_log'] = [];
$GLOBALS['newsletter_process_id'] = 500;
$GLOBALS['newsletter_campaign_id'] = 700;
$GLOBALS['request_handler'] = static function ($url, $args) {
    $GLOBALS['newsletter_request_log'][] = [$url, $args];
    $method = $args['method'] ?? 'GET';
    if ($url === 'https://connect.squareup.com/v2/customers/search') {
        if (!empty($GLOBALS['square_http'])) return [$GLOBALS['square_http'], '{}'];
        $body = json_decode($args['body'] ?? '{}', true);
        if (!empty($body['cursor'])) return [200, json_encode(['customers' => [
            ['email_address' => 'square@example.test', 'preferences' => ['email_unsubscribed' => false]],
            ['email_address' => 'removed@example.test', 'preferences' => ['email_unsubscribed' => false]],
            ['email_address' => 'optedout@example.test', 'preferences' => ['email_unsubscribed' => true]],
            ['email_address' => 'unknown-consent@example.test'],
        ]])];
        return [200, json_encode(['customers' => [
            ['email_address' => 'fresh0@example.test', 'preferences' => ['email_unsubscribed' => false]],
        ], 'cursor' => 'next-page'])];
    }
    if (strpos($url, '/contacts?limit=1000&offset=') !== false) return [200, '{"contacts":[{"email":"blocked@example.test","emailBlacklisted":true}],"count":1}'];
    if (preg_match('~/contacts/lists/([0-9]+)/contacts[?]limit=500~',$url,$m)) {
        return [200,json_encode(['contacts'=>$GLOBALS['batch'][$m[1]]??($m[1]==11?[['email'=>'listunsub@example.test','listUnsubscribed'=>[11]]]:[])])];
    }
    if (str_contains($url,'/contacts/remove')) {
        check(str_contains($url,'/11/') && json_decode($args['body'],true)===['emails'=>['listunsub@example.test']], 'Remove stale members only');
        return [201,'{}'];
    }
    if (str_ends_with($url,'/contacts/import')) {
        $input=json_decode($args['body'],true);
        $GLOBALS['batch'][$input['listIds'][0]]=$input['jsonBody'];
        return [202, json_encode(['processId' => ++$GLOBALS['newsletter_process_id']])];
    }
    if (preg_match('~/processes/\\d+$~', $url)) return [200, '{"status":"completed"}'];
    if (str_ends_with($url,'/emailCampaigns')) {
        $id=++$GLOBALS['newsletter_campaign_id'];
        $GLOBALS['created'][$id]=json_decode($args['body'],true);
        return [201,json_encode(['id'=>$id])];
    }
    if (preg_match('~/emailCampaigns/([0-9]+)[?]excludeHtmlContent~',$url,$m)) {
        $created=$GLOBALS['created'][$m[1]];
        return [200,json_encode(['status'=>'queued','scheduledAt'=>$created['scheduledAt'],'recipients'=>['lists'=>$created['recipients']['listIds']],'statistics'=>['globalStats'=>['sent'=>0],'linksStats'=>[]]])];
    }
    if (preg_match('~/emailCampaigns/(\\d+)/status$~', $url) && $method === 'PUT') return [204, ''];
    throw new RuntimeException('Unexpected mocked Brevo request: ' . $method . ' ' . $url);
};
$scheduleRun = new ReflectionMethod(WeeklyNewsletter::class, 'schedule_run');
$scheduleRun->invoke(null, $draft);
check(count($options['roxy_weekly_newsletter_runs'][0]['campaigns'] ?? []) === 3, '602 merged eligible contacts produce three campaigns');
$campaignBodies = $importBodies = [];
foreach ($newsletter_request_log as [$url, $args]) {
    if ($url === 'https://api.brevo.com/v3/emailCampaigns') $campaignBodies[] = json_decode($args['body'], true);
    if ($url === 'https://api.brevo.com/v3/contacts/import') $importBodies[] = json_decode($args['body'], true);
}
check(array_map(static fn($body) => count($body['jsonBody']), $importBodies) === [300, 300, 2], 'No daily batch exceeds 300 contacts');
check(array_map(static fn($body) => $body['recipients']['listIds'][0], $campaignBodies) === [11, 12, 13], 'Each campaign targets only its corresponding batch list');
check(array_map(static fn($body) => $body['scheduledAt'], $campaignBodies) === [
    '2026-11-15T23:00:00.000Z', '2026-11-16T18:00:00.000Z', '2026-11-17T18:00:00.000Z',
], 'Campaign batches use Sunday afternoon then weekday mornings in Pacific time');
check(count(array_filter($newsletter_request_log, static fn($entry) => strpos($entry[0], '?excludeHtmlContent') !== false)) === 6, 'Each campaign is verified and its statistics retrieved');
$before=count($newsletter_request_log);
$scheduleRun->invoke(null,array_merge($draft,['created'=>'different']));
check(count($newsletter_request_log)===$before,'Regenerating the same week cannot duplicate sends');
check($importBodies[0]['updateExistingContacts'] === false && !in_array('blocked@example.test', array_column($importBodies[0]['jsonBody'], 'email'), true), 'Blocked contacts are excluded and existing contact records are not overwritten');
check(in_array('square@example.test', array_column($importBodies[2]['jsonBody'], 'email'), true), 'Opted-in Square contacts are merged');
check(!in_array('optedout@example.test', array_column($importBodies[2]['jsonBody'], 'email'), true)
    && !in_array('unknown-consent@example.test', array_column($importBodies[2]['jsonBody'], 'email'), true), 'Square opt-outs and unknown preferences are excluded');
check(count(array_filter(array_merge(...array_map(static fn($body) => array_column($body['jsonBody'], 'email'), $importBodies)), static fn($email) => $email === 'fresh0@example.test')) === 1, 'Square/Mailchimp duplicates only create or schedule one contact');
check(!in_array('listunsub@example.test', array_column($importBodies[0]['jsonBody'], 'email'), true), 'Newsletter-list unsubscribes are excluded');
check(isset($options['roxy_weekly_newsletter_suppressions']['blocked@example.test']), 'Brevo email blocklist is persisted as a cross-run suppression');
check(isset($options['roxy_weekly_newsletter_suppressions']['listunsub@example.test']), 'Brevo list unsubscribes are persisted across list rotation');
$options['roxy_weekly_newsletter_runs'] = [];
$badOptionsBefore = [];
$GLOBALS['request_handler'] = static function ($url, $args) {
    $GLOBALS['newsletter_failure_log'][] = [$url, $args];
    if ($url === 'https://connect.squareup.com/v2/customers/search') return [200, '{"customers":[]}'];
    if (strpos($url, '/contacts?limit=1000&offset=') !== false) return [200, '{"contacts":[],"count":0}'];
    if (preg_match('~/contacts/lists/\\d+/contacts\\?limit=500&offset=~', $url)) return [200, '{"contacts":[{"email":"old@example.test"}]}'];
    if (str_contains($url,'/contacts/remove')) return [403,'{}'];
    if (strpos($url, '/processes/601') !== false) return [200, '{"status":"failed"}'];
    throw new RuntimeException('Unexpected request after failed list cleanup: ' . $url);
};
$GLOBALS['mailchimp_handler'] = static function ($url) {
    return [200, json_encode(['members' => [['email_address' => 'fresh@example.test', 'status' => 'subscribed']]])];
};
// A new content revision forces a rerun, which must stop when provider list cleanup fails.
$draft['range'] .= ' changed';
$scheduleRun->invoke(null, $draft);
check($options['roxy_weekly_newsletter_runs'] === $badOptionsBefore, 'Failed provider cleanup creates no send campaign');
check(($options['roxy_weekly_newsletter_last_error'] ?? '') === 'batch_1_remove_brevo_http_403', 'Failed audience preparation is surfaced for review');
$options['roxy_weekly_newsletter_runs'] = [];
$GLOBALS['newsletter_failure_log'] = [];
$GLOBALS['square_http'] = 403;
$GLOBALS['request_handler'] = static function ($url, $args) {
    $GLOBALS['newsletter_failure_log'][] = [$url, $args];
    if ($url === 'https://connect.squareup.com/v2/customers/search') return [403, '{}'];
    throw new RuntimeException('Brevo must not be contacted after Square denies customer access.');
};
$scheduleRun->invoke(null, $draft);
check(($options['roxy_weekly_newsletter_last_error'] ?? '') === 'square_customer_permission', 'Square customer permission failure is surfaced');
check(count(array_filter($newsletter_failure_log, static fn($entry) => strpos($entry[0], 'emailCampaigns') !== false)) === 0, 'No campaign is created when either audience source is incomplete');
$report = new ReflectionMethod(WeeklyNewsletter::class, 'report');
$run = ['sizes'=>[300,76], 'campaigns'=>[1,2], 'stats'=>[
    ['id'=>1,'status'=>'queued','statistics'=>['sent'=>0,'delivered'=>0]],
    ['id'=>2,'status'=>'queued','statistics'=>['sent'=>0,'delivered'=>0]],
]];
$summary = $report->invoke(null,$run);
check($summary['size']===376 && !$summary['statistics'] && $summary['status']==='Queued','No false zeros before sending');
$run['stats'][0]=['id'=>1,'status'=>'sent','statistics'=>['sent'=>300,'delivered'=>290,'uniqueViews'=>145,'uniqueClicks'=>18,'softBounces'=>7,'hardBounces'=>3,'unsubscriptions'=>1]];
$summary=$report->invoke(null,$run);
check($summary['done']===1 && $summary['statistics']['sent']===300 && $summary['status']==='In progress','Exclude queued batches from partial totals');
$run['stats'][1]=['id'=>2,'status'=>'sent','statistics'=>['sent'=>76,'delivered'=>70,'uniqueViews'=>35,'uniqueClicks'=>0,'softBounces'=>5,'hardBounces'=>1,'unsubscriptions'=>2]];
$summary=$report->invoke(null,$run);
function number_format_i18n($n,$places=0) {return number_format($n,$places);}
ob_start();
(new ReflectionMethod(WeeklyNewsletter::class,'report_cells'))->invoke(null,$summary);
$cells=ob_get_clean();
check($summary['status']==='Sent' && str_contains($cells,'180 <small>(50.0%)') && str_contains($cells,'18 <small>(5.0%)') && str_contains($cells,'<td>16</td><td>4</td><td>12</td><td>3</td>'),'Weekly counts, delivery-weighted rates and bounces');
$options['roxy_weekly_newsletter_runs']=[$run];
$GLOBALS['request_handler']=static fn()=>[503,'{}'];
WeeklyNewsletter::refresh_campaign_stats();
$summary=$report->invoke(null,$options['roxy_weekly_newsletter_runs'][0]);
check($summary['status']==='Sent (stale)' && $summary['statistics']['delivered']===360,'Preserve cached totals on provider failure');
$history = array_fill(0, 13, $run);
$history[0]['refreshed_at'] = 1000;
$options['roxy_weekly_newsletter_runs'] = $history;
$GLOBALS['report_calls'] = 0;
$GLOBALS['request_handler'] = static function () {
    $GLOBALS['report_calls']++;
    return [200, '{"status":"sent","statistics":{"globalStats":{"delivered":76}}}'];
};
WeeklyNewsletter::refresh_campaign_stats();
$saved = $options['roxy_weekly_newsletter_runs'];
check(count($saved) === 13 && $saved[0] === $history[0], 'Older results remain intact');
check($report_calls === 24 && !empty($saved[12]['refreshed_at']), 'Only twelve recent weeks refresh');
function wp_timezone() {return new DateTimeZone('America/Los_Angeles');}
function esc_attr($value){return htmlspecialchars($value,ENT_QUOTES);}
$trend = new ReflectionMethod(WeeklyNewsletter::class,'trend_data');
$run['week']='2026-12-13';
$queued=['week'=>'2027-01-03','campaigns'=>[8],'sizes'=>[180],'stats'=>[['id'=>8,'status'=>'queued','statistics'=>['sent'=>0]]]];
$zero=$run;
$zero['week']='2026-12-20';
$zero['stats'][0]['statistics']['uniqueClicks']=0;
$points=$trend->invoke(null,[$run,$zero,$queued]);
check(count($points)===4 && !isset($points[2]['subscribers']), 'Preserve skipped week');
check($points[0]['subscribers']===376 && round($points[0]['delivery'],1)===95.7 && $points[0]['opens']==50 && $points[0]['clicks']==5, 'Weekly chart denominators');
check($points[1]['clicks']==0 && $points[3]['subscribers']===180 && $points[3]['clicks']===null && $points[3]['delivery']===null,'Zero vs queued');
ob_start();
(new ReflectionMethod(WeeklyNewsletter::class,'render_trends'))->invoke(null,[$run,$zero,$queued]);
$charts=ob_get_clean();
check(substr_count($charts,'<figure')===4 && str_contains($charts,'-5.0 pp') && str_contains($charts,'0.0%'),'Four trend charts with percentage point changes');
[$tagged,$titles]=(new ReflectionMethod(WeeklyNewsletter::class,'issue'))->invoke(null,$draft,'2026-11-15');
check($titles['title1']['ids']===[2,3] && $titles['title2']['ids']===[4,5], 'Movie and event showing groups');
check(str_contains($tagged['schedule_url'],'utm_content=schedule') && str_contains($tagged['groups'][0]['url'],'utm_campaign=roxy-weekly-2026-11-15'),'Weekly campaign markers');
$links=[$tagged['groups'][0]['url']=>['nbClick'=>3],$tagged['groups'][0]['times'][1]['url']=>['nbClick'=>2],$tagged['schedule_url']=>['nbClick'=>1]];
$batch=['links'=>$links,'statistics'=>['sent'=>100]];
$counts=(new ReflectionMethod(WeeklyNewsletter::class,'title_clicks'))->invoke(null,['titles'=>$titles,'stats'=>[$batch,$batch]]);
check($counts===['title1'=>10,'title2'=>0,'schedule'=>2],'Count clicks across links and batches');
$sales=[];
$credit=new ReflectionMethod(WeeklyNewsletter::class,'credit_order');
$credit->invokeArgs(null,[&$sales,$titles,'title1',[[2,2,2000],[3,1,800],[4,3,3600],[2,0,0],[2,1,0]]]);
check($sales===['title1'=>['orders'=>1,'tickets'=>3,'cents'=>2800]],'Only count paid matching lines once per order');
define('ROXY_ST_META_SHOWING_ID','_roxy_showing_id');
class NewsletterOrderUtil {
    public static bool $hpos=false;
    public static function custom_orders_table_usage_is_enabled(){return self::$hpos;}
}
class_alias(NewsletterOrderUtil::class,'Automattic\WooCommerce\Utilities\OrderUtil');
function wc_get_is_paid_statuses(){return ['processing','completed'];}
function wc_get_orders($args){
    check($args['meta_query'][0]['value']==='roxy-weekly-2026-11-15','HPOS campaign query');
    return [1,2,3,4];
}
class NewsletterLine {
    function __construct(private int $id) {}
    function get_id(){return $this->id;}
    function get_product_id(){return $this->id;}
    function get_quantity(){return 3;}
    function get_total(){return 36;}
}
function wc_get_order($id) {
    return new class($id) {
        function __construct(private int $id) {}
        function is_paid(){return $this->id!==2;}
        function get_meta($field){
            return ['_wc_order_attribution_utm_campaign'=>'roxy-weekly-2026-11-15',
                '_wc_order_attribution_utm_source'=>$this->id===3?'google':'brevo',
                '_wc_order_attribution_utm_medium'=>'email',
                '_wc_order_attribution_utm_content'=>$this->id===4?'schedule':'title1'][$field];
        }
        function get_items(){return [new NewsletterLine(100),new NewsletterLine(101),new NewsletterLine(102)];}
        function get_qty_refunded_for_item($line){return $line===100?-1:0;}
        function get_total_refunded_for_item($line){return $line===100?12:0;}
    };
}
foreach ([false,true] as $hpos) {
    NewsletterOrderUtil::$hpos=$hpos;
    $saleReport=(new ReflectionMethod(WeeklyNewsletter::class,'ticket_sales'))->invoke(null,['week'=>'2026-11-15','titles'=>$titles]);
    check($saleReport===['title1'=>['orders'=>1,'tickets'=>2,'cents'=>2400],'schedule'=>['orders'=>1,'tickets'=>5,'cents'=>6000]],'Exclude other channels, unpaid orders and non-tickets; deduct refunds');
}
echo "Weekly newsletter regression passed.\n";
