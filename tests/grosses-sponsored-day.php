<?php
// Standalone mixed-day replay. No database, network, or WordPress bootstrap.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function post_type_exists($type) { return true; }
function get_posts($args) { return [1, 2]; }
function get_post_status($id) { return 'publish'; }
function get_the_title($id) { return "Show $id"; }
function get_post_meta($id, $key, $single) {
  return match ($key) {
    '_roxy_pricing_profile' => $id === 1 ? 'free_event' : 'movie_evening',
    '_roxy_start' => '2022-12-17T' . ($id === 1 ? '12:00' : '19:30'),
    '_roxy_duration_minutes' => 360,
    default => '',
  };
}
class Settings {
  static function get_report_timezone() { return 'America/Los_Angeles'; }
  static function get($key, $default) { return $key === 'lookback_days' ? 0 : $default; }
}
class RefundSnapshot {
  static function load(...$args) { return new self(); }
  function reconcile_sale_day($date, $orders) { return ['orders'=>$orders, 'issues'=>[], 'adjustments'=>[]]; }
}
class Square {
  static function concession_reporting_categories($ids) { return []; }
  static function is_in_store_purchase_item($id, $categories) { return true; }
  static function fetch_orders_for_date($date) {
    $line = static fn($name, $variation, $qty, $gross, $discount = 0) => [
      'item_type'=>'ITEM', 'catalog_object_id'=>$name, 'name'=>$name, 'variation_name'=>$variation,
      'quantity'=>(string) $qty, 'gross_sales_money'=>['amount'=>$gross],
      'total_discount_money'=>['amount'=>$discount], 'total_money'=>['amount'=>$gross-$discount],
    ];
    return [
      ['id'=>'afternoon','closed_at'=>$date.'T16:41:00-08:00','line_items'=>[
        $line('Tickets','Free Ticket',160,0), $line('Small Popcorn','Regular',134,67000,67000),
        $line('Candy','Regular',129,32250,32250), $line('Drink','Regular',131,65500,65500),
        $line('Sponsorship/Advertising','',1,50000), $line('Snack','',1,12000,160),
      ]],
      ['id'=>'evening','closed_at'=>$date.'T19:05:00-08:00','line_items'=>[
        $line('Tickets','Free Ticket',5,0), $line('Tickets','Adult',2,2400), $line('Food','',1,68060),
      ]],
    ];
  }
}
foreach (['Settings','Square','RefundSnapshot'] as $stub) class_alias($stub, 'RoxyGrosses\\'.$stub);
require dirname(__DIR__) . '/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';
for ($pass = 0; $pass < 2; $pass++) {
  $live = RoxyGrosses\Reporter::build_live_reports('2022-12-17');
  $movies = RoxyGrosses\Reporter::build_reports('2022-12-17');
  $a = $live[0];
  $b = $movies[0];
  if (count($live) !== 1 || count($movies) !== 1 || $a['door_qty'] !== 160 || $a['total_tickets'] !== 160
    || $a['gross_total'] != 0 || $a['concessions_total'] != 118.40 || $b['live_qty'] !== 5
    || $b['total_tickets'] !== 7 || $b['gross_total'] != 24 || $b['concessions_total'] != 680.60) {
    throw new RuntimeException(json_encode([$live, $movies]));
  }
}
echo "Sponsored day replay passed twice.\n";
