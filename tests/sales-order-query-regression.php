<?php
/** Offline regression: legacy Woo query translation must not scan every order. */
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../includes/modules/show-tickets/includes/class-roxy-st-sales.php';
$filters=[];$captured=[];$throw=false;$nested=[];
function add_filter($hook,$callback,$priority=10,$accepted=1){$GLOBALS['filters'][$hook][]=$callback;}
function remove_filter($hook,$callback,$priority=10){foreach($GLOBALS['filters'][$hook]??[] as $i=>$cb)if($cb===$callback)unset($GLOBALS['filters'][$hook][$i]);}
function has_filter($hook){return false;}
function wc_get_orders($args){
 $GLOBALS['captured']=$args;
 $query=['meta_query'=>[['key'=>'existing','value'=>'keep']]];
 foreach($GLOBALS['filters']['woocommerce_order_data_store_cpt_get_orders_query']??[] as $cb){
  $GLOBALS['nested']=$cb(['meta_query'=>[['key'=>'unrelated']]],[]);
  $query=$cb($query,$args);
 }
 $GLOBALS['translated']=$query;
 if($GLOBALS['throw'])throw new RuntimeException('fixture query failure');
 return [];
}
function get_post_meta($id,$key,$single=false){return $key==='_roxy_legacy_sales_scan_complete'?'1':'';}
function wp_date($format,$timestamp=null,$timezone=null){return '2026-10-27';}
function wp_timezone(){return new DateTimeZone('UTC');}
final class SalesQueryDatabase {
 public string $prefix='fixture_';public string $last_error='';public array $candidates=[];
 function prepare($sql,...$args){return $sql;}
 function get_col($sql){return $this->candidates;}
}
$wpdb=new SalesQueryDatabase();
$checks=0;
function check($value,$message){if(!$value)throw new RuntimeException('FAIL: '.$message);++$GLOBALS['checks'];echo 'PASS: '.$message."\n";}
$query=new ReflectionMethod(RoxyST\Sales::class,'query_showing_orders');$query->setAccessible(true);
$meta=[['key'=>'_roxy_contains_showing_123','value'=>'1']];
$query->invoke(null,['return'=>'ids','meta_query'=>$meta]);
check($translated['meta_query']===['relation'=>'AND',[['key'=>'existing','value'=>'keep']],$meta],'CPT receives the showing predicate AND existing restrictions');
check($captured['meta_query']===$meta,'native HPOS meta_query remains intact');
check($nested===['meta_query'=>[['key'=>'unrelated']]],'unrelated and nested Woo queries remain unchanged');
check(empty($filters['woocommerce_order_data_store_cpt_get_orders_query']),'temporary filter removed after success');
$throw=true;try{$query->invoke(null,['meta_query'=>$meta]);}catch(RuntimeException $e){}$throw=false;
check(empty($filters['woocommerce_order_data_store_cpt_get_orders_query']),'temporary filter removed after a query exception');
$legacy=new ReflectionMethod(RoxyST\Sales::class,'find_and_tag_legacy_orders_for_showing');$legacy->setAccessible(true);
$legacy->invoke(null,123,[501=>'adult']);
check($captured['include']===[0],'empty product discovery cannot become an all-order scan');
$wpdb->candidates=['41','42'];$legacy->invoke(null,123,[501=>'adult']);
check($captured['include']===['41','42'],'legacy scan is limited to product candidate orders');
$wpdb->last_error='fixture read failure';$failed=false;
try{$legacy->invoke(null,123,[501=>'adult']);}catch(RuntimeException $e){$failed=true;}
check($failed,'candidate database failure cannot certify an empty sales result');
echo 'Passed '.$checks." order query checks.\n";
