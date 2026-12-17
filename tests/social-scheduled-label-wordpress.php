<?php
// Read-only candidate rendering against real receipts. No publishing or approval actions.
if (!defined('ABSPATH')) exit;
global $wpdb;
$root = $args[0];
$source = str_replace('final class Unified {','final class ScheduledLabelFixture {', file_get_contents($root . '/includes/modules/social-publisher/includes/class-roxy-social-unified.php'));
eval(substr($source, 5));
$snapshot = static function () use ($wpdb) { return hash('sha256', serialize([
    $wpdb->get_results('SELECT * FROM ' . RoxySocial\Store::table_name() . ' ORDER BY id', ARRAY_A),
    $wpdb->get_results('SELECT * FROM ' . RoxySocial\GoogleQueue::table() . ' ORDER BY id', ARRAY_A),
    get_option('roxy_social_google_enabled')])); };
$before = $snapshot(); $checks = 0;
$rows = $wpdb->get_results('SELECT * FROM ' . RoxySocial\GoogleQueue::table() . " WHERE status='approved' ORDER BY id", ARRAY_A);
if (!$rows) throw new RuntimeException('No approved Google row available to verify.');
foreach ($rows as $google) {
    ob_start(); RoxySocial\ScheduledLabelFixture::render_status(['id'=>$google['source_id']]); $html=ob_get_clean();
    if (!str_contains($html,'Google: Scheduled') || str_contains($html,'Google: Approved')) throw new RuntimeException('Status column label failed.');
    $checks++;
    ob_start(); RoxySocial\ScheduledLabelFixture::render_google($google); $html=ob_get_clean();
    if (!str_contains($html,'Google: Scheduled') || !str_contains($html,'Un-approve Google')) throw new RuntimeException('Google preview or approval controls failed.');
    $checks++;
}
if ($before !== $snapshot()) throw new RuntimeException('Rendering modified queue records or enablement.');
$checks++;
echo "Live scheduled label checks passed: $checks; all records unchanged.\n";
