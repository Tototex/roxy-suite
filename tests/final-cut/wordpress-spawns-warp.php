<?php
/** Isolated owner permission, warp backup and spawn persistence tests. Never uses Jason's data. */
require ($argv[1] ?? '/home1/anrvxfmy/public_html').'/wp-load.php';
$source=file_get_contents($argv[2] ?? dirname(__DIR__,2).'/includes/modules/arcade/final-cut/final-cut.php');
$source=str_replace(['Roxy_Final_Cut','const TESTER_ID = 2;'],['Roxy_Final_Cut_Warp_Test','const TESTER_ID = 2147483034;'],$source);
$temp=tempnam(__DIR__,'fc-warp-');try{file_put_contents($temp,$source);require $temp;}finally{unlink($temp);}
$class='Roxy_Final_Cut_Warp_Test';$owner=2147483034;$other=2147483035;$checks=0;$original=wp_get_current_user();
foreach([$owner,$other] as $id){if(get_userdata($id)||get_user_meta($id))throw new RuntimeException('QA identity occupied.');}
function warp_check($ok,$label){global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function warp_user($id){$u=new WP_User();$u->ID=$id;$u->data=(object)['ID'=>$id,'display_name'=>'Warp QA'];$u->allcaps=['manage_options'=>true,'read'=>true];$GLOBALS['current_user']=$u;}
function warp_request($body,$nonce=true){$r=new WP_REST_Request('POST','/roxy/v1/final-cut/testing');$r->set_header('X-WP-Nonce',$nonce?wp_create_nonce('wp_rest'):'invalid');$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));return $r;}
$cases=json_decode(file_get_contents(dirname(__DIR__,2).'/output/final-cut/v9-cases.json'),true);$p=$cases['normal'];
try{
 warp_check($class::valid_payload($p),'spawn clock payload accepted');warp_check($class::valid_payload($cases['test']),'prepared warp payload accepted');warp_check($class::valid_payload($cases['capped']),'capped kill payload accepted');
 warp_check($class::score_record($cases['capped']['run'])['score']===0,'capped kills earn zero server points');warp_check($class::score_record(array_merge($cases['test']['run'],['ended'=>true]))===false,'practice take rejected from community scoring');
 foreach([null,[['floor'=>1,'turns'=>9,'next'=>9,'serial'=>0]],[['floor'=>1,'turns'=>0,'next'=>31,'serial'=>0]],[['floor'=>1,'turns'=>0,'next'=>10,'serial'=>0],['floor'=>1,'turns'=>0,'next'=>10,'serial'=>0]]] as $v){$b=$p;$b['run']['reinforcements']=$v;warp_check(!$class::valid_payload($b),'malformed spawn timer rejected');}
 $b=$p;$b['run']['practice']='yes';warp_check(!$class::valid_payload($b),'practice marker requires boolean');$b=$p;$b['run']['unscoredKills']=1;warp_check(!$class::valid_payload($b),'unscored count cannot exceed kills');
 wp_set_current_user(0);$r=$class::testing(warp_request(['command'=>'enable']));warp_check(is_wp_error($r)&&$r->get_error_data()['status']===401,'guest cannot use private testing');
 warp_user($other);warp_check(!$class::can_test(),'other administrator cannot use testing');$r=$class::testing(warp_request(['command'=>'enable']));warp_check(is_wp_error($r)&&$r->get_error_data()['status']===403,'other administrator endpoint denied');
 warp_user($owner);warp_check($class::can_test(),'only selected tester accepted');$r=$class::testing(warp_request(['command'=>'enable'],false));warp_check(is_wp_error($r)&&$r->get_error_data()['status']===403,'owner still requires valid nonce');
 warp_check($class::testing(warp_request(['command'=>'warp','floor'=>5,'payload'=>$p]))->get_status()===403,'testing starts disabled');warp_check($class::testing(warp_request(['command'=>'restore']))->get_status()===404,'restore without backup is explicit');
 warp_check($class::testing(warp_request(['command'=>'enable']))->get_data()['enabled']===true,'owner can enable tools');
 foreach([0,16,2.5,'5'] as $floor)warp_check($class::testing(warp_request(['command'=>'warp','floor'=>$floor,'payload'=>$p]))->get_status()===400,'bad destination rejected before backup');
 $p['run']['equip']['weapon']['name']='Director’s "reel"';$r=$class::testing(warp_request(['command'=>'warp','floor'=>10,'payload'=>$p]));warp_check($r->get_status()===200&&$r->get_data()['runId']===$p['run']['runId'],'owner receives bound warp permit');
 warp_check(json_decode(get_user_meta($owner,$class::TEST_BACKUP,true),true)===$p,'normal take is backed up exactly with Unicode and quotes');
 $class::testing(warp_request(['command'=>'warp','floor'=>15,'payload'=>$cases['test']]));warp_check(json_decode(get_user_meta($owner,$class::TEST_BACKUP,true),true)===$p,'subsequent practice warp never replaces normal backup');
 $saved=$class::save(warp_request(['revision'=>0,'payload'=>$cases['test']]));warp_check($saved->get_status()===200,'practice take can suspend on account');warp_check($class::load(warp_request([]))->get_data()['payload']===$cases['test'],'practice take roundtrips exactly');
 $r=$class::testing(warp_request(['command'=>'restore']));warp_check($r->get_data()['payload']===$p&&$r->get_data()['enabled']===false,'restore returns exact normal take and disables testing');
 warp_check(get_user_meta($owner,$class::TEST_ENABLED,true)==='0','disabled setting persists');warp_check($class::testing(warp_request(['command'=>'warp','floor'=>5,'payload'=>$p]))->get_status()===403,'off setting denies further warps');
 warp_check($class::save(warp_request(['revision'=>1,'payload'=>$p]))->get_status()===200,'normal take saves back after test');warp_check($class::load(warp_request([]))->get_data()['payload']===$p,'normal take restored exactly after test suspension');
}finally{foreach([$class::META_KEY,$class::TEST_ENABLED,$class::TEST_BACKUP]as $key)delete_user_meta($owner,$key);wp_cache_delete($owner,'user_meta');$GLOBALS['current_user']=$original;}
warp_check(!get_user_meta($owner)&&!get_user_meta($other),'reserved fixture metadata cleaned');echo "PASS $checks spawn/warp account checks; no playthroughs.\n";
