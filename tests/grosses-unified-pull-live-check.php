<?php
// Run only through WP-CLI against the requested report date.
if (!defined('WP_CLI') || !WP_CLI) exit(1);
$date = '2026-10-30';
$snapshot = static function () use ($date): array {
  $rows = [];
  foreach (['movie', 'live', 'rental'] as $dataset) {
    $rows[$dataset] = RoxyGrosses\Store::list_all_entries_for_rebalance($dataset, $date);
  }
  return $rows;
};
$before = $snapshot();
file_put_contents(__DIR__.'/oct30-before.json', wp_json_encode($before, JSON_PRETTY_PRINT));
$mail_attempts = 0;
add_filter('pre_wp_mail', static function () use (&$mail_attempts) { $mail_attempts++; return false; }, PHP_INT_MAX);
$result = RoxyGrosses\Reporter::pull_all_from_square($date);
echo wp_json_encode(['result'=>$result, 'mail_attempts'=>$mail_attempts], JSON_PRETTY_PRINT)."\n";
$after = $snapshot();
file_put_contents(__DIR__.'/oct30-after.json', wp_json_encode($after, JSON_PRETTY_PRINT));
foreach ($after as $dataset=>$rows) foreach ($rows as $row) {
  echo wp_json_encode(['dataset'=>$dataset, 'row'=>$row], JSON_UNESCAPED_UNICODE)."\n";
}
if (!$result['success'] || $mail_attempts) throw new RuntimeException('Live pull failed or attempted an unexpected email.');
$again = RoxyGrosses\Reporter::pull_all_from_square($date);
$repeat = $snapshot();
$financial = static function ($sets) {
  foreach ($sets as &$rows) foreach ($rows as &$row) {
    unset($row['updated_at'], $row['source_mode'], $row['source_ref'], $row['notes']);
  }
  return $sets;
};
if (!$again['success'] || $mail_attempts || $financial($after) !== $financial($repeat)) throw new RuntimeException('Repeat pull changed reporting values or attempted email.');
echo "PASS: repeat date-wide pull preserves reporting values and sends no email.\n";
