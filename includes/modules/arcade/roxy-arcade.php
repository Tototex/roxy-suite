<?php
/**
 * Plugin Name: Roxy Arcade
 * Description: Modular arcade with multiple games, per-game + combined leaderboards, guest play, login-required score saving, and monthly prize via WooCommerce Subscriptions.
 * Version: 0.4.7
 * Author: Newport Roxy (AI Team)
 * Update URI: https://github.com/Tototex/roxy-arcade
 */

if (!defined('ABSPATH')) exit;

define('ROXY_ARCADE_VERSION', '0.4.7');

class Roxy_Arcade {
  private static $active_award_locks = [];
  const DB_VERSION = '1.0';
  const TABLE_KEY  = 'roxy_arcade_scores';

  // Options
  const OPTION_DBV = 'roxy_arcade_db_version';
  const OPTION_REWARDS_ENABLED = 'roxy_arcade_rewards_enabled';
  const OPTION_AUTO_FULFILL_REWARDS = 'roxy_arcade_auto_fulfill_rewards';
  const OPTION_LAST_AWARDED_MONTH = 'roxy_arcade_last_awarded_month';
  const OPTION_LAST_WINNER_USER_ID = 'roxy_arcade_last_winner_user_id';
  const OPTION_LAST_WINNER_SUB_ID  = 'roxy_arcade_last_winner_sub_id';
  const OPTION_AWARD_TIME = 'roxy_arcade_award_time_local';
  const OPTION_LAST_REVIEW_CANDIDATE = 'roxy_arcade_last_review_candidate';
  const SCORE_RATE_WINDOW = 300;
  const SCORE_RATE_LIMIT = 10;

  // Prize product SKU
  const SKU_PRIZE = 'SUB002';

  // Monthly award schedule time (site timezone)
  const AWARD_HOUR = 9;
  const AWARD_MIN  = 0;

  public static function init() {
    add_action('init', [__CLASS__, 'register_shortcode']);
    add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
    add_action('rest_api_init', [__CLASS__, 'register_routes']);
    add_action('admin_menu', [__CLASS__, 'admin_menu']);

    add_action('roxy_arcade_monthly_award', [__CLASS__, 'award_monthly_winner_snapshot']);
  }

  public static function activate() {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE_KEY;
    $charset = $wpdb->get_charset_collate();

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql = "CREATE TABLE $table (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      user_id BIGINT UNSIGNED NOT NULL,
      game_key VARCHAR(64) NOT NULL,
      best_score BIGINT UNSIGNED NOT NULL DEFAULT 0,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY user_game (user_id, game_key),
      KEY game_score (game_key, best_score),
      KEY user_id (user_id)
    ) $charset;";

    dbDelta($sql);
    update_option(self::OPTION_DBV, self::DB_VERSION);

    if (get_option(self::OPTION_REWARDS_ENABLED, null) === null) {
      update_option(self::OPTION_REWARDS_ENABLED, 0); // OFF by default
    }
    if (get_option(self::OPTION_AUTO_FULFILL_REWARDS, null) === null) {
      update_option(self::OPTION_AUTO_FULFILL_REWARDS, 0);
    }

