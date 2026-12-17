<?php
/** Isolated save/score contracts, no public scoreboard or playthrough writes. */
require ($argv[1] ?? '/home1/anrvxfmy/public_html').'/wp-load.php';
$source=file_get_contents($argv[2] ?? dirname(__DIR__,2).'/includes/modules/arcade/final-cut/final-cut.php');
$temp=tempnam(__DIR__,'fc-tempo-');try{file_put_contents($temp,str_replace('Roxy_Final_Cut','Roxy_Final_Cut_Tempo_Test',$source));require $temp;}finally{unlink($temp);}
$class='Roxy_Final_Cut_Tempo_Test';$id=2147483033;$checks=0;$original=wp_get_current_user();
if(get_userdata($id)||get_user_meta($id)){throw new RuntimeException('QA account occupied.');}
function tempo_check($ok,$label){global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function tempo_request($body=null){$r=new WP_REST_Request($body===null?'GET':'POST','/roxy/v1/final-cut/save');$r->set_header('X-WP-Nonce',wp_create_nonce('wp_rest'));if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}return $r;}
$cases=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v8-cases.json'),true);
try{
 foreach($cases['results'] as $case){tempo_check($class::valid_payload($case['payload']),'ended take valid rules '.$case['rules']);tempo_check($class::score_record($case['payload']['run'])===$case['record'],'JS/PHP death or victory score matches rules '.$case['rules']);}
 $p=$cases['active'];tempo_check($class::valid_payload($p),'tempo enemy and recent result accepted');
 foreach(['teleporter',null,42] as $tempo){$bad=$p;$bad['run']['enemies'][0]['tempo']=$tempo;tempo_check(!$class::valid_payload($bad),'invalid tempo rejected');}
 $bad=$p;$bad['meta']['recentRuns']=array_fill(0,21,$p['meta']['recentRuns'][0]);tempo_check(!$class::valid_payload($bad),'recent history bounded at twenty');
 $bad=$p;$bad['meta']['recentRuns'][0]['score']=-1;tempo_check(!$class::valid_payload($bad),'malformed recent score rejected');
 $u=new WP_User();$u->ID=$id;$u->data=(object)['ID'=>$id,'display_name'=>'Tempo QA'];$GLOBALS['current_user']=$u;
 tempo_check($class::save(tempo_request(['revision'=>0,'payload'=>$p]))->get_status()===200,'speed enemy and recent results save');
 tempo_check($class::load(tempo_request())->get_data()['payload']===$p,'speed enemy and recent results roundtrip exactly');
 $ended=$cases['results'][0]['payload'];tempo_check($class::save(tempo_request(['revision'=>1,'payload'=>$ended]))->get_status()===200,'classic zero-score death saves');tempo_check($class::load(tempo_request())->get_data()['payload']===$ended,'classic death results retained exactly');
}finally{delete_user_meta($id,$class::META_KEY);wp_cache_delete($id,'user_meta');$GLOBALS['current_user']=$original;}
tempo_check(!get_user_meta($id),'reserved fixture metadata cleaned');echo "PASS $checks tempo/score checks; no playthroughs.\n";
