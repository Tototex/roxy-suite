<?php
define('ABSPATH', __DIR__ . '/');
eval('namespace RoxySocial; class Store { public static function find($id) { return $id === 205 ? ["id" => $id] : null; } }');
function home_url() { return 'https://newportroxy.com'; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function add_query_arg($args, $url) {
    $parts = parse_url($url); $query = []; parse_str($parts['query'] ?? '', $query);
    $query = array_merge($query, $args);
    return $parts['scheme'] . '://' . $parts['host'] . ($parts['path'] ?? '') . '?' . http_build_query($query) . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}
require dirname(__DIR__) . '/includes/modules/social-publisher/includes/class-roxy-social-tracking.php';
require dirname(__DIR__) . '/includes/modules/social-publisher/includes/class-roxy-social-insights.php';
$checks = 0;
function verify($value, $label) { $GLOBALS['checks']++; if (!$value) throw new RuntimeException($label); echo "PASS: $label\n"; }
foreach (['facebook','instagram','google'] as $platform) {
    $url = RoxySocial\Tracking::url('https://newportroxy.com/tickets/?a=1#schedule', $platform, 205);
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    verify($query['a'] === '1' && $query['utm_source'] === $platform && $query['utm_content'] === 'roxy_post_205' && str_ends_with($url, '#schedule'), "$platform tracking preserves query and fragment");
    verify(RoxySocial\Tracking::url($url, $platform, 205) === $url, "$platform tracking is idempotent");
}
verify(RoxySocial\Tracking::url('https://external.example/tickets/', 'facebook', 1) === 'https://external.example/tickets/', 'External links unchanged');
verify(RoxySocial\Tracking::url('https://newportroxy.com.evil.example/tickets/', 'facebook', 1) === 'https://newportroxy.com.evil.example/tickets/', 'Host prefix cannot match');
verify(RoxySocial\Tracking::url('https://newportroxy.com/tickets/', 'facebook', 0) === 'https://newportroxy.com/tickets/', 'No invalid source IDs');
$caption = 'Tickets: https://newportroxy.com/tickets/. Trailer: https://youtube.com/watch?v=test';
$copy = RoxySocial\Tracking::caption($caption, 'facebook', 1);
verify(str_contains($copy, 'roxy_post_1.') && str_ends_with($copy, 'https://youtube.com/watch?v=test'), 'Caption punctuation and external links preserved');
$row = ['status'=>'approved','scheduled_for'=>'2026-10-29 10:00:00','media_url'=>'video.mp4'];
verify(RoxySocial\Insights::warnings($row, '2026-10-29 10:10:00') === [], 'Grace period not overdue');
verify(in_array('Overdue by more than 15 minutes', RoxySocial\Insights::warnings($row, '2026-10-29 10:16:00')), 'Overdue flagged');
$row['status']='draft'; $row['media_url']='';
verify(in_array('Missing media', RoxySocial\Insights::warnings($row, '2026-10-29 10:16:00')), 'Missing media flagged');
$row['status']='posted'; $row['platform']='instagram'; $row['instagram_media_id']='123';
verify(RoxySocial\Insights::warnings($row, '2026-10-29 10:16:00') === [], 'Unselected platforms not flagged');
unset($row['instagram_media_id']);
verify(in_array('Instagram receipt missing', RoxySocial\Insights::warnings($row, '2026-10-29 10:16:00')), 'Missing selected receipt flagged');
class OrderFixture {
    public $meta = [];
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
}
$order = new OrderFixture();
$order->meta = ['_wc_order_attribution_utm_source'=>'facebook','_wc_order_attribution_utm_campaign'=>'roxy-publisher','_wc_order_attribution_utm_content'=>'roxy_post_205'];
RoxySocial\Tracking::order_source($order);
verify($order->meta['_roxy_social_post_id'] === 205 && $order->meta['_roxy_social_source'] === 'facebook', 'Checkout source and post preserved');
$order = new OrderFixture();
$order->meta = ['_wc_order_attribution_utm_source'=>'facebook','_wc_order_attribution_utm_campaign'=>'roxy-publisher','_wc_order_attribution_utm_content'=>'roxy_post_999'];
RoxySocial\Tracking::order_source($order);
verify(!isset($order->meta['_roxy_social_post_id']), 'Nonexistent posts not attributed');
verify(!str_contains(file_get_contents(dirname(__DIR__) . '/includes/modules/social-publisher/includes/class-roxy-social-insights.php'), "'POST'"), 'Health checks never POST to provider');
echo "Checks passed: $checks\n";
