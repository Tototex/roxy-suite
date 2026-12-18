<?php
// Isolated checkout integration contract. No real orders, users or mail.
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH',__DIR__);
class FakeVerification {
    public function get($name) { return $this; }
    public function is_verified($id) { return $id===42 && $GLOBALS['verified']; }
}
class_alias(FakeVerification::class,'Automattic\WooCommerce\Internal\CustomerEmailVerification\EmailVerificationService');
function wc_get_container(){return new FakeVerification();}
function get_current_user_id(){return $GLOBALS['id'];}
function wc_update_new_customer_past_orders($id){$GLOBALS['calls'][]=$id;}
function add_action($name,$cb,$priority=10){$GLOBALS['actions'][$name][$priority]=$cb;}
function add_filter(...$args){}
function wc_get_account_endpoint_url($endpoint){return 'https://example.test/my-account/'.$endpoint.'/';}
function esc_url_raw($url){return $url;}
require dirname(__DIR__).'/includes/class-roxy-suite-checkout.php';
Roxy_Suite_Checkout::boot();
$calls=[];
$sync=$actions['woocommerce_account_orders_endpoint'][5];
$id=0;$verified=true;$sync();
$id=42;$verified=false;$sync();
if ($calls) throw new Exception('Unverified or signed out account linked orders');
$verified=true;$sync();$sync();
if ($calls!==[42,42]) throw new Exception('Later guest purchases not checked');
$order=new class {
    public $owner=0;
    function get_customer_id(){return $this->owner;}
};
foreach ([[0,false,true],[42,false,false],[0,true,false]] as [$owner,$admin,$show]) {
    $order->owner=$owner;
    ob_start();
    Roxy_Suite_Checkout::guest_receipt($order,$admin,true,(object)['id'=>'customer_processing_order']);
    if (str_contains(ob_get_clean(),'/my-account/orders/')!==$show) throw new Exception('Receipt audience mismatch');
}
echo "Guest order history guards and receipt checks passed.\n";
