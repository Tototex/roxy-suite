<?php
/** Persistent-floor save validation against real WordPress; isolated account metadata only. */
require ($argv[1] ?? '/home1/anrvxfmy/public_html') . '/wp-load.php';
$source = file_get_contents($argv[2] ?? dirname(__DIR__, 2) . '/includes/modules/arcade/final-cut/final-cut.php');
$board_key='_roxy_final_cut_board_qa_v4';if(get_option($board_key,null)!==null){throw new RuntimeException('QA board occupied.');}
$source=str_replace("'_roxy_final_cut_board_v3'","'$board_key'",$source);
$temporary = tempnam(__DIR__, 'fc-v4-');
try {file_put_contents($temporary, str_replace('Roxy_Final_Cut', 'Roxy_Final_Cut_V4_Test', $source));require $temporary;} finally {unlink($temporary);}
$class='Roxy_Final_Cut_V4_Test';$id=2147483021;$checks=0;$original=wp_get_current_user();
if(get_userdata($id)||get_user_meta($id)){throw new RuntimeException('QA account occupied.');}
function v4_check($v,$m){global $checks;if(!$v){throw new RuntimeException($m);} $checks++;echo "PASS $m\n";}
function v4_request($body=null){$r=new WP_REST_Request($body===null?'GET':'POST','/roxy/v1/final-cut/save');$r->set_header('X-WP-Nonce',wp_create_nonce('wp_rest'));if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}return $r;}
$p=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v4-profile.json'),true);
try {
 v4_check($class::valid_payload($p),'persistent floor save accepted');
 foreach (['grid','seen','objects','enemies','sceneTurns','entry'] as $key){$b=$p;unset($b['run']['floors'][0][$key]);v4_check(!$class::valid_payload($b),'missing cached '.$key.' rejected');}
 foreach ([null,'oops',123] as $entry){$b=$p;$b['run']['floors'][0]['entry']=$entry;v4_check(!$class::valid_payload($b),'malformed cached entry rejected without error');}
 $b=$p;$b['run']['floors'][]=$b['run']['floors'][0];v4_check(!$class::valid_payload($b),'duplicate cached floor rejected');
 $b=$p;$b['run']['floors'][0]['sceneTurns']++;v4_check(!$class::valid_payload($b),'cached turn inflation rejected');
 $b=$p;$b['run']['floors'][0]['objects'][0]['type']='unknown';v4_check(!$class::valid_payload($b),'unknown stored object rejected');
 $b=$p;$b['run']['floors'][0]['extra']=['floors'=>[]];v4_check(!$class::valid_payload($b),'nested or additional room fields rejected');
 $b=$p;$b['run']['deepest']=16;v4_check(!$class::valid_payload($b),'unbounded deepest floor rejected');
 $b=$p;$b['run']['objects']=array_values(array_filter($b['run']['objects'],static function($o){return $o['type']!=='upstairs';}));v4_check(!$class::valid_payload($b),'missing return stairs rejected');
 $u=new WP_User();$u->ID=$id;$u->data=(object)['ID'=>$id,'display_name'=>'Persistent QA'];$GLOBALS['current_user']=$u;
 update_user_meta($id,$class::META_KEY,['revision'=>0,'payload'=>$p]);v4_check($class::load(v4_request())->get_data()['payload']===$p,'earlier array save remains readable');
 v4_check($class::save(v4_request(['revision'=>0,'payload'=>$p]))->get_status()===200,'persistent take saves to account');
 $loaded=$class::load(v4_request())->get_data();v4_check($loaded['payload']===$p,'cached rooms, stock and counters roundtrip exactly');
 $b=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v4-return-profile.json'),true);v4_check($class::valid_payload($b),'returned floor below deepest validates');$b['run']['ended']=true;$b['run']['hp']=0;
 v4_check($class::score_record($b['run'])['floor']===2,'score keeps deepest progress');
 $long=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v4-long-profile.json'),true);
 v4_check($class::valid_payload($long),'fifteen-floor save accepted');
 v4_check($class::save(v4_request(['revision'=>1,'payload'=>$long]))->get_status()===200,'large persistent take saves to account');
 $loaded_long=$class::load(v4_request())->get_data()['payload'];
 v4_check($loaded_long===$long,'all fifteen floors roundtrip exactly');
 if($long['run']['won'])v4_check($class::score_record($long['run'])['score']===$long['meta']['records'][0]['score'],'completed persistent take score matches engine');
 $browser=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v4-browser-winner.json'),true);
 v4_check($class::save(v4_request(['revision'=>2,'payload'=>$browser]))->get_status()===200,'browser-earned final boss take saves');
 v4_check($class::load(v4_request())->get_data()['payload']===$browser,'browser-exported Unicode logs and all rooms roundtrip');
 $posted=$class::post_score(v4_request(['runId'=>$browser['run']['runId']]));
 v4_check($posted->get_status()===200&&$posted->get_data()['scores'][0]['score']===$browser['meta']['records'][0]['score'],'persistent browser victory posts matching score to isolated QA board');

}finally{delete_user_meta($id,$class::META_KEY);wp_cache_delete($id,'user_meta');delete_option($board_key);$GLOBALS['current_user']=$original;}
v4_check(!get_user_meta($id),'reserved fixture metadata cleaned');
v4_check(get_option($board_key,null)===null,'isolated QA board cleaned without touching public board');
echo "PASS $checks persistent-floor WordPress checks.\n";