    update_option(self::OPTION_AWARD_TIME, sprintf('%02d:%02d (site timezone)', self::AWARD_HOUR, self::AWARD_MIN));
    self::schedule_next_award(true);
  }

  public static function deactivate() {
    $ts = wp_next_scheduled('roxy_arcade_monthly_award');
    while ($ts) {
      wp_unschedule_event($ts, 'roxy_arcade_monthly_award');
      $ts = wp_next_scheduled('roxy_arcade_monthly_award');
    }
  }

  private static function schedule_next_award($force = false) {
    $existing = wp_next_scheduled('roxy_arcade_monthly_award');
    if ($existing && !$force) return;

    if ($existing && $force) {
      wp_unschedule_event($existing, 'roxy_arcade_monthly_award');
    }

    $tz = wp_timezone();
    $run = new DateTime('first day of next month', $tz);
    $run->setTime(self::AWARD_HOUR, self::AWARD_MIN, 0);

    wp_schedule_single_event($run->getTimestamp(), 'roxy_arcade_monthly_award');
  }

  public static function enqueue_assets() {
    if (!is_singular()) return;
    global $post;
    if (!$post || stripos($post->post_content, '[roxy_arcade]') === false) return;

    $ver = ROXY_ARCADE_VERSION;

    wp_enqueue_style('roxy-arcade', plugin_dir_url(__FILE__) . 'assets/roxy-arcade.css', [], $ver);

    // Game files (each registers itself into window.ROXY_ARCADE_GAMES)
    wp_enqueue_script('roxy-arcade-game-marquee',   plugin_dir_url(__FILE__) . 'assets/games/marquee-dash.js', [], $ver, true);
    wp_enqueue_script('roxy-arcade-game-popcorn',   plugin_dir_url(__FILE__) . 'assets/games/popcorn-panic.js', [], $ver, true);
    wp_enqueue_script('roxy-arcade-game-projector', plugin_dir_url(__FILE__) . 'assets/games/projector-defender.js', [], $ver, true);

    // Main loader last
    wp_enqueue_script(
      'roxy-arcade',
      plugin_dir_url(__FILE__) . 'assets/roxy-arcade.js',
      ['roxy-arcade-game-marquee', 'roxy-arcade-game-popcorn', 'roxy-arcade-game-projector'],
      $ver,
      true
    );

    wp_localize_script('roxy-arcade', 'ROXY_ARCADE', [
      'restUrl' => esc_url_raw(rest_url('roxy/v1')),
      'nonce'   => wp_create_nonce('wp_rest'),
      'isLoggedIn' => is_user_logged_in(),
      'loginUrl' => wp_login_url(get_permalink()),
      'awardRuleText' => (int) get_option(self::OPTION_REWARDS_ENABLED, 0) === 1
        ? 'Monthly leaders are candidates for manager review, not guaranteed prize winners.'
        : 'Prize awards are currently disabled.',
    ]);
  }

  public static function register_shortcode() {
    add_shortcode('roxy_arcade', [__CLASS__, 'render_shortcode']);
  }

  public static function render_shortcode() {
    ob_start(); ?>
    <section aria-label="Final Cut dungeon game" style="border:1px solid #ad925d;background:#15242d;color:#efe7d4;padding:24px;margin-bottom:24px;border-radius:8px;display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap">
      <div><span style="font:11px monospace;letter-spacing:2px;color:#e0bc78">NEW / PLAYABLE PROTOTYPE</span><h2 style="font:32px Georgia,serif;color:#efe7d4;margin:8px 0">Final Cut: The Midnight Lot</h2><p style="margin:0;color:#b7c7c8">Five classes. Fifteen haunted movie sets. A Hollywood dungeon crawler with account saves.</p></div>
      <a style="background:#e0bc78;color:#17232a;padding:14px 22px;border-radius:5px;font-weight:bold;text-decoration:none" href="<?php echo esc_url(add_query_arg('roxy_game', 'final-cut', get_permalink())); ?>">Enter the backlot →</a>
    </section>
    <div class="roxy-arcade">
      <div class="roxy-arcade__left">
        <div class="roxy-arcade__header">
          <h2 class="roxy-title">Roxy Arcade</h2>
          <div class="roxy-subtitle" id="roxyAwardRule"></div>
        </div>

        <div class="roxy-arcade__tabs" id="roxyArcadeTabs"></div>

        <div class="roxy-arcade__status" id="roxyArcadeStatus"></div>

        <div class="roxy-arcade__canvasWrap">
          <canvas id="roxyArcadeCanvas" width="900" height="520"></canvas>
        </div>

        <div class="roxy-arcade__controls">
          <button id="roxyStartBtn" class="roxy-btn">Start / Submit</button>
          <button id="roxyRestartBtn" class="roxy-btn roxy-btn--ghost">Restart</button>
          <span class="roxy-hint">Desktop: arrows / mouse. Mobile: drag / tap.</span>
        </div>

        <div class="roxy-arcade__guestNote">
          <?php if (!is_user_logged_in()): ?>
            <div class="roxy-alert">
              You’re playing as <strong>Guest</strong>. Scores won’t save unless you
              <a href="<?php echo esc_url(wp_login_url(get_permalink())); ?>">log in</a>.
            </div>
          <?php else: ?>
            <div class="roxy-alert roxy-alert--ok">
              Logged in. Your best scores will save.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="roxy-arcade__right">
        <div class="roxy-card">
          <h3>🏆 Combined Top Scores</h3>
          <div id="roxyCombinedBoard" class="roxy-board">Loading…</div>
        </div>

        <div class="roxy-card">
          <h3>🎮 This Game Top Scores</h3>
          <div id="roxyGameBoard" class="roxy-board">Loading…</div>
        </div>

        <div class="roxy-card">
          <h3>👑 Current Leader</h3>
          <div id="roxyChampion" class="roxy-board">Loading…</div>
          <div class="roxy-small">
            <?php if ((int) get_option(self::OPTION_REWARDS_ENABLED, 0) === 1): ?>
              Potential prize: 1 billing period free of <strong>Friends of The Roxy</strong> (SKU: <?php echo esc_html(self::SKU_PRIZE); ?>), subject to manager verification and approval. A leaderboard score does not guarantee a prize.
            <?php else: ?>
              Prize awards are currently disabled. Enjoy the games and leaderboards.
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <?php
    return ob_get_clean();
  }

  public static function register_routes() {
    register_rest_route('roxy/v1', '/leaderboards', [
      'methods' => 'GET',
      'callback' => [__CLASS__, 'rest_get_leaderboards'],
      'permission_callback' => '__return_true',
    ]);

    register_rest_route('roxy/v1', '/score', [
      'methods' => 'POST',
      'callback' => [__CLASS__, 'rest_post_score'],
      'permission_callback' => function() { return true; },
    ]);
  }

  private static function table() {
    global $wpdb;
    return $wpdb->prefix . self::TABLE_KEY;
  }

  private static function allowed_games() {
    return ['marquee', 'popcorn', 'projector'];
  }

  private static function public_name_from_user($user) {
    if (!$user) return 'Player';

    $first = trim((string) get_user_meta($user->ID, 'first_name', true));
    $last  = trim((string) get_user_meta($user->ID, 'last_name', true));

    if ($first === '') {
      $parts = preg_split('/\s+/', trim((string) $user->display_name));
      $first = $parts[0] ?? 'Player';
      if ($last === '' && count($parts) > 1) $last = $parts[count($parts) - 1];
    }

    $initial = ($last !== '') ? strtoupper(substr($last, 0, 1)) . '.' : '';
    return trim($first . ' ' . $initial);
  }

  public static function rest_get_leaderboards(WP_REST_Request $req) {
    $game = sanitize_key($req->get_param('game'));
    if ($game === '') $game = 'marquee';

    $combined = self::get_combined_top10();
    $gameScores = self::get_game_top10($game);
    if (!is_array($combined) || !is_array($gameScores)) {
      return new WP_REST_Response(['ok' => false, 'message' => 'Leaderboard data is temporarily unavailable. Please try again later.'], 503);
    }
    $champion = self::champion_from_combined($combined);

    return new WP_REST_Response([
      'combined' => $combined,
      'game' => $gameScores,
      'champion' => $champion,
      'rewardsEnabled' => (int) get_option(self::OPTION_REWARDS_ENABLED, 0),
      'lastAwardedMonth' => (string) get_option(self::OPTION_LAST_AWARDED_MONTH, ''),
    ], 200);
  }

  public static function rest_post_score(WP_REST_Request $req) {
    $nonce = $req->get_header('X-WP-Nonce');
    if (!wp_verify_nonce($nonce, 'wp_rest')) {
      return new WP_REST_Response(['ok' => false, 'message' => 'Security check failed. Refresh and try again.'], 403);
    }

    $game = sanitize_key($req->get_param('game'));
    $score = absint($req->get_param('score'));

    if ($game === '' || !in_array($game, self::allowed_games(), true)) {
      return new WP_REST_Response(['ok' => false, 'message' => 'Unknown game.'], 400);
    }

    if (!is_user_logged_in()) {
      $combined = self::get_combined_top10();
      $gameScores = self::get_game_top10($game);
      if (!is_array($combined) || !is_array($gameScores)) {
        return new WP_REST_Response(['ok' => false, 'message' => 'Leaderboard data is temporarily unavailable. Please try again later.'], 503);
      }
      return new WP_REST_Response([
        'ok' => false,
        'guest' => true,
        'message' => 'Nice run! Log in to save your score and compete for the monthly prize.',
        'leaderboards' => [
          'combined' => $combined,
          'game' => $gameScores,
          'champion' => self::champion_from_combined($combined),
        ],
      ], 200);
    }

    $user_id = get_current_user_id();
    $rate = self::track_score_submission($user_id, $game);
    if (!empty($rate['blocked'])) {
      return new WP_REST_Response([
        'ok' => false,
        'message' => (string) ($rate['message'] ?? 'Too many score submissions. Please wait a few minutes and try again.'),
      ], 429);
    }

    if ($score > 9999999) $score = 9999999;

    if (!self::upsert_best_score($user_id, $game, $score)) {
      return new WP_REST_Response(['ok' => false, 'message' => 'Your score could not be saved. Please try again later.'], 503);
    }

    $combined = self::get_combined_top10();
    $gameScores = self::get_game_top10($game);
    if (!is_array($combined) || !is_array($gameScores)) {
      // The score write already succeeded. Do not return an error that might
      // encourage a duplicate submission; report saved state and omit stale boards.
      return new WP_REST_Response([
        'ok' => true,
        'message' => 'Score saved, but leaderboard data is temporarily unavailable.',
        'leaderboardUnavailable' => true,
      ], 200);
    }
    return new WP_REST_Response([
      'ok' => true,
      'message' => 'Score saved!',
      'leaderboards' => [
        'combined' => $combined,
        'game' => $gameScores,
        'champion' => self::champion_from_combined($combined),
      ],
    ], 200);
  }

  private static function upsert_best_score($user_id, $game, $score) {
    global $wpdb;
    $table = self::table();

    // Zero never created a leaderboard entry in the original implementation.
    if ($score <= 0) return true;

    // One statement serializes competing writes on the unique user/game key.
    // Assign the timestamp before the score so equal/lower attempts keep the
    // original achievement time used to break per-game leaderboard ties.
    $result = $wpdb->query($wpdb->prepare(
      "INSERT INTO $table (user_id, game_key, best_score, updated_at)
       VALUES (%d, %s, %d, NOW())
       ON DUPLICATE KEY UPDATE
         updated_at = IF(VALUES(best_score) > best_score, VALUES(updated_at), updated_at),
         best_score = GREATEST(best_score, VALUES(best_score))",
      $user_id, $game, $score
    ));
    return $result !== false;
  }

  private static function get_game_top10($game) {
    global $wpdb;
    $table = self::table();

    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT user_id, best_score
       FROM $table
       WHERE game_key = %s
       ORDER BY best_score DESC, updated_at ASC
       LIMIT 10",
      $game
    ), ARRAY_A);

    if (!is_array($rows)) return null;
    foreach ($rows as $row) {
      if (!is_array($row) || !isset($row['user_id'], $row['best_score']) || !is_numeric($row['user_id']) || !is_numeric($row['best_score'])) return null;
    }

    return array_map(function($r){
      $u = get_user_by('id', (int)$r['user_id']);
      return [
        'name' => self::public_name_from_user($u),
        'score' => (int)$r['best_score'],
      ];
    }, $rows);
  }

  private static function get_combined_top10() {
    global $wpdb;
    $table = self::table();

    $rows = $wpdb->get_results(
      "SELECT user_id, SUM(best_score) AS total
       FROM $table
       GROUP BY user_id
       ORDER BY total DESC
       LIMIT 10",
      ARRAY_A
    );

    if (!is_array($rows)) return null;
    foreach ($rows as $row) {
      if (!is_array($row) || !isset($row['user_id'], $row['total']) || !is_numeric($row['user_id']) || !is_numeric($row['total'])) return null;
    }

    return array_map(function($r){
      $u = get_user_by('id', (int)$r['user_id']);
      return [
        'user_id' => (int)$r['user_id'],
        'name' => self::public_name_from_user($u),
        'score' => (int)$r['total'],
      ];
    }, $rows);
  }

  private static function champion_from_combined($combinedTop10) {
    if (empty($combinedTop10)) return ['user_id' => 0, 'name' => '—', 'score' => 0];
    $top = $combinedTop10[0];
    return [
      'user_id' => (int)($top['user_id'] ?? 0),
      'name' => (string)($top['name'] ?? '—'),
      'score' => (int)($top['score'] ?? 0),
    ];
  }

  private static function track_score_submission($user_id, $game) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : 'unknown';
    $key = 'roxy_arcade_rate_' . md5($user_id . '|' . $game . '|' . $ip);
    $now = time();
    $window_start = $now - self::SCORE_RATE_WINDOW;
    $history = get_transient($key);
    if (!is_array($history)) {
      $history = [];
    }

    $history = array_values(array_filter(array_map('intval', $history), static function ($timestamp) use ($window_start) {
      return $timestamp >= $window_start;
    }));

    $last = !empty($history) ? max($history) : 0;
    if ($last && ($now - $last) < 30) {
      return [
        'blocked' => true,
        'message' => 'Too fast - try again in a moment.',
      ];
    }

    if (count($history) >= self::SCORE_RATE_LIMIT) {
      return [
        'blocked' => true,
        'message' => 'Too many score submissions. Please wait a few minutes and try again.',
      ];
    }

    $history[] = $now;
    set_transient($key, $history, self::SCORE_RATE_WINDOW);

    return [
      'blocked' => false,
      'message' => '',
    ];
  }

  public static function award_monthly_winner_snapshot() {
    self::schedule_next_award(true);

    $enabled = (int) get_option(self::OPTION_REWARDS_ENABLED, 0);
    if (!$enabled) return;

    $tz = wp_timezone();
    $month = (new DateTime('now', $tz))->format('Y-m');
    $last = (string) get_option(self::OPTION_LAST_AWARDED_MONTH, '');
    if ($last === $month) return;

    $combined = self::get_combined_top10();
    if (empty($combined) || empty($combined[0]['user_id'])) return;

    // Browser-supplied scores are not proof of gameplay. Even a legacy enabled
    // auto-fulfillment option cannot bypass explicit manager review.
    self::queue_review_candidate($month, $combined[0]);
  }

  private static function award_once($month, $user_id) {
    global $wpdb;
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', (string) $month) || $user_id <= 0) return 0;
    $lock = self::acquire_award_lock($month);
    if (!$lock) return 0;
    try {
      return self::award_once_locked($month, $user_id, $lock);
    } finally {
      self::release_award_lock($lock);
    }
  }

  private static function award_once_locked($month, $user_id, array $lock) {
    global $wpdb;
    $key = 'roxy_arcade_award_claim_' . $month;
    $token = wp_generate_uuid4();
    $claim = ['state' => 'started', 'user_id' => (int) $user_id, 'subscription_id' => 0,
      'token' => $token, 'created_via' => 'roxy_arcade_prize_' . $token, 'started_at' => gmdate('c')];
    $expected = wp_json_encode($claim);
    if (!self::award_lock_is_owned($lock)) return 0;
    // Unique option_name is a durable claim, including across worker crashes.
    // Never automatically delete/retry an uncertain attempt or reset a completed one.
    $inserted = $wpdb->query($wpdb->prepare(
      "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
      $key, $expected
    ));
    if ($inserted === false || (property_exists($wpdb, 'last_error') && $wpdb->last_error !== '')) return 0;
    if ($inserted !== 1) {
      // wcs_create_subscription() saves its initial object before returning. If
      // the worker died before persisting the ID, attach only a unique
      // marker/customer match and leave it for manager review. Never resume
      // fulfillment or create a replacement on this path.
      wp_cache_delete($key, 'options');
      wp_cache_delete('notoptions', 'options');
      $stored = get_option($key, null);
      if (is_string($stored)) {
        $existing = json_decode($stored, true);
        if (is_array($existing)) {
          $existing_user_id = $existing['user_id'] ?? null;
          $existing_subscription_id = $existing['subscription_id'] ?? null;
          $existing_marker = $existing['created_via'] ?? null;
          $existing_token = $existing['token'] ?? null;
          if (in_array(($existing['state'] ?? ''), ['started', 'needs_review'], true)
            && (is_int($existing_user_id) || (is_string($existing_user_id) && ctype_digit($existing_user_id)))
            && (int) $existing_user_id === (int) $user_id
            && (is_int($existing_subscription_id) || (is_string($existing_subscription_id) && ctype_digit($existing_subscription_id)))
            && (int) $existing_subscription_id === 0
            && is_string($existing_marker)
            && preg_match('/^roxy_arcade_prize_[a-f0-9-]{36}$/D', $existing_marker)
            && is_string($existing_token)
            && $existing_marker === 'roxy_arcade_prize_' . $existing_token) {
            if (self::award_lock_is_owned($lock)) {
              self::recover_orphaned_prize_subscription($key, $stored, $existing, $user_id, $lock);
            }
          }
        }
      }
      return 0;
    }
    wp_cache_delete($key, 'options');
    wp_cache_delete('notoptions', 'options');
    $persist = static function ($subscription_id) use ($key, &$claim, &$expected, $lock) {
      if (!self::award_lock_is_owned($lock)) throw new RuntimeException('Prize award lock was lost before identity persistence');
      $next = $claim; $next['subscription_id'] = (int) $subscription_id;
      $claim = $next;
      if (!self::save_award_claim($key, $expected, $next)) throw new RuntimeException('Prize identity could not be recorded');
      $expected = wp_json_encode($next);
    };
    try {
      $sub_id = self::award_free_subscription_one_period($user_id, $claim['created_via'], $persist, $lock);
      if (!$sub_id) throw new RuntimeException('Prize preparation failed');
      if (!self::award_lock_is_owned($lock)) throw new RuntimeException('Prize award lock was lost before claim finalization');
      $next = $claim; $next['state'] = 'completed'; $next['completed_at'] = gmdate('c');
      if (!self::save_award_claim($key, $expected, $next)) return 0;
      return $sub_id;
    } catch (Throwable $error) {
      if (!self::award_lock_is_owned($lock)) return 0;
      $next = $claim; $next['state'] = 'needs_review';
      self::save_award_claim($key, $expected, $next);
      return 0;
    }
  }

  private static function award_lock_name($month) {
    global $wpdb;
    // Distinct WordPress installations can share one MySQL server. Scope the
    // mutex to the claim table as well as the award month.
    $database = defined('DB_NAME') ? (string) DB_NAME : '';
    $options_table = is_object($wpdb) && isset($wpdb->options) ? (string) $wpdb->options : 'options';
    return 'roxy_arcade_award_' . md5($database . '|' . $options_table . '|' . (string) $month);
  }

  private static function acquire_award_lock($month, $db = null) {
    global $wpdb;
    if (!$db) $db = $wpdb;
    if (!is_object($db) || !method_exists($db, 'get_var') || !method_exists($db, 'prepare')) return false;
    $name = self::award_lock_name($month);
    if (strlen($name) > 64) return false;
    $connection_key = self::award_lock_connection_key($db);
    try {
      $connection_id = $db->get_var('SELECT CONNECTION_ID()');
      if (!self::award_db_query_ok($db) || !is_numeric($connection_id) || (int) $connection_id <= 0) return false;
      $active = self::$active_award_locks[$name] ?? null;
      if (is_array($active) && (int) ($active['connection_id'] ?? 0) === (int) $connection_id) return false;
      $acquired = $db->get_var($db->prepare('SELECT GET_LOCK(%s, 0)', $name));
      if ((string) $acquired !== '1') return false;
      if (!self::award_db_query_ok($db)) {
        self::release_unidentified_award_lock($db, $name);
        return false;
      }
      $owner = $db->get_var($db->prepare('SELECT IS_USED_LOCK(%s)', $name));
      $current_connection_id = $db->get_var('SELECT CONNECTION_ID()');
      if (!self::award_db_query_ok($db) || !is_numeric($owner) || (int) $owner !== (int) $connection_id
        || !is_numeric($current_connection_id) || (int) $current_connection_id !== (int) $connection_id) {
        self::release_unidentified_award_lock($db, $name);
        return false;
      }
      self::$active_award_locks[$name] = ['connection_id' => (int) $connection_id, 'connection_key' => $connection_key];
      return ['name' => $name, 'connection_id' => (int) $connection_id, 'connection_key' => $connection_key, 'db' => $db];
    } catch (Throwable $error) {
      self::release_unidentified_award_lock($db, $name);
      return false;
    }
  }

  private static function award_db_query_ok($db) {
    return !property_exists($db, 'last_error') || $db->last_error === '';
  }

  private static function award_lock_connection_key($db) {
    return function_exists('spl_object_id') ? spl_object_id($db) : spl_object_hash($db);
  }

  private static function release_unidentified_award_lock($db, $name) {
    try {
      // The conditional runs on the same server connection as RELEASE_LOCK;
      // it cannot release a lock owned by another connection.
      $db->get_var($db->prepare('SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), RELEASE_LOCK(%s), 0)', $name, $name));
    } catch (Throwable $error) {
      // Connection close will release any lock that could not be identified.
    }
  }

  private static function award_lock_is_owned(array $lock) {
    $db = $lock['db'] ?? null;
    if (!is_object($db) || !isset($lock['name'], $lock['connection_id']) || !method_exists($db, 'get_var') || !method_exists($db, 'prepare')) return false;
    try {
      $owned = $db->get_var($db->prepare(
        'SELECT IF(CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = %d, 1, 0)',
        (int) $lock['connection_id'], $lock['name'], (int) $lock['connection_id']
      ));
      return self::award_db_query_ok($db) && (string) $owned === '1';
    } catch (Throwable $error) {
      return false;
    }
  }

  private static function release_award_lock(array $lock) {
    $name = $lock['name'] ?? '';
    $db = $lock['db'] ?? null;
    if (!is_object($db) || !isset($lock['connection_id'], $lock['connection_key'])
      || self::award_lock_connection_key($db) !== $lock['connection_key']) return;
    $active = self::$active_award_locks[$name] ?? null;
    if (!is_array($active) || (int) ($active['connection_id'] ?? 0) !== (int) $lock['connection_id']
      || ($active['connection_key'] ?? null) !== $lock['connection_key']) return;
    try {
      if (!method_exists($db, 'get_var') || !method_exists($db, 'prepare')) return;
      $current_connection_id = $db->get_var('SELECT CONNECTION_ID()');
      if (!self::award_db_query_ok($db) || !is_numeric($current_connection_id)) return;
      $owner = $db->get_var($db->prepare('SELECT IS_USED_LOCK(%s)', $name));
      if (!self::award_db_query_ok($db)) return;
      if (!is_numeric($owner) || (int) $owner !== (int) $lock['connection_id']) {
        // A successful server-side ownership check proves the original lock
        // is gone or belongs to another connection, so its local guard can go.
        unset(self::$active_award_locks[$name]);
        return;
      }
      if ((int) $current_connection_id !== (int) $lock['connection_id']) return;
      $released = $db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $name));
      if (!self::award_db_query_ok($db)) return;
      if ((string) $released === '1') {
        unset(self::$active_award_locks[$name]);
        return;
      }
      $owner_after_release = $db->get_var($db->prepare('SELECT IS_USED_LOCK(%s)', $name));
      if (self::award_db_query_ok($db) && (!is_numeric($owner_after_release)
        || (int) $owner_after_release !== (int) $lock['connection_id'])) {
        unset(self::$active_award_locks[$name]);
      }
    } catch (Throwable $error) {
      // Never issue an unguarded RELEASE_LOCK; the owning connection will
      // release it when closed if this guarded release cannot be completed.
    }
  }

  private static function save_award_claim($key, $expected, array $next) {
    global $wpdb;
    $saved = $wpdb->query($wpdb->prepare(
      "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
      wp_json_encode($next), $key, $expected
    ));
    wp_cache_delete($key, 'options');
    return $saved === 1;
  }

  private static function recover_orphaned_prize_subscription($key, $expected, array $claim, $user_id, array $lock) {
    if (!self::award_lock_is_owned($lock)) return false;
    if (!function_exists('wc_get_orders')) return false;
    try {
      $matches = wc_get_orders([
        'type' => 'shop_subscription',
        'status' => 'all',
        'created_via' => $claim['created_via'],
        'customer_id' => (int) $user_id,
        'limit' => 2,
        'return' => 'objects',
      ]);
    } catch (Throwable $error) {
      return false;
    }
    if (is_wp_error($matches) || !is_array($matches) || count($matches) !== 1) return false;
    $subscription = reset($matches);
    if (!is_object($subscription)
      || !method_exists($subscription, 'get_id')
      || !method_exists($subscription, 'get_type')
      || !method_exists($subscription, 'get_customer_id')
      || !method_exists($subscription, 'get_created_via')) return false;
    try {
      $id = $subscription->get_id();
      $matched_customer_id = $subscription->get_customer_id();
      if ((!is_int($id) && !(is_string($id) && ctype_digit($id)))
        || (int) $id <= 0
        || (!is_int($matched_customer_id) && !(is_string($matched_customer_id) && ctype_digit($matched_customer_id)))
        || $subscription->get_type() !== 'shop_subscription'
        || (int) $matched_customer_id !== (int) $user_id
        || $subscription->get_created_via() !== $claim['created_via']) return false;
    } catch (Throwable $error) {
      return false;
    }

    $recovered = $claim;
    $recovered['state'] = 'needs_review';
    $recovered['subscription_id'] = (int) $id;
    $recovered['recovered_at'] = gmdate('c');
    $recovered['review_reason'] = 'A pending prize subscription was recovered after an interrupted creation attempt; inspect it before taking any action.';
    if (!self::award_lock_is_owned($lock)) return false;
    return self::save_award_claim($key, $expected, $recovered);
  }

  private static function award_free_subscription_one_period($user_id, $created_via, $persist_identity = null, $lock = null) {
    if (!class_exists('WooCommerce')) return 0;
    if (!function_exists('wcs_create_subscription')) return 0;

    $product_id = wc_get_product_id_by_sku(self::SKU_PRIZE);
    if (!$product_id) return 0;

    $product = wc_get_product($product_id);
    if (!$product || !class_exists('WC_Subscriptions_Product') || !WC_Subscriptions_Product::is_subscription($product)) return 0;
    $period = WC_Subscriptions_Product::get_period($product);
    $interval = (int) WC_Subscriptions_Product::get_interval($product);
    if (!in_array($period, ['day', 'week', 'month', 'year'], true) || $interval < 1 || !get_user_by('id', $user_id)) return 0;
    if (!$lock || !self::award_lock_is_owned($lock)) throw new RuntimeException('Prize award lock was lost before subscription creation');

    $sub = wcs_create_subscription([
      'customer_id' => $user_id,
      'created_via' => $created_via,
      'status' => 'pending',
      'billing_period' => $period,
      'billing_interval' => $interval,
      'start_date' => gmdate('Y-m-d H:i:s'),
    ]);

    if (is_wp_error($sub) || !$sub) return 0;

    // Record the pending subscription before configuring or activating it.
    if ($persist_identity) $persist_identity((int) $sub->get_id());
    $item = new WC_Order_Item_Product();
    $item->set_product($product);
    $item->set_quantity(1);
    $item->set_subtotal(0);
    $item->set_total(0);
    $item->set_taxes(['subtotal' => [], 'total' => []]);
    // Installed Woo returns void on successful add_item, false on invalid type.
    if ($sub->add_item($item) === false) throw new RuntimeException('Prize line could not be added');

    $sub->set_requires_manual_renewal(true);
    $sub->set_payment_method('');
    $sub->calculate_totals(false);
    if ((float) $sub->get_total() !== 0.0) throw new RuntimeException('Prize total is not zero');

    $end_ts = wcs_add_time($interval, $period, $sub->get_time('start'));
    if ($end_ts <= $sub->get_time('start')) throw new RuntimeException('Prize expiry is invalid');
    $sub->update_dates([
      'end' => gmdate('Y-m-d H:i:s', $end_ts),
      'next_payment' => 0,
    ]);

    $sub->save();
    if (!$lock || !self::award_lock_is_owned($lock)) throw new RuntimeException('Prize award lock was lost before subscription activation');
    // WCS update_status() returns void on success (and throws when invalid),
    // so validate the resulting status instead of interpreting null as failure.
    $sub->update_status('active', 'Roxy Arcade monthly winner prize awarded.');
    if ($sub->get_status() !== 'active') throw new RuntimeException('Prize activation failed');
    $sub->add_order_note('Roxy Arcade: Monthly winner prize — Free 1 billing period (SUB002).');

    return (int) $sub->get_id();
  }

  private static function queue_review_candidate($month, array $leader) {
    $candidate = [
      'month' => (string) $month,
      'user_id' => (int) ($leader['user_id'] ?? 0),
      'name' => (string) ($leader['name'] ?? 'Player'),
      'score' => (int) ($leader['score'] ?? 0),
      'queued_at' => wp_date('Y-m-d H:i:s T', null, wp_timezone()),
    ];
    update_option(self::OPTION_LAST_REVIEW_CANDIDATE, $candidate, false);
    $saved_candidate = get_option(self::OPTION_LAST_REVIEW_CANDIDATE, []);
    if (!is_array($saved_candidate)
      || (string) ($saved_candidate['month'] ?? '') !== $candidate['month']
      || (int) ($saved_candidate['user_id'] ?? 0) !== $candidate['user_id']
      || (int) ($saved_candidate['score'] ?? -1) !== $candidate['score']
      || (string) ($saved_candidate['queued_at'] ?? '') !== $candidate['queued_at']) {
      return;
    }
    self::notify_review_candidate($candidate);
  }

  private static function notify_review_candidate(array $candidate) {
    $to = sanitize_email(get_option('admin_email'));
    if ($to === '') return;

    $month = (string) ($candidate['month'] ?? '');
    $user_id = (int) ($candidate['user_id'] ?? 0);
    $score = (int) ($candidate['score'] ?? 0);
    if (!preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/D', $month) || $user_id <= 0 || $score < 0) return;

    // A manual rerun or concurrent monthly worker must not send the same
    // review email twice. Claim before wp_mail; an interrupted/uncertain send
    // is visible for reconciliation but is never retried automatically.
    $notice_key = 'roxy_arcade_review_mail_' . hash('sha256', $month . ':' . $user_id . ':' . $score);
    $notice_claim = ['state' => 'sending', 'month' => $month, 'user_id' => $user_id,
      'score' => $score, 'claimed_at' => gmdate('c')];
    if (!add_option($notice_key, $notice_claim, '', false)) return;

    $subject = sprintf('Roxy Arcade monthly winner review needed for %s', $month);
    $message = implode("\n", [
      'Automatic prize fulfillment is disabled for Roxy Arcade.',
      'Scores are supplied by players\' browsers and are not verified gameplay. Independently vet the candidate before approving a prize.',
      '',
      'Review candidate:',
      'Month: ' . (string) ($candidate['month'] ?? ''),
      'User ID: ' . (string) ($candidate['user_id'] ?? 0),
      'Name: ' . (string) ($candidate['name'] ?? 'Player'),
      'Combined score: ' . (string) ($candidate['score'] ?? 0),
      'Queued at: ' . (string) ($candidate['queued_at'] ?? ''),
      '',
      'If this looks correct, approve the queued candidate from the Arcade settings screen. There is no need to enable automatic fulfillment.',
    ]);
    $sent = false;
    try {
      $sent = wp_mail($to, $subject, $message);
    } catch (Throwable $error) {
      // wp_mail outcome is uncertain if a transport throws after delivery.
    }
    $notice_claim['state'] = $sent ? 'sent' : 'uncertain';
    $notice_claim['updated_at'] = gmdate('c');
    update_option($notice_key, $notice_claim, false);
  }

  private static function approve_review_candidate() {
    $candidate = get_option(self::OPTION_LAST_REVIEW_CANDIDATE, []);
    if (!is_array($candidate) || empty($candidate['user_id']) || empty($candidate['month'])) {
      return [
        'ok' => false,
        'message' => 'There is no queued review candidate to approve.',
      ];
    }

    $month = (string) $candidate['month'];
    $last = (string) get_option(self::OPTION_LAST_AWARDED_MONTH, '');
    $winner_id = (int) $candidate['user_id'];
    $claim = get_option('roxy_arcade_award_claim_' . $month, []);
    if (is_string($claim)) $claim = json_decode($claim, true);
    $claim_matches_candidate = is_array($claim)
      && ($claim['state'] ?? '') === 'completed'
      && (int) ($claim['user_id'] ?? 0) === $winner_id
      && (int) ($claim['subscription_id'] ?? 0) > 0;
    if ($last === $month && !$claim_matches_candidate) {
      return [
        'ok' => false,
        'message' => 'This month has already been awarded.',
      ];
    }

    $sub_id = self::award_once($month, $winner_id);
    if (!$sub_id) {
      // The subscription and durable claim may have completed just before a
      // database reconnect interrupted the settings writes below. Treat that
      // exact completed claim as the source of truth and reconcile markers;
      // never call subscription creation again for this recovery path.
      if (!$claim_matches_candidate) {
        return [
          'ok' => false,
          'message' => 'Prize not issued. Check the monthly claim: an existing or uncertain attempt requires review; it will not be retried automatically.',
        ];
      }
      $sub_id = (int) $claim['subscription_id'];
    }

    $result_options = [
      self::OPTION_LAST_AWARDED_MONTH => $month,
      self::OPTION_LAST_WINNER_USER_ID => $winner_id,
      self::OPTION_LAST_WINNER_SUB_ID => (int) $sub_id,
    ];
    foreach ($result_options as $key => $value) {
      update_option($key, $value);
      if (get_option($key) !== $value) {
        return [
          'ok' => false,
          'message' => 'The prize claim is complete, but its admin summary could not be saved. Retry approval to reconcile it without issuing another prize.',
        ];
      }
    }
    update_option(self::OPTION_LAST_REVIEW_CANDIDATE, [], false);
    $remaining_candidate = get_option(self::OPTION_LAST_REVIEW_CANDIDATE, []);
    if (!is_array($remaining_candidate) || !empty($remaining_candidate)) {
      return [
        'ok' => false,
        'message' => 'The prize claim is complete, but the review queue could not be cleared. Retry approval to reconcile it without issuing another prize.',
      ];
    }

    return [
      'ok' => true,
      'message' => 'Queued review candidate approved; the completed prize claim and admin summary are synchronized.',
    ];
  }

  public static function admin_menu() {
    add_submenu_page('roxy-suite', 'Arcade', 'Arcade', roxy_suite_admin_capability(), 'roxy-arcade-settings', [__CLASS__, 'settings_page']);
  }

  private static function parse_award_claim_for_admin($raw): array {
    if ($raw === null) return ['claim' => [], 'corrupt' => false];
    if (is_string($raw)) {
      $claim = json_decode($raw, true);
      if (!is_array($claim) || json_last_error() !== JSON_ERROR_NONE) return ['claim' => [], 'corrupt' => true];
    } elseif (is_array($raw)) {
      $claim = $raw;
    } else {
      return ['claim' => [], 'corrupt' => true];
    }

    $state = $claim['state'] ?? null;
    $user_id = $claim['user_id'] ?? null;
    $subscription_id = $claim['subscription_id'] ?? null;
    $token = $claim['token'] ?? null;
    $created_via = $claim['created_via'] ?? null;
    $valid_positive_id = static function ($value): bool {
      return (is_int($value) && $value > 0) || (is_string($value) && ctype_digit($value) && (int) $value > 0);
    };
    $valid_nonnegative_id = static function ($value): bool {
      return (is_int($value) && $value >= 0) || (is_string($value) && ctype_digit($value));
    };

    if (!is_string($state) || !in_array($state, ['started', 'needs_review', 'completed'], true)
      || !$valid_positive_id($user_id) || !$valid_nonnegative_id($subscription_id)
      || !is_string($token) || !preg_match('/^[a-f0-9-]{36}$/D', $token)
      || !is_string($created_via) || $created_via !== 'roxy_arcade_prize_' . $token
      || !preg_match('/^roxy_arcade_prize_[a-f0-9-]{36}$/D', $created_via)
      || ($state === 'completed' && ((int) $subscription_id <= 0 || !is_string($claim['completed_at'] ?? null) || $claim['completed_at'] === ''))) {
      return ['claim' => [], 'corrupt' => true];
    }

    return ['claim' => $claim, 'corrupt' => false];
  }

  public static function settings_page() {
    if (!roxy_suite_user_can_access_admin()) return;

    $msg = '';
    if (isset($_POST['roxy_arcade_save']) && check_admin_referer('roxy_arcade_save_settings')) {
      $enabled = isset($_POST['rewards_enabled']) ? 1 : 0;
      update_option(self::OPTION_REWARDS_ENABLED, $enabled);
      update_option(self::OPTION_AUTO_FULFILL_REWARDS, 0);

      if (isset($_POST['reset_awarded_month'])) {
        $msg = 'Award history cannot be reset to issue a duplicate prize. Review the monthly claim instead.';
      }

      if (isset($_POST['run_award_now'])) {
        self::award_monthly_winner_snapshot();
        $msg = 'Monthly award routine ran (if eligible).';
      } elseif (isset($_POST['approve_review_candidate'])) {
        $result = self::approve_review_candidate();
        $msg = (string) ($result['message'] ?? 'Settings saved.');
      } elseif ($msg === '') {
        $msg = 'Settings saved.';
      }
    }

    $enabled = (int) get_option(self::OPTION_REWARDS_ENABLED, 0);
    $last_month = (string) get_option(self::OPTION_LAST_AWARDED_MONTH, '');
    $last_winner_id = (int) get_option(self::OPTION_LAST_WINNER_USER_ID, 0);
    $last_sub_id = (int) get_option(self::OPTION_LAST_WINNER_SUB_ID, 0);
    $review_candidate = get_option(self::OPTION_LAST_REVIEW_CANDIDATE, []);
    if (!is_array($review_candidate)) $review_candidate = [];
    $claim_month = !empty($review_candidate['month']) ? (string) $review_candidate['month'] : wp_date('Y-m');
    $award_claim_status = self::parse_award_claim_for_admin(get_option('roxy_arcade_award_claim_' . $claim_month, null));
    $award_claim = $award_claim_status['claim'];
    $award_claim_corrupt = $award_claim_status['corrupt'];

    $next_ts = wp_next_scheduled('roxy_arcade_monthly_award');
    $next_run = $next_ts ? wp_date('Y-m-d H:i:s T', $next_ts, wp_timezone()) : 'Not scheduled';

    $combined = self::get_combined_top10();
    $leader = self::champion_from_combined($combined);

    $sku = self::SKU_PRIZE;
    $product_id = function_exists('wc_get_product_id_by_sku') ? wc_get_product_id_by_sku($sku) : 0;
    ?>
    <div class="wrap">
      <h1>Roxy Arcade Settings</h1>

      <?php if ($msg): ?>
        <div class="updated notice"><p><?php echo esc_html($msg); ?></p></div>
      <?php endif; ?>

      <form method="post">
        <?php wp_nonce_field('roxy_arcade_save_settings'); ?>

        <table class="form-table" role="presentation">
          <tr>
            <th scope="row">Rewards Enabled</th>
            <td>
              <label>
                <input type="checkbox" name="rewards_enabled" <?php checked($enabled, 1); ?> />
                Enable monthly prize awarding (1st at <?php echo esc_html(get_option(self::OPTION_AWARD_TIME)); ?>)
              </label>
              <p class="description">Keep OFF while seeding scores. When enabled, this only queues a candidate for manager review; it does not issue a prize automatically.</p>
              <p class="description">Automatic fulfillment is unavailable: browser-submitted scores are not verified gameplay. Independently vet the candidate before explicitly approving a prize.</p>
            </td>
          </tr>

          <tr>
            <th scope="row">Prize Product</th>
            <td>
              <div><strong>SKU:</strong> <?php echo esc_html($sku); ?></div>
              <div><strong>Product ID found:</strong> <?php echo esc_html($product_id ? $product_id : 'No (check SKU)'); ?></div>
            </td>
          </tr>

          <tr>
            <th scope="row">Current Leader (Live)</th>
            <td><div><strong><?php echo esc_html($leader['name']); ?></strong> — <?php echo esc_html($leader['score']); ?> pts</div></td>
          </tr>

          <tr>
            <th scope="row">Last Award</th>
            <td>
              <div><strong>Last awarded month:</strong> <?php echo esc_html($last_month ? $last_month : '—'); ?></div>
              <div><strong>Last winner user ID:</strong> <?php echo esc_html($last_winner_id ? $last_winner_id : '—'); ?></div>
              <div><strong>Last winner subscription ID:</strong> <?php echo esc_html($last_sub_id ? $last_sub_id : '—'); ?></div>
              <div><strong>Last review candidate:</strong> <?php echo esc_html(!empty($review_candidate['month']) ? sprintf('%s - %s (%s pts)', (string) $review_candidate['month'], (string) ($review_candidate['name'] ?? 'Player'), number_format_i18n((int) ($review_candidate['score'] ?? 0))) : '—'); ?></div>
              <?php if (!empty($review_candidate['month']) && !empty($review_candidate['user_id'])): ?>
                <label style="display:block;margin-top:8px;">
                  <input type="checkbox" name="approve_review_candidate" />
                  Approve queued review candidate and issue the prize now
                </label>
              <?php endif; ?>
              <p>Monthly claim (<?php echo esc_html($claim_month); ?>): <?php echo esc_html($award_claim_corrupt ? 'Unreadable claim record' : ($award_claim['state'] ?? 'No attempt recorded')); ?>.
                Subscription: <?php echo esc_html((string) ($award_claim['subscription_id'] ?? 0)); ?>.</p>
              <?php if ($award_claim_corrupt): ?>
                <p class="description"><strong>Manager investigation required:</strong> a prize claim record exists but its identity or state cannot be verified. Do not reset, retry, or issue this prize. Reconcile the claim and any matching WooCommerce subscription before taking manual action.</p>
              <?php elseif (($award_claim['state'] ?? '') !== 'completed' && (int) ($award_claim['subscription_id'] ?? 0) > 0): ?>
                <p class="description"><strong>Manager inspection required:</strong> subscription <?php echo esc_html((string) $award_claim['subscription_id']); ?> is attached to an incomplete or uncertain claim. Inspect it in WooCommerce before taking any action; this system will not activate or retry it automatically.</p>
              <?php else: ?>
                <p class="description">Started or uncertain attempts require manual review before recovery. Completed claims cannot be reset to award twice.</p>
              <?php endif; ?>
            </td>
          </tr>

          <tr>
            <th scope="row">Next Scheduled Run</th>
            <td><div><?php echo esc_html($next_run); ?></div></td>
          </tr>

          <tr>
            <th scope="row">Manual Controls</th>
            <td>
              <label style="display:block;margin-bottom:8px;">
                <input type="checkbox" name="run_award_now" />
                Run monthly award routine now (only awards if eligible + rewards enabled)
              </label>
            </td>
          </tr>
        </table>

        <p class="submit">
          <button type="submit" class="button button-primary" name="roxy_arcade_save" value="1">Save Settings</button>
        </p>
      </form>
    </div>
    <?php
  }
}

Roxy_Arcade::init();

require_once __DIR__ . '/final-cut/final-cut.php';
