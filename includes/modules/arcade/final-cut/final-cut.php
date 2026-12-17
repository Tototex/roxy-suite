<?php
/** Final Cut: isolated game route and account-owned, revisioned suspend saves. */
if (!defined('ABSPATH')) { exit; }

class Roxy_Final_Cut {
    const META_KEY = '_roxy_final_cut_v1';
    const MAX_BYTES = 512000;
    const BOARD_KEY = '_roxy_final_cut_board_v3';
    const TESTER_ID = 2; // Jason; other administrators do not receive testing tools.
    const TEST_ENABLED = '_roxy_final_cut_testing_enabled';
    const TEST_BACKUP = '_roxy_final_cut_testing_backup';

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'page']);
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function routes() {
        register_rest_route('roxy/v1', '/final-cut/save', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'load'], 'permission_callback' => [__CLASS__, 'permission']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'save'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('roxy/v1', '/final-cut/scores', [
            ['methods' => 'GET', 'callback' => [__CLASS__, 'scores'], 'permission_callback' => '__return_true'],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'post_score'], 'permission_callback' => [__CLASS__, 'permission']],
        ]);
        register_rest_route('roxy/v1', '/final-cut/testing', ['methods'=>'POST','callback'=>[__CLASS__,'testing'],'permission_callback'=>[__CLASS__,'testing_permission']]);
    }
    public static function can_test() { return get_current_user_id()===static::TESTER_ID && current_user_can('manage_options'); }
    public static function testing_permission($request) {
        $p=self::permission($request);if(is_wp_error($p))return $p;
        return static::can_test() ? true : new WP_Error('final_cut_test_owner','Testing tools are private.',['status'=>403]);
    }
    public static function testing($request) {
        $p=static::testing_permission($request);if(is_wp_error($p))return $p;
        $uid=get_current_user_id();$b=$request->get_json_params();if(!is_array($b))return self::response(['message'=>'Choose a testing command.'],400);$command=$b['command']??'';
        if(in_array($command,['enable','disable'],true)){
            $enabled=$command==='enable';update_user_meta($uid,static::TEST_ENABLED,$enabled?'1':'0');
            if((get_user_meta($uid,static::TEST_ENABLED,true)==='1')!==$enabled)return self::response(['message'=>'Testing setting could not be saved.'],503);
            return self::response(['enabled'=>$enabled]);
        }
        if($command==='restore'){
            $payload=json_decode(get_user_meta($uid,static::TEST_BACKUP,true),true);
            if(!self::valid_payload($payload))return self::response(['message'=>'No normal-take backup is available yet.'],404);
            update_user_meta($uid,static::TEST_ENABLED,'0');
            if(get_user_meta($uid,static::TEST_ENABLED,true)!=='0')return self::response(['message'=>'Testing could not be disabled.'],503);
            return self::response(['payload'=>$payload,'enabled'=>false]);
        }
        if($command!=='warp')return self::response(['message'=>'Choose a testing command.'],400);
        if(get_user_meta($uid,static::TEST_ENABLED,true)!=='1')return self::response(['message'=>'Enable testing tools first.'],403);
        $floor=$b['floor']??null;$payload=$b['payload']??null;
        if(!is_int($floor)||$floor<1||$floor>15||!self::valid_payload($payload)||!is_array($payload['run']??null)||strlen(wp_json_encode($payload))>self::MAX_BYTES)return self::response(['message'=>'Choose a floor from 1 to 15 and a valid take.'],400);
        if(empty($payload['run']['practice'])){
            update_user_meta($uid,static::TEST_BACKUP,wp_slash(wp_json_encode($payload)));
            wp_cache_delete($uid,'user_meta');
            if(json_decode(get_user_meta($uid,static::TEST_BACKUP,true),true)!==$payload)return self::response(['message'=>'Normal-take backup could not be verified. Warp canceled.'],503);
        }
        return self::response(['allowed'=>true,'floor'=>$floor,'runId'=>$payload['run']['runId']]);
    }

    public static function permission($request) {
        if (!is_user_logged_in()) {
            return new WP_Error('final_cut_login', 'Log in to save to your Roxy account.', ['status' => 401]);
        }
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) {
            return new WP_Error('final_cut_nonce', 'Login expired. Your device backup is kept.', ['status' => 403]);
        }
        return true;
    }

    private static function response($data, $status = 200) {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, private, max-age=0');
        $response->header('Vary', 'Cookie');
        return $response;
    }

    private static function stored($uid) {
        $stored = get_user_meta($uid, self::META_KEY, true);
        if (is_array($stored) && array_key_exists('payload_json', $stored)) {
            $payload = is_string($stored['payload_json']) ? json_decode($stored['payload_json'], true) : null;
            return ['revision' => (int) ($stored['revision'] ?? 0), 'payload' => $payload];
        }
        return $stored; // Earlier array saves remain readable.
    }

    public static function load($request) {
        $permission = self::permission($request);
        if (is_wp_error($permission)) { return $permission; }
        $stored = self::stored(get_current_user_id());
        return self::response([
            'revision' => is_array($stored) ? (int) ($stored['revision'] ?? 0) : 0,
            'payload' => is_array($stored) ? ($stored['payload'] ?? null) : null,
        ]);
    }

    public static function valid_payload($p) {
        if (!is_array($p) || ($p['version'] ?? null) !== 1 || !array_key_exists('run', $p)
            || !isset($p['meta'], $p['settings']) || !is_array($p['meta']) || !is_array($p['settings'])
            || !isset($p['settings']['sound']) || !is_bool($p['settings']['sound'])) { return false; }
        foreach (['runs', 'bestFloor', 'victories', 'stars'] as $key) {
            if (!isset($p['meta'][$key]) || !is_int($p['meta'][$key]) || $p['meta'][$key] < 0 || $p['meta'][$key] > 100000000) { return false; }
        }
        if (!isset($p['meta']['recorded']) || !is_array($p['meta']['recorded']) || count($p['meta']['recorded']) > 40) { return false; }
        foreach ($p['meta']['recorded'] as $id) { if (!is_string($id) || strlen($id) > 100) { return false; } }
        if (array_key_exists('music', $p['settings']) && !is_bool($p['settings']['music'])) { return false; }
        if (array_key_exists('records', $p['meta'])) {
            if (!is_array($p['meta']['records']) || count($p['meta']['records']) > 30) { return false; }
            foreach ($p['meta']['records'] as $r) { if (!self::valid_record($r)) { return false; } }
        }
        if (array_key_exists('recentRuns', $p['meta'])) {
            if (!is_array($p['meta']['recentRuns']) || count($p['meta']['recentRuns']) > 20) { return false; }
            foreach ($p['meta']['recentRuns'] as $r) { if (!self::valid_record($r)) { return false; } }
        }
        if (array_key_exists('classStats', $p['meta'])) {
            if (!is_array($p['meta']['classStats']) || count($p['meta']['classStats']) > 15) { return false; }
            foreach ($p['meta']['classStats'] as $key => $r) {
                if (!preg_match('/^(stunt|illusion|noir|scream|director):(matinee|standard|premiere)$/D', (string) $key) || !is_array($r)) { return false; }
                foreach (['runs','wins','bestFloor','bestCleared','bestScore','fastestWin'] as $k) {
                    if (!is_int($r[$k] ?? null) || $r[$k] < 0 || $r[$k] > ($k==='bestScore'?350000000:100000000)) { return false; }
                }
            }
        }
        if ($p['run'] === null) { return true; }
        return self::valid_run($p['run']);
    }

    private static function valid_run($s, $cached = false) {
        $modern = is_array($s) && ($s['rules'] ?? 1) >= 2;
        $current = is_array($s) && ($s['rules'] ?? 1) >= 3;
        $expedition = is_array($s) && ($s['rules'] ?? 1) >= 4;
        if (isset($s['rules']) && !in_array($s['rules'], [1,2,3,4], true)) { return false; }
        if (!is_array($s) || ($s['version'] ?? null) !== 1 || !in_array($s['classId'] ?? '', ['stunt','illusion','noir','scream','director'], true)
            || !in_array($s['difficulty'] ?? '', $modern ? ['standard','matinee','premiere'] : ['standard','matinee'], true) || ($s['w'] ?? 0) !== 35 || ($s['h'] ?? 0) !== 25
            || !is_int($s['floor'] ?? null) || $s['floor'] < 1 || $s['floor'] > 15) { return false; }
        foreach (['grid', 'seen'] as $key) {
            if (!isset($s[$key]) || !is_array($s[$key]) || count($s[$key]) !== 875) { return false; }
            foreach ($s[$key] as $v) { if ($v !== 0 && $v !== 1) { return false; } }
        }
        if (array_key_exists('practice', $s) && !is_bool($s['practice'])) { return false; }
        if (array_key_exists('unscoredKills', $s) && (!is_int($s['unscoredKills']) || $s['unscoredKills'] < 0 || $s['unscoredKills'] > ($s['kills'] ?? -1))) { return false; }
        if (array_key_exists('reinforcements', $s)) {
            if (!is_array($s['reinforcements']) || count($s['reinforcements']) > 15 || array_keys($s['reinforcements']) !== array_keys(array_values($s['reinforcements']))) { return false; }
            $floors = [];
            foreach ($s['reinforcements'] as $c) {
                if (!is_array($c) || !is_int($c['floor'] ?? null) || $c['floor'] < 1 || $c['floor'] > 15 || isset($floors[$c['floor']])) { return false; }
                foreach (['turns','next','serial'] as $k) { if (!is_int($c[$k] ?? null) || $c[$k] < 0 || $c[$k] > 10000000000) { return false; } }
                if ($c['next'] <= $c['turns'] || $c['next'] - $c['turns'] > 30) { return false; }
                $floors[$c['floor']] = true;
            }
        }
        foreach (['hp','maxHp','mp','maxMp','atk','def','gold','potions','level','xp','nextXp','turn','rng','seed','kills','bosses','stars'] as $key) {
            if (!isset($s[$key]) || !is_int($s[$key]) || $s[$key] < 0 || $s[$key] > 10000000000) { return false; }
        }
        if ($s['hp'] > $s['maxHp'] || $s['mp'] > $s['maxMp'] || $s['level'] < 1 || $s['nextXp'] < 1) { return false; }
        foreach (['ended','won'] as $key) { if (!isset($s[$key]) || !is_bool($s[$key])) { return false; } }
        if ($modern) {
            foreach (['guard','primed','dodgeTurn','procTurn','healTurn','meleeHits','resupplies','exposed'] as $key) {
                if (!is_int($s[$key] ?? null) || $s[$key] < 0 || $s[$key] > 10000000000) { return false; }
            }
            if (!is_bool($s['wardUsed'] ?? null) || !is_bool($s['openingCast'] ?? null)
                || !in_array($s['lastAction'] ?? null, ['','step','melee','wait','resupply','buy','gear','potion','skill','spell'], true)
                || !in_array($s['lastCast'] ?? null, ['','skill','flare','freeze','mend','flash'], true)) { return false; }
        }
        if ($current) {
            foreach (['floorStart','floorKills','comboTurn'] as $key) {
                if (!is_int($s[$key] ?? null) || $s[$key] < 0 || $s[$key] > 10000000000) { return false; }
            }
            if ($s['floorStart'] > $s['turn'] || $s['floorKills'] > $s['kills'] || !is_array($s['sceneResults'] ?? null) || count($s['sceneResults']) > 15) { return false; }
            foreach ($s['sceneResults'] as $i => $r) {
                if (!is_array($r) || ($r['floor'] ?? null) !== $i + 1 || !is_int($r['turns'] ?? null) || $r['turns'] < 0
                    || !is_int($r['kills'] ?? null) || $r['kills'] < 0 || !is_bool($r['boss'] ?? null)) { return false; }
            }
        }
        $effects = ['breakaway'=>'weapon','echo'=>'weapon','arc'=>'weapon','ricochet'=>'weapon','blood'=>'weapon',
            'stunt'=>'wardrobe','trench'=>'wardrobe','mirror'=>'wardrobe','velvet'=>'wardrobe','quickchange'=>'wardrobe',
            'ghostlight'=>'charm','directors'=>'charm','golden'=>'charm','moonstone'=>'charm','rhythm'=>'charm'];
        $position = static function ($p) use ($s) {
            return is_array($p) && is_int($p['x'] ?? null) && is_int($p['y'] ?? null)
                && $p['x'] >= 0 && $p['x'] < 35 && $p['y'] >= 0 && $p['y'] < 25 && $s['grid'][$p['y'] * 35 + $p['x']] === 1;
        };
        if (!$position($s['player'] ?? null) || !is_int($s['player']['shield'] ?? null) || $s['player']['shield'] < 0) { return false; }
        foreach (['enemies' => 60, 'objects' => 100, 'rooms' => 15, 'spells' => 4, 'log' => 40] as $key => $limit) {
            if (!isset($s[$key]) || !is_array($s[$key]) || count($s[$key]) > $limit) { return false; }
        }
        foreach ($s['enemies'] as $e) {
            if (!$position($e) || !is_string($e['name'] ?? null) || strlen($e['name']) > 100 || !is_string($e['id'] ?? null)
                || !in_array($e['kind'] ?? '', ['paparazzi','shade','rat','ghoul','slime','sentinel','boss'], true)
                || !is_bool($e['boss'] ?? null) || !is_bool($e['alert'] ?? null)) { return false; }
            foreach (['hp','maxHp','atk','range','xp','stun','phase'] as $key) {
                if (!is_int($e[$key] ?? null) || $e[$key] < 0 || $e[$key] > 10000000000) { return false; }
            }
            if ($e['hp'] > $e['maxHp']) { return false; }
            if (isset($e['armor']) && (!is_int($e['armor']) || $e['armor'] < 0 || $e['armor'] > 50)) { return false; }
            if (isset($e['summoned']) && !is_bool($e['summoned'])) { return false; }
            if (isset($e['elite']) && (!$current || !in_array($e['elite'], ['projector','slasher'], true) || !is_int($e['cooldown'] ?? null) || $e['cooldown'] < 0 || $e['cooldown'] > 2 || $e['boss'])) { return false; }
            if (array_key_exists('stunWard', $e) && (!$current || !$e['boss'] || !is_bool($e['stunWard']))) { return false; }
            if (array_key_exists('tempo', $e) && (!$current || !in_array($e['tempo'], ['runner','duelist'], true) || isset($e['elite']) || $e['boss'] || $e['range'] !== 1)) { return false; }
            if (array_key_exists('reinforcement', $e) && (!is_bool($e['reinforcement']) || $e['boss'] || !empty($e['summoned']) || isset($e['elite']) || isset($e['tempo']))) { return false; }
            if (!empty($e['intent'])) {
                if (!is_array($e['intent']) || !is_string($e['intent']['label'] ?? null) || !is_array($e['intent']['tiles'] ?? null) || count($e['intent']['tiles']) > 25) { return false; }
                if (isset($e['intent']['delay']) && (!is_int($e['intent']['delay']) || $e['intent']['delay'] < 0 || $e['intent']['delay'] > 2)) { return false; }
                foreach ($e['intent']['tiles'] as $tile) { if (!$position($tile)) { return false; } }
                if (isset($e['intent']['landing']) && !$position($e['intent']['landing'])) { return false; }
            }
        }
        foreach ($s['objects'] as $o) {
            if (!$position($o) || !in_array($o['type'] ?? '', $current ? array_merge(['exit','chest','gold','potion','fountain','book','equipment','concession'], $expedition ? ['upstairs'] : []) : ['exit','chest','gold','potion','fountain','book','equipment'], true)) { return false; }
            if ($o['type'] === 'equipment') {
                $i = $o['item'] ?? null;
                if (!is_array($i) || !in_array($i['slot'] ?? '', ['weapon','wardrobe','charm'], true)
                    || !is_string($i['name'] ?? null) || strlen($i['name']) > 100 || !is_string($i['rarity'] ?? null) || strlen($i['rarity']) > 100
                    || !is_int($i['power'] ?? null) || $i['power'] < 0 || $i['power'] > 10000000000
                    || (array_key_exists('effect', $i) && (!is_string($i['effect']) || ($effects[$i['effect']] ?? '') !== $i['slot']))) { return false; }
            }
            if ($o['type'] === 'concession') {
                if (!is_array($o['sold'] ?? null) || count($o['sold']) > 4 || count(array_unique($o['sold'], SORT_REGULAR)) !== count($o['sold'])) { return false; }
                foreach ($o['sold'] as $sold) { if (!is_string($sold) || !in_array($sold, ['tonic','soda','meal','prop'], true)) { return false; } }
                $i = $o['item'] ?? null;
                if (!is_array($i) || !in_array($i['slot'] ?? '', ['weapon','wardrobe','charm'], true) || !is_string($i['name'] ?? null) || strlen($i['name']) > 100
                    || !is_string($i['rarity'] ?? null) || !is_int($i['power'] ?? null) || $i['power'] < 0 || (isset($i['effect']) && (!is_string($i['effect']) || ($effects[$i['effect']] ?? '') !== $i['slot']))) { return false; }
            }
        }
        if (array_key_exists('quickSpell', $s) && (!is_string($s['quickSpell']) || ($s['quickSpell'] !== 'skill' && !in_array($s['quickSpell'], $s['spells'], true)))) { return false; }
        foreach ($s['spells'] as $spell) { if (!in_array($spell, ['flare','freeze','mend','flash'], true)) { return false; } }
        foreach (['weapon','wardrobe','charm'] as $slot) {
            $item = $s['equip'][$slot] ?? null;
            if (!is_array($item) || !is_string($item['name'] ?? null) || strlen($item['name']) > 100 || !is_string($item['rarity'] ?? null) || strlen($item['rarity']) > 100 || !is_int($item['power'] ?? null) || $item['power'] < 0) { return false; }
            if (isset($item['effect']) && (!is_string($item['effect']) || ($effects[$item['effect']] ?? '') !== $slot)) { return false; }
        }
        if (array_key_exists('inventory', $s)) {
            if (!is_array($s['inventory']) || array_keys($s['inventory']) !== array_keys(array_values($s['inventory'])) || count($s['inventory']) > 12) { return false; }
            foreach ($s['inventory'] as $i) {
                if (!is_array($i) || !in_array($i['slot'] ?? '', ['weapon','wardrobe','charm'], true)
                    || !is_string($i['name'] ?? null) || strlen($i['name']) > 100 || !is_string($i['rarity'] ?? null) || strlen($i['rarity']) > 100
                    || !is_int($i['power'] ?? null) || $i['power'] < 0 || $i['power'] > 10000000000
                    || (array_key_exists('effect', $i) && (!is_string($i['effect']) || ($effects[$i['effect']] ?? '') !== $i['slot']))) { return false; }
            }
        }
        foreach (['power','vitality','arcana'] as $key) { if (!is_int($s['talents'][$key] ?? null) || $s['talents'][$key] < 0) { return false; } }
        foreach ($s['log'] as $l) { if (!is_array($l) || !is_string($l['text'] ?? null) || strlen($l['text']) > 600 || !in_array($l['type'] ?? '', ['info','good','danger','scene'], true) || !is_int($l['turn'] ?? null) || $l['turn'] < 0) { return false; } }
        if (!empty($s['pending'])) {
            $pending = $s['pending'];
            if (!is_array($pending) || !in_array($pending['type'] ?? '', ['talent','loot'], true)) { return false; }
            if ($pending['type'] === 'loot') {
                $item = $pending['item'] ?? null;
                if (!is_array($item) || !in_array($item['slot'] ?? '', ['weapon','wardrobe','charm'], true) || !is_string($item['name'] ?? null)
                    || strlen($item['name']) > 100 || !is_string($item['rarity'] ?? null) || !is_int($item['power'] ?? null) || $item['power'] < 0) { return false; }
                if (isset($item['effect']) && (!is_string($item['effect']) || ($effects[$item['effect']] ?? '') !== $item['slot'])) { return false; }
            }
        }
        if ($expedition) {
            foreach (['sceneTurns','sceneKills','deepest'] as $key) {
                if (!is_int($s[$key] ?? null) || $s[$key] < 0 || $s[$key] > 10000000000) { return false; }
            }
            if (!$position($s['entry'] ?? null) || $s['deepest'] < 1 || $s['deepest'] > 15 || $s['floor'] > $s['deepest']) { return false; }
            $exits = 0; $upstairs = 0;
            foreach ($s['objects'] as $o) {
                if ($o['type'] === 'exit') { $exits++; }
                if ($o['type'] === 'upstairs') {
                    $upstairs++;
                    if ($o['x'] !== $s['entry']['x'] || $o['y'] !== $s['entry']['y']) { return false; }
                }
            }
            if ($exits !== 1 || $upstairs !== ($s['floor'] > 1 ? 1 : 0)) { return false; }
            if (!$cached) {
                if (!is_array($s['floors'] ?? null) || count($s['floors']) !== $s['deepest'] - 1 || count($s['sceneResults']) !== ($s['won'] ? 15 : $s['deepest'] - 1)) { return false; }
                $room_keys = ['floor','grid','seen','rooms','enemies','objects','entry','sceneTurns','sceneKills','wardUsed','openingCast'];
                $rooms = [$s['floor'] => $s]; $turns = $s['sceneTurns']; $kills = $s['sceneKills'];
                foreach ($s['floors'] as $room) {
                    if (!is_array($room) || count($room) !== count($room_keys) || array_diff($room_keys, array_keys($room))
                        || !is_array($room['entry']) || !is_int($room['floor']) || $room['floor'] < 1 || $room['floor'] > $s['deepest'] || isset($rooms[$room['floor']])) { return false; }
                    $copy = array_merge($s, $room); $copy['player'] = array_merge($room['entry'], ['shield' => 0]);
                    if (!self::valid_run($copy, true)) { return false; }
                    $rooms[$room['floor']] = $room; $turns += $room['sceneTurns']; $kills += $room['sceneKills'];
                }
                for ($f = 1; $f <= $s['deepest']; $f++) {
                    if (!isset($rooms[$f])) { return false; }
                    if (isset($s['sceneResults'][$f-1])) {
                        $r = $s['sceneResults'][$f-1];
                        if ($r['turns'] !== $rooms[$f]['sceneTurns'] || $r['kills'] !== $rooms[$f]['sceneKills'] || $r['boss'] !== ($f % 5 === 0)) { return false; }
                    }
                }
                if ($turns !== $s['turn'] || $kills !== $s['kills']) { return false; }
            }
        }
        return is_string($s['runId'] ?? null) && strlen($s['runId']) <= 100;
    }

    public static function valid_record($r) {
        if (!is_array($r) || !is_string($r['runId'] ?? null) || strlen($r['runId']) > 100
            || !in_array($r['classId'] ?? '', ['stunt','illusion','noir','scream','director'], true)
            || !in_array($r['difficulty'] ?? '', ['matinee','standard','premiere'], true) || !is_bool($r['won'] ?? null)) { return false; }
        foreach (['score','kills','turns','floor','cleared'] as $k) {
            if (!is_int($r[$k] ?? null) || $r[$k] < 0 || $r[$k] > ($k==='score'?350000000:100000000)) { return false; }
        }
        return $r['floor'] <= 15 && $r['cleared'] <= 15 && (!array_key_exists('practice', $r) || is_bool($r['practice'])) && (!array_key_exists('scoringVersion',$r) || $r['scoringVersion']===2);
    }

    public static function score_multiplier($difficulty) { return ['matinee'=>1,'standard'=>2,'premiere'=>3.5][$difficulty] ?? 1; }
    public static function upgrade_score($r) {
        if (($r['scoringVersion'] ?? 0) !== 2) { $r['score']=(int) round($r['score'] * self::score_multiplier($r['difficulty'])); $r['scoringVersion']=2; }
        return $r;
    }

    // Derive community points from the persisted final take, never a submitted score number.
    // This is a casual board for browser runs, not an authoritative anti-cheat system or prize board.
    public static function score_record($s) {
        if (!is_array($s) || !empty($s['practice']) || empty($s['ended']) || !in_array($s['rules'] ?? 1, [1,2,3,4], true)
            || $s['kills'] > 10000 || $s['bosses'] > 3 || $s['turn'] > 50000) { return false; }
        if (($s['rules'] ?? 1) < 3) {
            $cleared = $s['won'] ? 15 : $s['floor'] - 1;
            return ['runId'=>$s['runId'],'classId'=>$s['classId'],'difficulty'=>$s['difficulty'],
                'score'=>(int) round((($s['kills']-($s['unscoredKills']??0))*100+$s['bosses']*750+$cleared*400+($s['won']?5000:0))*self::score_multiplier($s['difficulty'])),'scoringVersion'=>2,
                'kills'=>$s['kills'],'turns'=>$s['turn'],'floor'=>$s['floor'],'cleared'=>$cleared,'won'=>$s['won']];
        }
        if (!is_array($s['sceneResults'] ?? null)) { return false; }
        $cleared = count($s['sceneResults']);
        if ($cleared !== ($s['won'] ? 15 : (($s['rules'] ?? 0) >= 4 ? $s['deepest'] : $s['floor']) - 1)) { return false; }
        $pace = 0; $turns = 0; $kills = 0;
        foreach ($s['sceneResults'] as $i => $r) {
            if ($r['floor'] !== $i + 1 || $r['turns'] < 1 || $r['turns'] > 50000 || $r['kills'] > 10000
                || $r['boss'] !== (($i + 1) % 5 === 0)) { return false; }
            $pace += max(0, 180 - $r['turns']) * 8; $turns += $r['turns']; $kills += $r['kills'];
        }
        if ($turns > $s['turn'] || $kills > $s['kills'] || ($s['won'] && ($s['bosses'] !== 3 || $kills !== $s['kills'] || $turns !== $s['turn']))) { return false; }
        return ['runId' => $s['runId'], 'classId' => $s['classId'], 'difficulty' => $s['difficulty'],
            'score' => (int) round((($s['kills']-($s['unscoredKills']??0)) * 100 + $s['bosses'] * 750 + $cleared * 400 + $pace + ($s['won'] ? 5000 : 0))*self::score_multiplier($s['difficulty'])), 'scoringVersion'=>2,
            'kills' => $s['kills'], 'turns' => $s['turn'], 'floor' => $s['deepest'] ?? $s['floor'], 'cleared' => $cleared, 'won' => $s['won']];
    }

    public static function scores($request) {
        $mode = $request->get_param('difficulty') ?: 'standard';
        if (!in_array($mode, ['matinee','standard','premiere'], true)) { return self::response(['message' => 'Choose a screening.'], 400); }
        $rows = get_option(static::BOARD_KEY, []);
        $rows = is_array($rows) ? $rows : [];
        $scores = [];
        foreach ($rows as $r) {
            if (($r['difficulty'] ?? '') !== $mode) { continue; }
            $r=self::upgrade_score($r);
            unset($r['uid'], $r['runId']); $scores[] = $r;
        }
        return self::response(['scores' => array_slice($scores, 0, 10), 'difficulty' => $mode]);
    }

    public static function post_score($request) {
        global $wpdb;
        $permission = self::permission($request);
        if (is_wp_error($permission)) { return $permission; }
        $uid = get_current_user_id();
        wp_cache_delete($uid, 'user_meta');
        $stored = self::stored($uid);
        $payload = $stored['payload'] ?? null;
        $body = $request->get_json_params();
        if (!self::valid_payload($payload) || !is_array($body) || ($body['runId'] ?? '') !== ($payload['run']['runId'] ?? null)
            || !($record = self::score_record($payload['run']))) { return self::response(['message' => 'Save a take finished by death or victory to this account first.'], 400); }
        $lock = 'roxy_fc_board_' . md5(static::BOARD_KEY);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== '1') { return self::response(['message' => 'Board busy. Please retry.'], 503); }
        try {
            $rows = get_option(static::BOARD_KEY, []); $rows = is_array($rows) ? $rows : [];
            $rows=array_map([self::class,'upgrade_score'],$rows);
            // One personal best per account, class and difficulty bounds spam and preserves variety.
            $old = array_values(array_filter($rows, static function ($r) use ($uid, $record) {
                return ($r['uid'] ?? 0) === $uid && $r['classId'] === $record['classId'] && $r['difficulty'] === $record['difficulty'];
            }));
            if (!$old || $record['score'] > $old[0]['score'] || ($record['score'] === $old[0]['score'] && $record['turns'] < $old[0]['turns'])) {
                $rows = array_values(array_filter($rows, static function ($r) use ($uid, $record) {
                    return !(($r['uid'] ?? 0) === $uid && $r['classId'] === $record['classId'] && $r['difficulty'] === $record['difficulty']);
                }));
                $record['uid'] = $uid;
                $record['player'] = mb_substr(sanitize_text_field(wp_get_current_user()->display_name ?: 'Roxy player'), 0, 40);
                $rows[] = $record;
                usort($rows, static function ($a, $b) { return ($b['score'] <=> $a['score']) ?: ($a['turns'] <=> $b['turns']); });
                $keep = [];
                foreach (['matinee','standard','premiere'] as $mode) {
                    $keep = array_merge($keep, array_slice(array_values(array_filter($rows, static function ($r) use ($mode) { return $r['difficulty'] === $mode; })), 0, 10));
                }
                $ok = update_option(static::BOARD_KEY, $keep, false);
                if (!$ok && get_option(static::BOARD_KEY) !== $keep) { return self::response(['message' => 'Board could not be saved. Please retry.'], 503); }
            }
        } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
        $request->set_param('difficulty', $record['difficulty']);
        return static::scores($request);
    }

    public static function save($request) {
        global $wpdb;
        $permission = self::permission($request);
        if (is_wp_error($permission)) { return $permission; }
        if (strlen($request->get_body()) > self::MAX_BYTES) { return self::response(['message' => 'Save is too large.'], 413); }
        $body = $request->get_json_params();
        if (!is_array($body) || !is_int($body['revision'] ?? null) || $body['revision'] < 0 || !self::valid_payload($body['payload'] ?? null)) {
            return self::response(['message' => 'Not a compatible Final Cut save.'], 400);
        }
        $uid = get_current_user_id();
        // Named lock covers both first insert and subsequent revisions across independent connections.
        $lock = 'roxy_fc_' . md5($wpdb->usermeta . ':' . $uid);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== '1') {
            return self::response(['message' => 'Save busy. Device backup kept; retry Save.'], 503);
        }
        try {
            wp_cache_delete($uid, 'user_meta');
            $old = self::stored($uid);
            $revision = is_array($old) ? (int) ($old['revision'] ?? 0) : 0;
            if ($revision !== $body['revision']) { return self::response(['message' => 'Another tab or device saved a different take.'], 409); }
            $next = ['revision' => $revision + 1, 'payload' => $body['payload']];
            // JSON escapes Unicode before PHP serializes the envelope. This also survives
            // legacy database connections that replace non-ASCII text inside serialized strings.
            $json = wp_json_encode($next['payload']);
            if (!is_string($json) || !update_user_meta($uid, self::META_KEY, wp_slash(['revision' => $next['revision'], 'payload_json' => $json]))) {
                return self::response(['message' => 'Save failed. Device backup kept.'], 503);
            }
            wp_cache_delete($uid, 'user_meta');
            if (self::stored($uid) !== $next) { return self::response(['message' => 'Save verification failed. Device backup kept.'], 503); }
            return self::response(['ok' => true, 'revision' => $next['revision']]);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function page() {
        if (!isset($_GET['roxy_game']) || !is_string($_GET['roxy_game']) || $_GET['roxy_game'] !== 'final-cut' || !is_singular()) { return; }
        global $post;
        if (!$post || !has_shortcode($post->post_content, 'roxy_arcade')) { return; }
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        $url = plugin_dir_url(__FILE__);
        $game_url = add_query_arg('roxy_game', 'final-cut', get_permalink());
        $config = [
            'restUrl' => esc_url_raw(rest_url('roxy/v1/final-cut/save')),
            'boardUrl' => esc_url_raw(rest_url('roxy/v1/final-cut/scores')),
            'nonce' => wp_create_nonce('wp_rest'),
            'userId' => get_current_user_id(),
            'canTest' => static::can_test(),
            'testingEnabled' => static::can_test() && get_user_meta(get_current_user_id(),static::TEST_ENABLED,true)==='1',
            'testingUrl' => static::can_test() ? esc_url_raw(rest_url('roxy/v1/final-cut/testing')) : '',
            'loginUrl' => wp_login_url($game_url),
            'arcadeUrl' => get_permalink(),
        ];
        $html = file_get_contents(__DIR__ . '/index.html');
        foreach (['style.css','icon.svg','engine.js','art.js','music.js','input.js','app.js'] as $asset) {
            $version = (string) filemtime(__DIR__ . '/' . $asset);
            $html = str_replace('"' . $asset . '"', '"' . esc_url($url . $asset . '?v=' . $version) . '"', $html);
        }
        $config_json = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $html = str_replace('<div id="app">', '<script>window.ROXY_FINAL_CUT=' . $config_json . ';</script><div id="app">', $html);
        echo $html; // Static, controlled template; dynamic values above use URL escaping / JSON hex encoding.
        exit;
    }
}
Roxy_Final_Cut::init();
