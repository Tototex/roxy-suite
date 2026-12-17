<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function get_option($key, $default = false) {
  return $key === 'roxy_grosses_rental_invoice_links' ? ['invoice'=>[
    'date'=>'2026-12-14', 'entry_id'=>57, 'reference'=>'booking', 'total_cents'=>73800, 'net_cents'=>68588,
  ]] : $default;
}
class Square {
  static string $state = 'OPEN';
  static function retrieve_orders($ids) {
    return [['id'=>'invoice','state'=>self::$state,'reference_id'=>'booking','total_money'=>['amount'=>73800],
      'closed_at'=>'2026-12-20T18:00:00-08:00','line_items'=>[['total_money'=>['amount'=>73800],'total_tax_money'=>['amount'=>5212]]]]];
  }
  static function concession_reporting_categories($ids) { return []; }
  static function is_in_store_purchase_item($id,$map) { return true; }
}
class Settings {
  static function get_report_timezone() { return 'America/Los_Angeles'; }
}
class_alias(Square::class,'RoxyGrosses\\Square');
class_alias(Settings::class,'RoxyGrosses\\Settings');
require dirname(__DIR__).'/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';
$apply = new ReflectionMethod(RoxyGrosses\Reporter::class,'apply_concessions_to_reports');
$range = new ReflectionMethod(RoxyGrosses\Reporter::class,'square_in_store_purchase_totals_for_range');
$pos = ['id'=>'pos','closed_at'=>'2026-12-14T17:00:00-08:00','line_items'=>[
  ['name'=>'Candy','item_type'=>'ITEM','catalog_object_id'=>'x','total_money'=>['amount'=>10085]]
]];
$rows = [1=>['_entry_kind'=>'rental','_entry_id'=>57,'_start_at'=>new DateTimeImmutable($pos['closed_at'])],
         2=>['_entry_kind'=>'movie','_entry_id'=>42,'_start_at'=>new DateTimeImmutable('2026-12-14T19:30:00-08:00')]];
foreach (['OPEN','COMPLETED','COMPLETED'] as $status) {
  Square::$state = $status;
  $expected = $status === 'OPEN' ? 100.85 : 786.73;
  $apply->invokeArgs(null,[&$rows,'2026-12-14',[],null,false,[$pos]]);
  if ($rows[1]['concessions_total'] != $expected || $rows[2]['concessions_total'] != 0) throw new RuntimeException('Incorrect rental allocation');
  $orders = array_merge([$pos], Square::retrieve_orders([]));
  if ($range->invoke(null,$orders,'2026-12-14','2026-12-20',Settings::get_report_timezone()) !== ['2026-12-14'=>$expected]) throw new RuntimeException('Incorrect service day');
  if ($range->invoke(null,Square::retrieve_orders([]),'2026-12-20','2026-12-20',Settings::get_report_timezone())) throw new RuntimeException('Counted again on payment date');
}
echo "Rental invoice checks passed.\n";
