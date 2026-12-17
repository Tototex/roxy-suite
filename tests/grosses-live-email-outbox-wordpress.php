<?php
/**
 * WP-CLI integration fixture for the real live-Grosses email route.
 * Uses one random private outbox table and intercepts mail before transport.
 */
namespace RoxyGrosses {
  final class Settings {
    public static function get($key, $default = '') {
      if ($key === 'theater_name') return 'Roxy Fixture Theater';
      if ($key === 'admin_email') return 'grosses-admin@example.invalid';
      if ($key === 'email_subject') return '[PROVISIONAL — CLOSED-DAY REFRESH PENDING] Roxy grosses for {report_date}';
      return $default;
    }
    public static function get_report_timezone(): string { return 'UTC'; }
    public static function email_list(): array { return ['grosses-admin@example.invalid']; }
  }

  final class Store {
    public static array $logs = [];
    public static function insert_log(...$args): int { self::$logs[] = $args; return 1; }
    public static function live_financial_split(array $row): array {
      $gross = round((float) ($row['gross_total'] ?? 0), 2);
      $concessions = round((float) ($row['concessions_total'] ?? 0), 2);
      $share_percent = (float) ($row['roxy_ticket_share_percent'] ?? 100);
      $transfer = (string) ($row['settlement_type'] ?? 'none') === 'flat' ? round((float) ($row['settlement_value'] ?? 0), 2) : 0.0;
      $roxy_share = round($gross * $share_percent / 100, 2);
      $performer_share = round($gross - $roxy_share, 2);
      return ['ticket_gross' => $gross, 'concessions_gross' => $concessions, 'roxy_share_percent' => $share_percent, 'roxy_ticket_share' => $roxy_share, 'performer_ticket_share' => $performer_share, 'transfer_to_roxy' => $transfer, 'roxy_net' => round($roxy_share + $transfer + $concessions, 2), 'performer_net' => round($performer_share - $transfer, 2)];
    }
  }
}

namespace {
  if (!defined('WP_CLI') || !WP_CLI) exit;

  $root = $args[0] ?? dirname(__DIR__);
  $outbox_path = $root . '/includes/modules/grosses/includes/class-roxy-grosses-email-outbox.php';
  $reporter_path = $root . '/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';
  if (!is_file($outbox_path) || !is_file($reporter_path)) throw new \RuntimeException('Grosses candidate files are missing.');
  require_once $outbox_path;
  require_once $reporter_path;

