<?php
// Run with wp eval-file. Synthetic order, temporary connection-local table, no customer writes.
use RoxySuite\GiftPickup as Gift;
if (!defined('WP_CLI') || !WP_CLI) exit;
if (!class_exists(Gift::class)) require __DIR__.'/../includes/class-roxy-gift-pickup.php';
function check_gift($ok,$msg) { if (!$ok) throw new Exception($msg); echo "PASS $msg\n"; }
add_filter('pre_option_roxy_gift_start', fn()=>1);
$order = new class {
    public $refund = false;
    public $paid = true;
    function get_type(){return 'shop_order';}
    function get_date_created(){return new DateTimeImmutable();}
    function get_date_paid(){return new DateTimeImmutable();}
    function get_currency(){return 'USD';}
    function get_order_key(){return 'fixture';}
    function get_id(){return 987654321;}
    function get_formatted_billing_full_name(){return 'Test';}
    function is_paid(){return $this->paid;}
    function get_refunds(){return $this->refund?[1]:[];}
    function get_items(){
        $item=new WC_Order_Item_Product();
        $item->set_product_id(2725);
        $item->set_quantity(2);
        $item->set_subtotal(50);
        $item->set_total(50);
        return [11=>$item];
    }
};
[$a,$b]=Gift::cards($order);
check_gift($a['token']!==$b['token'] && $a['amount']==='$25.00','two distinct $25 cards');
$order->refund=true;
check_gift(!empty(Gift::cards($order)[0]['reason']),'refund hold');
$order->refund=false;
$order->paid=false;
check_gift(!empty(Gift::cards($order)[0]['reason']),'unpaid hold');
$order->paid=true;
$rate = new WC_Shipping_Rate('local_pickup:1','Sunday',0,[],'local_pickup',1);
$r=Gift::rates(['local_pickup:1'=>$rate,'flat_rate:2'=>null],['contents'=>[['product_id'=>2725]]]);
check_gift(count($r)===1 && $rate->get_label()===Gift::LABEL,'checkout gift pickup');
global $wpdb;
$real = $wpdb->options;
$temp='roxy_gift_test_'.bin2hex(random_bytes(5));
if ($wpdb->query("CREATE TEMPORARY TABLE $temp LIKE $real")===false) throw new Exception('temporary table unavailable');
$state=new ReflectionMethod(Gift::class,'state');
$state->setAccessible(true);
$original = get_current_user_id();
try {
    wp_set_current_user(0);
    $wpdb->options=$temp;
    check_gift(Gift::transition($a,'claim','') && !Gift::transition($a,'claim',''),'duplicate claim denied');
    $nonce=$state->invoke(null,$a)['claim'];
    check_gift(Gift::transition($a,'ready',$nonce) && !Gift::transition($a,'release',$nonce),'ready protected');
    ob_start();
    Gift::certificates($order,false,true);
    $body=ob_get_clean();
    $mailer=new PHPMailer\PHPMailer\PHPMailer();
    $mailer->Body=$body;
    Gift::embed($mailer);
    check_gift(count($mailer->getAttachments())===2 && substr_count($body,'roxy_gift_print')===2,'two QR images and print links when prepared');
    echo "QRTEST ".base64_encode($mailer->getAttachments()[0][0])."\n";
    check_gift(Gift::transition($a,'collect',$state->invoke(null,$a)['claim']),'handoff');
    $nonce=$state->invoke(null,$a)['claim'];
    check_gift(Gift::transition($a,'issue',$nonce) && !Gift::transition($a,'issue',$nonce) && !$state->invoke(null,$b),'one issue, second unit untouched');
} finally {
    $wpdb->options=$real;
    wp_set_current_user($original);
}
