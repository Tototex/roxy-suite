<?php
// Private deployment evidence; does not alter queue records or publishing settings.
if (!defined('ABSPATH')) exit;
global $wpdb;
$file = $args[0] ?? '';
$mode = $args[1] ?? 'check';
if (!$file || strpos($file, '/deploy-backups/') === false) throw new RuntimeException('Private evidence path required.');
$google = $wpdb->get_results('SELECT * FROM ' . RoxySocial\GoogleQueue::table() . ' ORDER BY id', ARRAY_A);
foreach ($google as &$row) unset($row['content_mode']);
unset($row);
$state = ['sources'=>$wpdb->get_results('SELECT * FROM ' . RoxySocial\Store::table_name() . ' ORDER BY id', ARRAY_A),
    'google'=>$google,'enabled'=>get_option('roxy_social_google_enabled'),'auto_approve'=>get_option('roxy_social_auto_approve')];
$hash = hash('sha256', serialize($state));
if ($mode === 'record') {
    if (file_exists($file)) throw new RuntimeException('Evidence already exists.');
    if (!file_put_contents($file, $hash)) throw new RuntimeException('Could not write evidence.');
    echo "Recorded publishing snapshot\n";
} else {
    if (!hash_equals(trim(file_get_contents($file)), $hash)) throw new RuntimeException('Publishing data changed; review before proceeding.');
    echo "PASS: Every existing caption, media selection, status, approval, schedule and provider receipt is unchanged.\n";
}
