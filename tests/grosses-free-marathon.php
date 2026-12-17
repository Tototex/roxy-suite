<?php
namespace RoxyGrosses;

if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';

function get_post_meta($id, $key, $single) {
  return $key === '_roxy_pricing_profile' ? 'free_event' : '';
}
function get_post_status($id) {
  return $id === 1 ? 'publish' : 'draft';
}

$live = new \ReflectionMethod(Reporter::class, 'is_live_showing');
if (!$live->invoke(null, 1) || $live->invoke(null, 2)) throw new \RuntimeException('Free event visibility');
$at = static fn($time) => new \DateTimeImmutable("2026-12-12 $time", new \DateTimeZone('America/Los_Angeles'));
$rows = [
  1 => ['_entry_kind' => 'live', '_start_at' => $at('12:15'), '_free_event_end' => $at('18:28')],
  2 => ['_entry_kind' => 'movie', '_start_at' => $at('19:30')],
  3 => ['_entry_kind' => 'rental', '_window_start' => $at('14:00'), '_window_end' => $at('14:30')],
];
$match = new \ReflectionMethod(Reporter::class, 'matching_entry_ids_for_order_time');
foreach (['11:53'=>1, '14:10'=>3, '16:45'=>1, '17:58'=>1, '18:28'=>2, '19:01'=>2, '20:22'=>2] as $time => $expected) {
  if ($match->invoke(null, $at($time), $rows) !== [$expected]) throw new \RuntimeException("Wrong assignment at $time");
}
echo "Marathon allocation passed.\n";
