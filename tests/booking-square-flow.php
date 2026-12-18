<?php
// In-memory provider and booking store: exercise send, retry and paid reconciliation without a charge.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
class Settings {
    static function line_list($value) { return ['site']; }
    static function get_all() { return []; }
}
class Square {
    static $v, $order, $sends=0;
    static function request($method,$path,$data=[]) {
        if ($path==='/v2/customers/search') return ['customers'=>[['email_address'=>'test@example.org','id'=>'customer']]];
        if ($path==='/v2/orders') return ['order'=>self::$order=$data['order']+['id'=>'test','state'=>'OPEN','total_money'=>['amount'=>42000],'total_tax_money'=>['amount'=>100]]];
        if ($path==='/v2/invoices') {
            $data['invoice']['payment_requests'][0]['computed_amount_money']=['amount'=>42000];
            $data['invoice']['primary_recipient']['email_address']='test@example.org';
            return ['invoice'=>self::$v=$data['invoice']+['id'=>'inv','invoice_number'=>'1','version'=>0,'status'=>'DRAFT']];
        }
        if ($path==='/v2/invoices/inv/publish') {
            self::$sends++;
            self::$v['status']='UNPAID';
        } elseif ($path!=='/v2/invoices/inv') throw new Exception($path);
        return ['invoice'=>self::$v];
    }
    static function retrieve_orders($ids) { return [self::$order]; }
}
class Store {
    static function rental_entries_table_name() {return 'rentals';}
    static function sync_event_bookings_to_rentals($a,$b) {}
}
require dirname(__DIR__).'/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';
class Reporter {
    static $day;
    public static function rebalance_concessions_for_date(string $day, ?array $orders_override = null): array {self::$day=$day;return [];}
}
foreach (['Store','Settings','Square'] as $class) class_alias($class,'RoxyGrosses\\'.$class);
$wpdb=new class {
    public $prefix='test';
    function get_var($q){return 1;}
    function prepare($q,...$args){return $q;}
    function get_results($q,$type){return [['id'=>57,'report_date'=>'2026-12-14','is_locked'=>0]];}
};
define('ARRAY_A','ARRAY_A');
function add_action(...$args){}
function wp_next_scheduled(...$args){return !empty($GLOBALS['scheduled']);}
function wp_schedule_event(...$args){return $GLOBALS['scheduled']=true;}
function wp_clear_scheduled_hook(...$args){$GLOBALS['scheduled']=false;}
function get_option($key,$default=null){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,...$a){$GLOBALS['options'][$key]=$value;}
function current_time($type){return '2026-12-17';}
function roxy_eb_booking_revision($b){return 'version';}
function roxy_eb_repo_get_booking($id){return $GLOBALS['b'];}
function roxy_eb_repo_update_booking($id,$updates){$GLOBALS['b']=array_merge($GLOBALS['b'],$updates);return true;}
function is_wp_error($r){return false;}
// Substitute only the reporting side effect. Exercise the real scheduled callback.
$source=file_get_contents(dirname(__DIR__).'/includes/modules/event-booking/includes/square-invoices.php');
eval(substr(str_replace('use RoxyGrosses\{Square, Settings, Store, Reporter};', 'use RoxyGrosses\{Square, Settings, Store};', $source),5));
$b=['id'=>1,'invoice_status'=>'pending','status'=>'pending_invoice','customer_email'=>'test@example.org','pizza_total'=>0,'bulk_concessions_total'=>0];
$d=['booking'=>$b,'date'=>'2026-12-14','due'=>'2026-12-17','order'=>['location_id'=>'site','reference_id'=>'ref'],
    'quote'=>['total_money'=>['amount'=>42000],'total_tax_money'=>['amount'=>100]],'waive'=>false,'replace'=>false,
    'key'=>'unique','total'=>42000,'rental'=>40000,'net'=>1900];
$call=fn($name,...$args)=>(new ReflectionMethod(Roxy_EB_Square::class,$name))->invoke(null,...$args);
$id=$call('send',$b,$d,'draft');
if (Square::$sends || !Roxy_EB_Square::linked(1)) throw new Exception('Missing draft link');
$call('publish',$id,$b,$d);
$call('publish',$id,$b,$d);
Roxy_EB_Square::refresh($id);
if (Square::$sends!==1 || !$scheduled || $b['invoice_status']!=='sent' || Reporter::$day) throw new Exception('Send or duplicate protection');
Square::$v['status']='PAID';
Square::$order['state']='COMPLETED';
\RoxyGrosses\Reporter::check_rental_invoice($id);
if ($scheduled || $b['invoice_status']!=='paid' || $b['status']!=='confirmed' || Reporter::$day!=='2026-12-14') throw new Exception('Settlement');
echo "Square booking lifecycle passed.\n";
