<?php
// Offline replay of the December 19 Inspire Dance shows, including the 2 PM return.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function post_type_exists($type) { return true; }
function get_posts($args) { return [1, 2, 3]; }
function get_the_title($id) { return 'Inspire Dance'; }
function get_post_meta($id, $key, $single) {
  return match ($key) {
    '_roxy_pricing_profile' => 'live_event',
    '_roxy_start' => '2026-12-19T' . (8 + 2 * $id) . ':00',
    '_roxy_live_label_1' => 'Live show',
    default => '',
  };
}
class Settings {
  static function get_report_timezone() { return 'America/Los_Angeles'; }
  static function get($key, $default) { return $default; }
}
class Sales {
  static function get_showing_stats($id) {
    return ['presale_qty'=>[171,174,131][$id-1], 'day_of_qty'=>[3,5,1][$id-1],
      'net_revenue'=>[1740,1790,1320][$id-1]];
  }
}
class Square {
  static array $orders = [];
  static function fetch_orders_for_date($date) { return self::$orders; }
}
class_alias(Settings::class, 'RoxyGrosses\Settings');
class_alias(Square::class, 'RoxyGrosses\Square');
class_alias(Sales::class, 'RoxyST\Sales');
$base = dirname(__DIR__) . '/includes/modules/grosses/includes/class-roxy-grosses-';
foreach (['store','returns','refund-snapshot','reporter'] as $file) require $base . $file . '.php';
$date = '2026-12-19';
foreach ([
  ['morning','10:07:00','Live show',1,1000],
  ['batch1','11:42:51','Live show - pre sale',134,0],
  ['noon','12:00:00','Live show',8,8000],
  ['batch2','14:01:02','Live show - pre sale',114,0],
  ['afternoon','14:09:00','Live show',2,2000],
] as [$id,$time,$variation,$qty,$amount]) {
  Square::$orders[] = ['id'=>$id,'closed_at'=>$date.'T'.$time.'-08:00','state'=>'COMPLETED',
    'line_items'=>[['uid'=>$id,'item_type'=>'ITEM','name'=>'Tickets','variation_name'=>$variation,
      'quantity'=>(string)$qty,'total_money'=>['amount'=>$amount,'currency'=>'USD']]]];
}
$original = Square::$orders;
$refund = ['id'=>'refund','state'=>'COMPLETED','_refund_verified'=>true,'returns'=>[[
  'source_order_id'=>'afternoon','return_line_items'=>[[
    'uid'=>'refund-line','source_line_item_uid'=>'afternoon','quantity'=>'2','item_type'=>'ITEM',
  ]],
]]];
$class = new ReflectionClass(RoxyGrosses\RefundSnapshot::class);
$snapshot = $class->newInstanceWithoutConstructor();
$constructor = $class->getConstructor();
if (PHP_VERSION_ID < 80100) $constructor->setAccessible(true);
$constructor->invoke($snapshot, [$refund], []);
$rows = RoxyGrosses\Reporter::build_live_reports($date, true, false, $snapshot);
foreach (['door_qty'=>[1,8,0], 'presale_qty'=>[171,174,131], 'online_qty'=>[3,5,1],
  'total_tickets'=>[175,187,132], 'gross_total'=>[1750.0,1870.0,1320.0]] as $field=>$expected) {
  $actual = array_column($rows, $field);
  if ($actual !== $expected) throw new RuntimeException($field . ' ' . json_encode($actual));
}
$share = 0;
foreach ($rows as $row) {
  $share += RoxyGrosses\Store::live_financial_split($row + ['roxy_ticket_share_percent'=>50])['performer_ticket_share'];
}
if ($share !== 2470.0 || Square::$orders !== $original) throw new RuntimeException('Settlement or source orders changed');
$door = new ReflectionMethod(RoxyGrosses\Reporter::class, 'is_live_door_line_item');
if (PHP_VERSION_ID < 80100) $door->setAccessible(true);
foreach ([
  [' Tickets ', ' LIVE Show - Pre Sale ', false],
  ['Tickets', 'Prepaid - General', false],
  ['Tickets', 'Prepaid - Discount', false],
  ['Tickets', 'Live show', true],
  ['Tickets', 'Live show - pre sale VIP', true],
  ['Other', 'Live show - pre sale', true],
] as [$name,$variation,$expected]) {
  $line = ['name'=>$name,'variation_name'=>$variation,'total_money'=>['amount'=>0]];
  if ($door->invoke(null, $line, []) !== $expected) throw new RuntimeException("$name / $variation");
}
echo "Live prepaid, paid door, refund and settlement replay passed.\n";
