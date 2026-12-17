<?php
/** Isolated account-save integration. Uses two nonexistent, reserved fixture IDs; no users or scores. */
$wp_root = $argv[1] ?? '/home1/anrvxfmy/public_html';
require $wp_root . '/wp-load.php';
if (!class_exists('Roxy_Final_Cut')) { require dirname(__DIR__, 2) . '/includes/modules/arcade/final-cut/final-cut.php'; }
$game_class = 'Roxy_Final_Cut';
// Exercise candidate source alongside the active plugin without replacing production files.
if (!empty($argv[2])) {
    $candidate_source = file_get_contents($argv[2]);
    if ($candidate_source === false) { throw new RuntimeException('Cannot read candidate source.'); }
    $candidate_file = tempnam(__DIR__, 'fc-candidate-');
    try {
        file_put_contents($candidate_file, str_replace('Roxy_Final_Cut', 'Roxy_Final_Cut_Candidate', $candidate_source));
        require $candidate_file;
    } finally { unlink($candidate_file); }
    $game_class = 'Roxy_Final_Cut_Candidate';
}
$payload = json_decode(file_get_contents(dirname(__DIR__, 2) . '/output/final-cut/valid-profile.json'), true);
$checks = 0;
function fc_check($ok, $label) { global $checks; if (!$ok) { throw new RuntimeException($label); } $checks++; echo "PASS $label\n"; }
$ids = [2147483001, 2147483002];
foreach ($ids as $id) {
    if (get_userdata($id) || get_user_meta($id)) { throw new RuntimeException('Fixture ID already exists; refusing to use it.'); }
}
$original = wp_get_current_user();
function fc_user($id) { $user = new WP_User(); $user->ID = $id; $user->data = (object) ['ID' => $id]; $GLOBALS['current_user'] = $user; }
function fc_request($method, $body = null, $nonce = null) { $r = new WP_REST_Request($method, '/roxy/v1/final-cut/save'); $r->set_header('X-WP-Nonce', $nonce ?? wp_create_nonce('wp_rest')); if ($body !== null) { $r->set_header('Content-Type', 'application/json'); $r->set_body(wp_json_encode($body)); } return $r; }
try {
    fc_check($game_class::valid_payload($payload), 'real engine save accepted');
    $premiere = $payload; $premiere['run']['difficulty'] = 'premiere';
    fc_check($game_class::valid_payload($premiere), 'Premiere rules-2 save accepted');
    $classic = $payload; unset($classic['run']['rules']);
    foreach (['guard','primed','dodgeTurn','procTurn','healTurn','meleeHits','resupplies','exposed','lastAction','lastCast','wardUsed','openingCast'] as $field) { unset($classic['run'][$field]); }
    fc_check($game_class::valid_payload($classic), 'classic save remains accepted without new rules fields');
    $affixed = $payload; $affixed['run']['equip']['weapon']['effect'] = 'echo';
    fc_check($game_class::valid_payload($affixed), 'known equipment effect accepted in matching slot');
    $affixed['run']['equip']['weapon']['effect'] = 'trench';
    fc_check(!$game_class::valid_payload($affixed), 'wardrobe effect rejected in weapon slot');
    $affixed['run']['equip']['weapon']['effect'] = 'unknown-effect';
    fc_check(!$game_class::valid_payload($affixed), 'unknown equipment effect rejected');
    $broken = $payload; $broken['run']['guard'] = 'yes';
    fc_check(!$game_class::valid_payload($broken), 'malformed combat status rejected');
    $bad = $payload; $bad['run']['grid'] = []; fc_check(!$game_class::valid_payload($bad), 'truncated map rejected');
    $bad = $payload; $bad['run']['enemies'][0]['intent'] = ['tiles' => 'broken']; fc_check(!$game_class::valid_payload($bad), 'malformed enemy intent rejected');
    $bad = $payload; $bad['run']['pending'] = ['type' => 'loot', 'item' => ['slot' => 'bad']]; fc_check(!$game_class::valid_payload($bad), 'malformed loot choice rejected');
    fc_user(0); $r = $game_class::load(fc_request('GET')); fc_check(is_wp_error($r) && $r->get_error_data()['status'] === 401, 'anonymous account read denied');
    $r = $game_class::save(fc_request('POST', ['revision'=>0, 'payload'=>$payload])); fc_check(is_wp_error($r), 'anonymous write denied');
    fc_user($ids[0]); $r = $game_class::load(fc_request('GET', null, 'invalid')); fc_check(is_wp_error($r) && $r->get_error_data()['status'] === 403, 'invalid nonce denied');
    $r = $game_class::load(fc_request('GET')); fc_check($r->get_data() === ['revision'=>0, 'payload'=>null], 'new account starts empty');
    $payload['run']['equip']['weapon']['name'] = "Director's \\ practical prop";
    $payload['run']['equip']['weapon']['effect'] = 'echo';
    $r = $game_class::save(fc_request('POST', ['revision'=>0, 'payload'=>$payload])); fc_check($r->get_status()===200 && $r->get_data()['revision']===1, 'first save acknowledged after persistence');
    wp_cache_delete($ids[0], 'user_meta');
    $r = $game_class::load(fc_request('GET')); fc_check($r->get_data()['payload']===$payload, 'exact map, inventory, strings and history roundtrip through database');
    fc_check(strpos($r->get_headers()['Cache-Control'], 'no-store')!==false, 'account read is private and non-cacheable');
    $r = $game_class::save(fc_request('POST', ['revision'=>0, 'payload'=>$payload])); fc_check($r->get_status()===409, 'stale browser cannot overwrite newer take');
    $r = $game_class::save(fc_request('POST', ['revision'=>1, 'payload'=>$payload])); fc_check($r->get_data()['revision']===2, 'next revision saved');
    fc_user($ids[1]); $r = $game_class::load(fc_request('GET')); fc_check($r->get_data()['payload']===null, 'second account cannot read first account save');
    $r = $game_class::save(fc_request('POST', ['revision'=>0, 'payload'=>$payload, 'userId'=>$ids[0]])); fc_check($r->get_status()===200, 'caller-supplied user ID ignored');
    fc_check(get_user_meta($ids[0], $game_class::META_KEY, true)['revision']===2, 'first account untouched by second account');
    $r = $game_class::save(fc_request('POST', ['revision'=>1, 'payload'=>$bad])); fc_check($r->get_status()===400, 'malformed write rejected');
    $r = $game_class::save(fc_request('POST', ['revision'=>1, 'payload'=>$payload, 'padding'=>str_repeat('x', $game_class::MAX_BYTES + 1000)])); fc_check($r->get_status()===413, 'oversized request rejected before database write');
    global $wpdb;
    $lock = 'roxy_fc_' . md5($wpdb->usermeta . ':' . $ids[1]);
    $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    fc_check((string)$other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lock))==='1', 'independent connection owns account lock');
    try { $r = $game_class::save(fc_request('POST', ['revision'=>1, 'payload'=>$payload])); fc_check($r->get_status()===503, 'competing connection receives retryable save-busy response'); }
    finally { $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock)); $other->close(); }
    $r = $game_class::save(fc_request('POST', ['revision'=>1, 'payload'=>$payload])); fc_check($r->get_status()===200, 'save succeeds after lock release');
    $server = rest_get_server();
    fc_check(isset($server->get_routes()['/roxy/v1/final-cut/save']), 'WordPress REST route registered');
    $r = rest_do_request(fc_request('GET')); fc_check($r->get_status()===200 && $r->get_data()['revision']===2, 'actual WordPress route dispatch loads caller save');
} finally {
    foreach ($ids as $id) { delete_user_meta($id, $game_class::META_KEY); }
    $GLOBALS['current_user'] = $original;
}
foreach ($ids as $id) { fc_check(!get_user_meta($id), 'fixture metadata cleaned'); }
echo "PASS {$checks} WordPress account-save checks. No user, score, prize or subscription records created.\n";
