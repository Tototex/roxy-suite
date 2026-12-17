<?php
// Read-only rendering and an unsaved checkout fixture; no public posts or orders.
if (!defined('ABSPATH')) exit;
global $wpdb;
$root = $args[0] ?? dirname(__DIR__);
$base = $root . '/includes/modules/social-publisher/includes/';
if (!class_exists('RoxySocial\\Insights')) require $base . 'class-roxy-social-insights.php';
if (!class_exists('RoxySocial\\Tracking')) require $base . 'class-roxy-social-tracking.php';
$snapshot = static function () use ($wpdb) {
    return hash('sha256', serialize([$wpdb->get_results('SELECT * FROM ' . RoxySocial\Store::table_name() . ' ORDER BY id', ARRAY_A),
        RoxySocial\GoogleQueue::all(), get_option('roxy_social_google_enabled'), get_option('roxy_social_auto_approve')]));
};
$before = $snapshot();
$checks = 0;
$assert = static function ($ok, $label) use (&$checks) { $checks++; if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; };
foreach (['render_calendar' => 'Showing Coverage', 'render_health' => 'Publishing Health'] as $method => $expected) {
    $_GET = ['month' => '2026-10'];
    ob_start(); RoxySocial\Insights::$method(); $html = ob_get_clean();
    $assert(str_contains($html, $expected), $method . ' renders');
    $assert(!str_contains($html, 'access_token'), 'No credentials in ' . $method);
}
$source = null;
foreach (RoxySocial\Store::all_recent() as $row) if ($row['status'] === 'approved') { $source = $row; break; }
$assert((bool) $source, 'Approved source available for unsaved order fixture');
$order = new WC_Order();
foreach (['utm_source'=>'facebook','utm_campaign'=>'roxy-publisher','utm_content'=>'roxy_post_' . $source['id']] as $key => $value) $order->update_meta_data('_wc_order_attribution_' . $key, $value);
RoxySocial\Tracking::order_source($order);
$assert((int) $order->get_meta('_roxy_social_post_id') === (int) $source['id'] && !$order->get_id(), 'Unsaved WooCommerce order receives attribution');
$assert(get_option('woocommerce_feature_order_attribution_enabled') === 'yes', 'WooCommerce attribution is enabled');
$assert($before === $snapshot(), 'Approved posts, schedules and enablement unchanged');
echo "WordPress checks passed: $checks\n";
