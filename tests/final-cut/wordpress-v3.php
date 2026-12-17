<?php
/** Isolated rules-3/account/scoreboard integration; never uses the public board option. */
require ($argv[1] ?? '/home1/anrvxfmy/public_html') . '/wp-load.php';
$source = file_get_contents($argv[2] ?? dirname(__DIR__, 2) . '/includes/modules/arcade/final-cut/final-cut.php');
if ($source === false) { throw new RuntimeException('Candidate missing.'); }
$board_key = '_roxy_final_cut_board_qa_v3';
if (get_option($board_key, null) !== null) { throw new RuntimeException('QA board already exists; refusing overwrite.'); }
$source = str_replace(['Roxy_Final_Cut', "'_roxy_final_cut_board_v3'"], ['Roxy_Final_Cut_V3_Test', "'$board_key'"], $source);
$temporary = tempnam(__DIR__, 'fc-v3-');
try { file_put_contents($temporary, $source); require $temporary; } finally { unlink($temporary); }
$class = 'Roxy_Final_Cut_V3_Test';
$payload = json_decode(file_get_contents(dirname(__DIR__, 2) . '/output/final-cut/v3-profile.json'), true);
$ids = [2147483011,2147483012];
foreach ($ids as $id) { if (get_userdata($id) || get_user_meta($id)) { throw new RuntimeException('Fixture account occupied.'); } }
$original = wp_get_current_user(); $checks = 0;
function v3_check($ok,$name) { global $checks; if (!$ok) { throw new RuntimeException($name); } $checks++; echo "PASS $name\n"; }
function v3_user($id) { $u = new WP_User(); $u->ID=$id; $u->data=(object)['ID'=>$id,'display_name'=>'QA <b>Player</b>']; $GLOBALS['current_user']=$u; }
function v3_request($body=null,$nonce=null) { $r=new WP_REST_Request($body===null?'GET':'POST','/roxy/v1/final-cut/scores'); $r->set_header('X-WP-Nonce',$nonce ?? wp_create_nonce('wp_rest')); if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}return $r; }
try {
    v3_check($class::valid_payload($payload), 'rules3 music, records and class progression accepted');
    $quick=$payload;$quick['run']['quickSpell']=$quick['run']['spells'][0];v3_check($class::valid_payload($quick),'learned Q slot accepted');
    $legacy=$payload;unset($legacy['run']['quickSpell']);v3_check($class::valid_payload($legacy),'legacy save without Q slot accepted');
    foreach ([null,123,'unknown','toString'] as $value) {$bad=$payload;$bad['run']['quickSpell']=$value;v3_check(!$class::valid_payload($bad),'invalid Q slot rejected');}
    $payload['run']['quickSpell']=$payload['run']['spells'][0];
    $bad=$payload;$bad['settings']['music']='yes';v3_check(!$class::valid_payload($bad),'non-boolean music rejected');
    $bad=$payload;$bad['meta']['records'][0]['score']='999';v3_check(!$class::valid_payload($bad),'malformed personal score rejected');
    $bad=$payload;$bad['meta']['classStats']['unknown:standard']=$bad['meta']['classStats']['noir:standard'];v3_check(!$class::valid_payload($bad),'unknown class record rejected');
    $bad=$payload;$bad['run']['sceneResults']=[['floor'=>2,'turns'=>5,'kills'=>1,'boss'=>false]];v3_check(!$class::valid_payload($bad),'misordered scene record rejected');
    $bad=$payload;$bad['run']['enemies'][0]['elite']='unknown';$bad['run']['enemies'][0]['cooldown']=0;v3_check(!$class::valid_payload($bad),'unknown rare monster rejected');
    $shop=$payload;$shop['run']['objects'][]=['type'=>'concession','x'=>$shop['run']['player']['x'],'y'=>$shop['run']['player']['y'],'sold'=>['soda'],'item'=>['slot'=>'weapon','name'=>'Echo Microphone','rarity'=>'Studio','power'=>2,'effect'=>'echo']];
    v3_check($class::valid_payload($shop),'persistent concession inventory accepted');
    $shop['run']['objects'][count($shop['run']['objects'])-1]['item']['effect']='trench';v3_check(!$class::valid_payload($shop),'wrong-slot concession effect rejected');
    $shop['run']['objects'][count($shop['run']['objects'])-1]['item']['effect']=[];v3_check(!$class::valid_payload($shop),'non-string concession effect rejected safely');
    v3_check($class::score_record($payload['run'])['score']===300,'server derives score from run values');
    $winner = json_decode(file_get_contents(dirname(__DIR__, 2) . '/output/final-cut/v3-winner-profile.json'), true);
    v3_check($class::valid_payload($winner) && $class::score_record($winner['run'])['score'] === $winner['meta']['records'][0]['score'], 'completed take and all fifteen scene bonuses match JavaScript score');
    $bad=$payload['run'];$bad['ended']=false;v3_check($class::score_record($bad)===false,'unfinished run cannot be ranked');
    $bad=$payload['run'];$bad['kills']=999999;v3_check($class::score_record($bad)===false,'out-of-bounds run cannot be ranked');
    v3_user(0);v3_check(is_wp_error($class::post_score(v3_request(['runId'=>$payload['run']['runId']]))),'guest score post denied');
    v3_user($ids[0]);v3_check(is_wp_error($class::post_score(v3_request(['runId'=>$payload['run']['runId']],'wrong'))),'invalid score nonce denied');
    v3_check($class::post_score(v3_request(['runId'=>$payload['run']['runId']]))->get_status()===400,'unpersisted run cannot be submitted');
    $saved=$class::save(v3_request(['revision'=>0,'payload'=>$payload]));v3_check($saved->get_status()===200,'new metadata persists through account save');
    $loaded=$class::load(v3_request())->get_data();v3_check($loaded['payload']===$payload,'music, class records and score entries roundtrip exactly');
    v3_check($class::post_score(v3_request(['runId'=>'other']))->get_status()===400,'run ID must match account save');
    $r=$class::post_score(v3_request(['runId'=>$payload['run']['runId'],'score'=>999999]));
    v3_check($r->get_status()===200&&$r->get_data()['scores'][0]['score']===300,'submitted score number ignored');
    $r=$class::post_score(v3_request(['runId'=>$payload['run']['runId']]));v3_check(count($r->get_data()['scores'])===1,'repeat submission cannot duplicate score');
    $public=$class::scores(v3_request())->get_data()['scores'][0];
    v3_check(!isset($public['uid'],$public['runId'])&&!isset($public['grid'])&&!isset($public['equip']),'public board excludes account IDs and private saves');
    v3_check(strpos($public['player'],'<')===false,'public display name sanitized');
    $lower=$payload;$lower['run']['kills']=1;$class::save(v3_request(['revision'=>1,'payload'=>$lower]));
    $r=$class::post_score(v3_request(['runId'=>$lower['run']['runId']]));v3_check($r->get_data()['scores'][0]['score']===300,'lower result cannot replace personal best');
    $better=$payload;$better['run']['kills']=5;$class::save(v3_request(['revision'=>2,'payload'=>$better]));
    $r=$class::post_score(v3_request(['runId'=>$better['run']['runId']]));v3_check($r->get_data()['scores'][0]['score']===500,'higher result replaces best without duplicate');
    v3_user($ids[1]);v3_check($class::post_score(v3_request(['runId'=>$payload['run']['runId']]))->get_status()===400,'another account cannot submit this take');
    v3_user(0);$public=$class::scores(v3_request());v3_check($public->get_status()===200&&count($public->get_data()['scores'])===1,'public scores viewable without login');
    $r=v3_request();$r->set_param('difficulty','premiere');v3_check($class::scores($r)->get_data()['scores']===[],'difficulty boards remain separate');
    $r=v3_request();$r->set_param('difficulty','unknown');v3_check($class::scores($r)->get_status()===400,'unknown board rejected');
    v3_check(strpos($public->get_headers()['Cache-Control'],'no-store')!==false,'board response prevents stale cache');
} finally {
    foreach($ids as $id){delete_user_meta($id,$class::META_KEY);wp_cache_delete($id,'user_meta');}
    delete_option($board_key);$GLOBALS['current_user']=$original;
}
foreach($ids as $id){v3_check(!get_user_meta($id),'fixture account metadata cleaned');}
v3_check(get_option($board_key,null)===null,'isolated board cleaned; public board never touched');
echo "PASS $checks rules3 account and scoreboard checks.\n";
