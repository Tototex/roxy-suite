<?php
/** Focused ground-equipment validation and real account roundtrip, no playthroughs. */
require ($argv[1] ?? '/home1/anrvxfmy/public_html').'/wp-load.php';
$source=file_get_contents($argv[2] ?? dirname(__DIR__,2).'/includes/modules/arcade/final-cut/final-cut.php');
$temp=tempnam(__DIR__,'fc-store-');try{file_put_contents($temp,str_replace('Roxy_Final_Cut','Roxy_Final_Cut_Store_Test',$source));require $temp;}finally{unlink($temp);}
$class='Roxy_Final_Cut_Store_Test';$id=2147483032;$checks=0;$original=wp_get_current_user();
if(get_userdata($id)||get_user_meta($id)){throw new RuntimeException('QA account occupied.');}
function store_check($ok,$label){global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function store_request($body=null){$r=new WP_REST_Request($body===null?'GET':'POST','/roxy/v1/final-cut/save');$r->set_header('X-WP-Nonce',wp_create_nonce('wp_rest'));if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}return $r;}
$p=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v7-profile.json'),true);
try{
 store_check($class::valid_payload($p),'ground equipment and full inventory accepted');
 $index=count($p['run']['objects'])-1;
 foreach(['slot'=>'charm','effect'=>'unknown','power'=>-1,'name'=>42,'rarity'=>null] as $k=>$v){$b=$p;$b['run']['objects'][$index]['item'][$k]=$v;store_check(!$class::valid_payload($b),'malformed ground item '.$k.' rejected');}
 $legacy=$p;unset($legacy['run']['inventory']);$legacy['run']['objects']=array_slice($legacy['run']['objects'],0,$index);store_check($class::valid_payload($legacy),'legacy save remains accepted');
 $u=new WP_User();$u->ID=$id;$u->data=(object)['ID'=>$id,'display_name'=>'Concession QA'];$GLOBALS['current_user']=$u;
 $p['run']['objects'][$index]['item']['name']='Director’s spare "reel"';
 store_check($class::save(store_request(['revision'=>0,'payload'=>$p]))->get_status()===200,'ground gear saves to account');
 store_check($class::load(store_request())->get_data()['payload']===$p,'all ground gear and inventory roundtrip exactly with Unicode and quotes');
 store_check($class::save(store_request(['revision'=>1,'payload'=>$legacy]))->get_status()===200,'legacy restore remains available');
 store_check($class::load(store_request())->get_data()['payload']===$legacy,'legacy restored exactly');
}finally{delete_user_meta($id,$class::META_KEY);wp_cache_delete($id,'user_meta');$GLOBALS['current_user']=$original;}
store_check(!get_user_meta($id),'reserved fixture metadata cleaned');
echo "PASS $checks commerce account checks; no playthroughs.\n";
