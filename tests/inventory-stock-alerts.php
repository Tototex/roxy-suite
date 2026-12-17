<?php
namespace RoxyInventory;
define('ABSPATH', __DIR__);
class Store { public static function log(...$args) { $GLOBALS['log'][]=$args; } }
class Settings { public static function get($key) { return 'test@example.invalid'; } }
function admin_url($url) { return $url; }
function get_option($key,$default) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key,$value,$autoload) { $GLOBALS['options'][$key]=$value; return true; }
function wp_mail($to,$subject,$body) { $GLOBALS['subject']=$subject; $GLOBALS['mail'][]=$body; return !$GLOBALS['fail']; }
require $argv[1].'/class-roxy-inventory-scheduler.php';
require $argv[1].'/class-roxy-inventory-admin.php';
$p=['name'=>'Root Beer','vendor'=>'Pepsi Co','square_variation_id'=>'a','reorder_point'=>2,'target_stock'=>6,'pack_size'=>2];
$level=new \ReflectionMethod(Admin::class,'level');
foreach ([-1=>'Out',0=>'Out',2=>'Reorder',4=>'Low',5=>'Good',6=>'Good'] as $n=>$want) {
    if ($level->invoke(null,$p+['on_hand'=>$n])!==$want) throw new \Exception("Wrong level for $n");
}
$mail=[];
foreach ([[3,false,0],[0,false,1],[null,false,1],[-1,false,1],[4,false,1],[0,true,2],[0,false,3],[0,false,3]] as [$n,$fail,$expected]) {
    StockAlerts::observe([$p],$n===null?[]:['a'=>$n]);
    if(count($mail)!==$expected) throw new \Exception('Wrong number of emails');
}
if(!str_contains($mail[0],'Root Beer') || !str_contains($mail[0],'Pepsi%20Co')) throw new \Exception('Incomplete email');
$p['name']='Inventory - Soda Bib - Root Beer';
$p['on_hand']=0;
if ($level->invoke(null,$p)!=='No backup') throw new \Exception('BIB shelf label');
$history=[];
for ($i=0;$i<=7;$i++) $history[$i]=['a'=>10-$i];
if (StockAlerts::forecast($history,'a',3,7)!=='~3 days' || StockAlerts::forecast([],'a',3,7)!=='Collecting data') throw new \Exception('Forecast');
function sanitize_email($email){return $email;}
function wp_json_encode($value){return json_encode($value);}
function wp_salt($type){return 'test';}
$p+=['id'=>5,'unit_cost'=>10,'unit_cost_status'=>'estimate'];
$v=['minimum_amount'=>0];
$input=['review_complete'=>'1','review_token'=>Admin::review_token($v,[$p]),'order_qty'=>[5=>'2'],'in_cart'=>[5=>'1']];
[$lines,$total]=Admin::reviewed_lines($v,[$p],$input);
if(empty($lines[0]['added_to_cart']) || $total!=20) throw new \Exception('Cart progress');
$retired=array_replace($p,['square_variation_id'=>'b','name'=>'Sobe','override_qty'=>3]);
$options[StockAlerts::PRIORITIES]=['a'=>'critical','b'=>'discontinued'];
$qty=new \ReflectionMethod(Admin::class,'qty');
if ($qty->invoke(null,$retired)!=0 || StockAlerts::orderable([$retired,$p])!==[$p]) throw new \Exception('Discontinued product still orderable');
StockAlerts::observe([$p,$retired],['a'=>1,'b'=>0]);
if(count($mail)!==3) throw new \Exception('Discontinued alert');
StockAlerts::observe([$p,$retired],['a'=>0,'b'=>0]);
if(count($mail)!==4 || !str_contains($subject,'MISSION CRITICAL: 1') || !str_contains($mail[3],'MISSION CRITICAL') || str_contains($mail[3],'Sobe')) throw new \Exception('Critical alert');
echo "PASS: priorities, critical email, discontinued exclusion\n";
echo "PASS: stock levels, single alert, missing counts, restock, failed mail retry and vendor link\n";
