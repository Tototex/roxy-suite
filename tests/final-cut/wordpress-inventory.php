<?php
/** Focused inventory validation and real account persistence; no game playthroughs. */
require ($argv[1] ?? '/home1/anrvxfmy/public_html').'/wp-load.php';
$source=file_get_contents($argv[2] ?? dirname(__DIR__,2).'/includes/modules/arcade/final-cut/final-cut.php');
$temp=tempnam(__DIR__,'fc-bag-');try{file_put_contents($temp,str_replace('Roxy_Final_Cut','Roxy_Final_Cut_Bag_Test',$source));require $temp;}finally{unlink($temp);}
$class='Roxy_Final_Cut_Bag_Test';$id=2147483031;$checks=0;$original=wp_get_current_user();
if(get_userdata($id)||get_user_meta($id)){throw new RuntimeException('QA account occupied.');}
function bag_check($ok,$label){global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function bag_request($body=null){$r=new WP_REST_Request($body===null?'GET':'POST','/roxy/v1/final-cut/save');$r->set_header('X-WP-Nonce',wp_create_nonce('wp_rest'));if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}return $r;}
$p=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v6-profile.json'),true);
try{
 bag_check($class::valid_payload($p),'inventory and pending stored find accepted');
 $legacy=$p;unset($legacy['run']['inventory']);bag_check($class::valid_payload($legacy),'earlier take without inventory accepted');
 foreach([null,'bad',array_fill(0,13,$p['run']['inventory'][0])] as $value){$b=$p;$b['run']['inventory']=$value;bag_check(!$class::valid_payload($b),'invalid inventory shape or capacity rejected');}
 foreach(['slot'=>'charm','effect'=>'unknown','power'=>-1,'name'=>42,'rarity'=>null] as $k=>$v){$b=$p;$b['run']['inventory'][0][$k]=$v;bag_check(!$class::valid_payload($b),'invalid spare '.$k.' rejected');}
 $gear=$p;$gear['run']['lastAction']='gear';bag_check($class::valid_payload($gear),'equipment action marker accepted');
 $u=new WP_User();$u->ID=$id;$u->data=(object)['ID'=>$id,'display_name'=>'Inventory QA'];$GLOBALS['current_user']=$u;
 bag_check($class::save(bag_request(['revision'=>0,'payload'=>$p]))->get_status()===200,'inventory saves to account');
 bag_check($class::load(bag_request())->get_data()['payload']===$p,'all spare slots, effects and pending find roundtrip exactly');
 $full=$p;$full['run']['inventory']=array_fill(0,12,$p['run']['inventory'][0]);$full['run']['inventory'][0]['name']='Director’s spare \" prop';
 bag_check($class::save(bag_request(['revision'=>1,'payload'=>$full]))->get_status()===200,'full inventory saves');
 bag_check($class::load(bag_request())->get_data()['payload']===$full,'full inventory Unicode and quotes roundtrip exactly');
 bag_check($class::save(bag_request(['revision'=>2,'payload'=>$legacy]))->get_status()===200,'older save still restores after inventory save');
 bag_check($class::load(bag_request())->get_data()['payload']===$legacy,'legacy save restored without inventing spare equipment');
}finally{delete_user_meta($id,$class::META_KEY);wp_cache_delete($id,'user_meta');$GLOBALS['current_user']=$original;}
bag_check(!get_user_meta($id),'reserved fixture metadata cleaned');
echo "PASS $checks inventory account checks; no playthroughs.\n";