  global $wpdb;
  $original_db = $wpdb;
  $token = 'gxl_' . bin2hex(random_bytes(6));
  $private_prefix = $original_db->prefix . $token . '_';
  if (!preg_match('/^[A-Za-z0-9_]+$/', $private_prefix)) throw new \RuntimeException('Private outbox prefix is invalid.');
  $table = $private_prefix . \RoxyGrosses\EmailOutbox::TABLE;
  $vendor_table = $private_prefix . 'roxy_inventory_vendors';
  foreach ([$table, $vendor_table] as $private_table) {
    if (!preg_match('/^' . preg_quote($original_db->prefix, '/') . preg_quote($token, '/') . '_[A-Za-z0-9_]+$/', $private_table)) {
      throw new \RuntimeException('Refusing to use a fixture table outside the random private namespace.');
    }
  }
  $fixture_db = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
  $fixture_db->suppress_errors(true);
  $fixture_db->prefix = $private_prefix;
  $created = false;
  $vendor_table_created = false;
  $mail_calls = [];
  $checks = 0;
  $check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) throw new \RuntimeException('FAIL: ' . $label);
    $checks++;
    echo "PASS: {$label}\n";
  };
  $mail_interceptor = static function ($pre, $atts) use (&$mail_calls) {
    $mail_calls[] = $atts;
    return true; // WordPress short-circuits before PHPMailer / transport.
  };

  try {
    $existing = $original_db->get_var($original_db->prepare('SHOW TABLES LIKE %s', $original_db->esc_like($table)));
    if ($existing === $table) throw new \RuntimeException('Random private outbox table already exists; refusing to reuse it.');
    $existing_vendors = $original_db->get_var($original_db->prepare('SHOW TABLES LIKE %s', $original_db->esc_like($vendor_table)));
    if ($existing_vendors === $vendor_table) throw new \RuntimeException('Random private vendor table already exists; refusing to reuse it.');
    $wpdb = $fixture_db;
    if (!\RoxyGrosses\EmailOutbox::ensure_schema(true)) throw new \RuntimeException('Could not create the private outbox schema.');
    $created = true;
    if ($fixture_db->query("CREATE TABLE `{$vendor_table}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, email VARCHAR(255) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id)) ENGINE=InnoDB") === false) {
      throw new \RuntimeException('Could not create the private vendor-safety fixture table.');
    }
    $vendor_table_created = true;
    add_filter('pre_wp_mail', $mail_interceptor, PHP_INT_MAX, 2);

    $method = new \ReflectionMethod(\RoxyGrosses\Reporter::class, 'send_live_grosses_email');
    if (PHP_VERSION_ID < 80100) $method->setAccessible(true);
    $recipients = ['live-report@example.invalid'];
    $row = [
      'id' => 7412,
      'report_date' => '2039-07-18',
      'show_time' => '19:30',
      'show_title' => 'Fixture Live Event',
      'presale_qty' => 2,
      'online_qty' => 3,
      'door_qty' => 4,
      'group_sub_qty' => 1,
      'total_tickets' => 10,
      'gross_total' => 125.50,
      'concessions_total' => 17.25,
      'roxy_ticket_share_percent' => '60',
      'settlement_type' => 'none',
      'settlement_value' => '0',
    ];

    $first = $method->invoke(null, $row, $recipients, true, 'manual-live-email');
    $first_fingerprint = hash('sha256', (string) json_encode([$row, true, $recipients], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $first_key = 'live-grosses:7412:' . $first_fingerprint;
    $first_outbox = \RoxyGrosses\EmailOutbox::find($first_key);
    $check(!empty($first['success']) && count($mail_calls) === 1, 'live report sends once through intercepted WordPress mail');
    $check(($mail_calls[0]['to'] ?? null) === $recipients, 'live report uses only the configured live-report recipient');
    $check(str_contains((string) ($mail_calls[0]['message'] ?? ''), 'Roxy ticket share (60.00%): $75.30')
      && str_contains((string) ($mail_calls[0]['message'] ?? ''), 'Performer ticket share: $50.20')
      && str_contains((string) ($mail_calls[0]['message'] ?? ''), 'Roxy net after performer settlement (includes concessions): $92.55')
      && str_contains((string) ($mail_calls[0]['message'] ?? ''), 'Performer net after settlement: $50.20'), 'live report email includes both ticket shares and net amounts');
    $check(($first_outbox['status'] ?? '') === 'accepted', 'live report records accepted status in the real outbox');

    $duplicate = $method->invoke(null, $row, $recipients, true, 'manual-live-email');
    $check(!empty($duplicate['duplicate_suppressed']) && count($mail_calls) === 1, 'replaying the same live snapshot is suppressed before mail');

    $row['door_qty'] = 5;
    $row['total_tickets'] = 11;
    $changed = $method->invoke(null, $row, $recipients, true, 'manual-live-email');
    $changed_fingerprint = hash('sha256', (string) json_encode([$row, true, $recipients], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $changed_outbox = \RoxyGrosses\EmailOutbox::find('live-grosses:7412:' . $changed_fingerprint);
    $check(!empty($changed['success']) && count($mail_calls) === 2, 'a changed live-row snapshot can be sent as a distinct reviewed version');
    $check(($changed_outbox['status'] ?? '') === 'accepted' && (int) $fixture_db->get_var("SELECT COUNT(*) FROM `{$table}`") === 2, 'distinct live snapshots retain separate immutable outbox rows');

    $mail_count_before_invalid = count($mail_calls);
    $invalid = $method->invoke(null, $row, ["bad\xFF@example.invalid"], true, 'manual-live-email');
    $check(empty($invalid['success']) && count($mail_calls) === $mail_count_before_invalid, 'invalid UTF-8 recipient data is rejected before mail');

    // Reproduce the exact scheduled-provisional failure at the real daily
    // Grosses sender boundary, with WordPress rejecting raw Unicode for the
    // connection charset. The message is intercepted before mail transport.
    $daily_sender = new \ReflectionMethod(\RoxyGrosses\Reporter::class, 'send_email');
    if (PHP_VERSION_ID < 80100) $daily_sender->setAccessible(true);
    $daily_rows = [[
      'report_date' => '2039-07-18', 'show_time' => '19:30', 'film_title' => 'Fixture Feature',
      'general_qty' => 2, 'discount_qty' => 1, 'group_qty' => 0, 'total_tickets' => 3, 'gross_total' => 32.00,
    ]];
    $daily_summary = ['report_date' => '2039-07-18', 'gross_total' => 32.00, 'paid_tickets' => 3, 'total_tickets' => 3];
    $daily_mail_start = count($mail_calls);
    $fixture_charset = $fixture_db->charset;
    $fixture_db->charset = 'ascii';
    try {
      $daily = $daily_sender->invoke(null, $daily_rows, $daily_summary, 'scheduled-provisional', null, 'daily-grosses', 7413, '2039-07-18', 'f4d9f4e1-2b8c-4a95-a66d-c1d9a43024b8');
      $check(!empty($daily['success']) && count($mail_calls) === $daily_mail_start + 1, 'scheduled daily Grosses send survives the reproduced restrictive-charset failure');
      $daily_mail = $mail_calls[$daily_mail_start] ?? [];
      $check(($daily_mail['to'] ?? null) === ['grosses-admin@example.invalid'], 'scheduled daily Grosses email targets only the configured admin fixture, never a vendor');
      $check(($daily_mail['subject'] ?? '') === 'Roxy grosses for 2039-07-18'
        && !str_contains((string) ($daily_mail['subject'] ?? ''), 'PROVISIONAL')
        && !str_contains((string) ($daily_mail['message'] ?? ''), 'PROVISIONAL'), 'intercepted daily email omits provisional wording from subject and body');
      $daily_body = (string) ($daily_mail['message'] ?? '');
      $rows_position = strpos($daily_body, 'Report rows');
      $generated_position = strpos($daily_body, 'Generated automatically by the Roxy Grosses plugin.');
      $signature_position = strpos($daily_body, 'Roxy Fixture Theater');
      $check($rows_position !== false && $generated_position > $rows_position && $signature_position > $generated_position
        && str_contains($daily_body, '120 S Washington Ave, Newport, WA 99156') && str_contains($daily_body, '509-447-4125'), 'daily email places generated notice after report rows and theater contact at the bottom');
      $daily_duplicate = $daily_sender->invoke(null, $daily_rows, $daily_summary, 'scheduled-provisional', null, 'daily-grosses', 7413, '2039-07-18', 'f4d9f4e1-2b8c-4a95-a66d-c1d9a43024b8');
      $check(!empty($daily_duplicate['already_accepted']) && count($mail_calls) === $daily_mail_start + 1, 'accepted scheduled daily snapshot is not mailed twice');
    } finally {
      $fixture_db->charset = $fixture_charset;
    }

    $failure_mail_start = count($mail_calls);
    $fixture_db->insert($vendor_table, ['email' => 'LIVE-REPORT@EXAMPLE.INVALID', 'active' => 1], ['%s', '%d']);
    $fixture_db->insert($vendor_table, ['email' => 'GROSSES-ADMIN@EXAMPLE.INVALID', 'active' => 1], ['%s', '%d']);
    $blocked_live = $method->invoke(null, $row, $recipients, true, 'manual-live-email');
    $check(empty($blocked_live['success']) && str_contains((string) ($blocked_live['message'] ?? ''), 'active Inventory vendor')
      && count($mail_calls) === $failure_mail_start, 'live report refuses to email a configured active Inventory vendor');
    $blocked_daily = $daily_sender->invoke(null, $daily_rows, $daily_summary, 'scheduled-provisional', null, 'daily-grosses', 7414, '2039-07-18', 'c1e6a237-4e4f-47d1-9853-2f9c0684d420');
    $check(empty($blocked_daily['success']) && str_contains((string) ($blocked_daily['message'] ?? ''), 'active Inventory vendor')
      && count($mail_calls) === $failure_mail_start, 'daily report refuses to email a configured active Inventory vendor');
    \RoxyGrosses\Reporter::notify_admin_failure('Fixture Grosses failure', '2039-07-18', 'scheduled-provisional', 'Fixture failure only.');
    $failure_mail = $mail_calls[$failure_mail_start] ?? [];
    $failure_recipients = $failure_mail['to'] ?? [];
    $check(count($mail_calls) === $failure_mail_start, 'Grosses failure alert is suppressed when the admin address matches an active Inventory vendor');
    if ($fixture_db->query("ALTER TABLE `{$vendor_table}` CHANGE COLUMN email unexpected_email VARCHAR(255) NOT NULL DEFAULT ''") === false) {
      throw new \RuntimeException('Could not prepare the private vendor-read failure fixture.');
    }
    $mail_count_before_vendor_read_failure = count($mail_calls);
    $vendor_read_failure = $method->invoke(null, $row, ['safe-manager@example.invalid'], true, 'manual-live-email');
    $check(empty($vendor_read_failure['success']) && str_contains((string) ($vendor_read_failure['message'] ?? ''), 'could not be verified')
      && count($mail_calls) === $mail_count_before_vendor_read_failure, 'Grosses mail fails closed when active Inventory vendor addresses cannot be read');

    echo "Passed {$checks} real daily/live Grosses outbox route checks; report and failure-alert mail were intercepted before transport.\n";
  } finally {
    remove_filter('pre_wp_mail', $mail_interceptor, PHP_INT_MAX);
    $wpdb = $original_db;
    if ($vendor_table_created) {
      $drop_vendor = $original_db->query("DROP TABLE IF EXISTS `{$vendor_table}`");
      if ($drop_vendor === false || !empty($original_db->last_error)) throw new \RuntimeException('Could not remove the private vendor-safety fixture table.');
    }
    if ($created) {
      $drop = $original_db->query("DROP TABLE IF EXISTS `{$table}`");
      if ($drop === false || !empty($original_db->last_error)) throw new \RuntimeException('Could not remove the private live-Grosses outbox table.');
    }
  }
}
