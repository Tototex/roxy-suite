<?php
// Standalone regression: saved-report email uses its snapshot without rewriting live data.
namespace RoxyGrosses {
  final class Settings {
    public static function email_list(): array { return ['fixture@example.invalid']; }
    public static function admin_email(): string { return 'admin@example.invalid'; }
    public static function get($key, $default = '') {
      if ($key === 'email_subject' || $key === 'email_body') return '220 admissions including 7 free tickets';
      return $key === 'admin_email' ? 'admin@example.invalid' : $default;
    }
    public static function get_report_timezone(): string { return 'UTC'; }
    public static function set_status(array $status): void { $GLOBALS['fixture_status'] = $status; }
  }
  final class EmailOutbox {
    public static function claim(string $key, string $kind, int $source_id, ?string $report_date, array $payload, array $context): array { return ['claimed'=>true,'id'=>1,'status'=>'sending']; }
    public static function finish(int $id, string $status, string $error = ''): bool { return true; }
    public static function find(string $key): ?array { return null; }
  }
  final class Store {
    public static function with_refund_review_lock(callable $operation) { return $operation(); }
    public static function assert_refund_review_lock(): void {}
    public static array $snapshot = [];
    public static array $entries = [];
    public static array $history = [];
    public static array $logs = [];
    public static array $emailed = [];
    public static int $upsert_calls = 0;
    public static function get_report(int $id): ?array { return self::$snapshot; }
    public static function upsert_history_rows(...$args): int { self::$upsert_calls++; self::$history[] = $args; return 1; }
    public static function upsert_entries(...$args): array { self::$upsert_calls++; self::$entries[] = $args; return []; }
    public static function insert_log(...$args): int { self::$logs[] = $args; return 1; }
    public static function mark_emailed(int $id): bool { self::$emailed[] = $id; return true; }
  }
  final class Square {
    public static function with_sale_snapshot(callable $operation) { return $operation(); }
  }
}

namespace {
  $GLOBALS['wpdb'] = new class {
    public string $prefix = 'fixture_';
    public string $last_error = '';
    public function prepare($query, ...$args) { return $query; }
    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }
    public function get_var($query) { $this->last_error = ''; return null; } // Inventory is absent from this isolated saved-report fixture.
  };
  define('ABSPATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'roxy-no-web-root' . DIRECTORY_SEPARATOR);
  define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
  function add_action(...$args): void {}
  function sanitize_email($value): string { return (string) $value; }
  function post_type_exists($type): bool { return false; }
  function get_option($key, $default = false) { return $default; }
  function wp_date($format, $timestamp = null, $timezone = null): string { return '2026-10-05 12:00:00'; }
  function add_filter($hook, $fn, $priority, $args) { $GLOBALS['guard'][$hook] = $fn; }
  function remove_filter($hook, $fn, $priority) { unset($GLOBALS['guard'][$hook]); }
  function wp_mail($to, $subject, $body, $headers = [], $attachments = []) {
    if (isset($GLOBALS['guard']['pre_wp_mail'])) {
      $message = $body . ($GLOBALS['tamper'] ?? '');
      if ($GLOBALS['guard']['pre_wp_mail'](null, compact('subject','message','attachments')) === false) return false;
    }
    $attachment_text = '';
    foreach ($attachments as $attachment) {
      if (is_readable($attachment)) $attachment_text .= file_get_contents($attachment);
    }
    $GLOBALS['fixture_mail'][] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'attachment' => $attachment_text];
    return ($GLOBALS['fixture_mail_result'] ?? true);
  }

  $root = $argv[1] ?? dirname(__DIR__);
  require ($argv[2] ?? $root . '/includes/modules/grosses/includes/class-roxy-grosses-reporter.php');

  function saved_report_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    $GLOBALS['fixture_checks']++;
    echo "PASS: {$message}\n";
  }

  $original_entries = [['id' => 81, 'movie_title' => 'Manually corrected live row', 'is_locked' => 1, 'gross_total' => 999.99]];
  $original_history = [['report_date' => '2026-09-30', 'film_title' => 'Current history row', 'gross_total' => 456.78]];
  \RoxyGrosses\Store::$entries = $original_entries;
  \RoxyGrosses\Store::$history = $original_history;
  \RoxyGrosses\Store::$snapshot = [
    'report_end_date' => '2026-09-30',
    'summary' => ['gross_total' => 12.34, 'total_tickets' => 2],
    'rows' => [[
      'report_date' => '2026-09-30', 'show_time' => '19:00', 'film_title' => 'Saved snapshot title',
      'general_qty' => 2, 'discount_qty' => 0, 'group_qty' => 0, 'gross_total' => 12.34,
    ]],
  ];

  $GLOBALS['fixture_checks'] = 0;
  $GLOBALS['fixture_mail'] = [];
  $GLOBALS['fixture_mail_result'] = true;
  $result = \RoxyGrosses\Reporter::send_saved_report(41);
  saved_report_assert(!empty($result['success']), 'saved report sends successfully');
  saved_report_assert(str_contains($GLOBALS['fixture_mail'][0]['body'], 'Saved snapshot title') && str_contains($GLOBALS['fixture_mail'][0]['attachment'], 'Saved snapshot title'), 'email body and CSV use saved snapshot, not regenerated data');
  saved_report_assert(str_contains($GLOBALS['fixture_mail'][0]['attachment'], 'Newport Roxy Theater'), 'legacy snapshot missing theater name exports the configured fallback without a warning');
  saved_report_assert(\RoxyGrosses\Store::$entries === $original_entries && \RoxyGrosses\Store::$history === $original_history && \RoxyGrosses\Store::$upsert_calls === 0, 'successful resend performs zero entry/history mutations');
  saved_report_assert(\RoxyGrosses\Store::$emailed === [41] && count(\RoxyGrosses\Store::$logs) === 1 && ($GLOBALS['fixture_status']['mode'] ?? '') === 'saved-report', 'successful resend keeps emailed marker, log, and status');

  \RoxyGrosses\Store::$logs = [];
  \RoxyGrosses\Store::$emailed = [];
  $GLOBALS['fixture_status'] = [];
  $GLOBALS['fixture_mail'] = [];
  $GLOBALS['fixture_mail_result'] = false;
  $result = \RoxyGrosses\Reporter::send_saved_report(41);
  saved_report_assert(empty($result['success']), 'email failure is reported');
  saved_report_assert(\RoxyGrosses\Store::$entries === $original_entries && \RoxyGrosses\Store::$history === $original_history && \RoxyGrosses\Store::$upsert_calls === 0, 'failed send performs zero entry/history mutations');
  saved_report_assert(\RoxyGrosses\Store::$emailed === [] && count(\RoxyGrosses\Store::$logs) === 1 && $GLOBALS['fixture_status'] === [], 'failed send keeps failure log but does not mark emailed or update status');

  \RoxyGrosses\Store::$snapshot['status'] = 'draft';
  \RoxyGrosses\Store::$logs = [];
  $GLOBALS['fixture_mail'] = [];
  $GLOBALS['fixture_mail_result'] = true;
  $result = \RoxyGrosses\Reporter::send_saved_report(41);
  saved_report_assert(empty($result['success']) && str_contains($result['message'], 'out of date'), 'draft is refused when current report rows cannot be verified');
  saved_report_assert($GLOBALS['fixture_mail'] === [] && \RoxyGrosses\Store::$emailed === [] && count(\RoxyGrosses\Store::$logs) === 1, 'stale draft refusal attempts no email and does not mark report emailed');

  $projection = new ReflectionMethod(\RoxyGrosses\Reporter::class, 'saved_draft_matches_current');
  $snapshot_row = ['report_date'=>'2026-09-30','showing_id'=>91,'film_title'=>'Refund fixture','show_time'=>'7:00 PM','general_qty'=>3,'general_gross'=>36.00,'discount_qty'=>0,'discount_gross'=>0.0,'group_qty'=>0,'group_gross'=>0.0,'total_tickets'=>3,'gross_total'=>36.0,'concessions_total'=>12.34];
  $snapshot_summary = ['total_tickets'=>3,'gross_total'=>36.0];
  saved_report_assert($projection->invoke(null, [$snapshot_row], $snapshot_summary, [$snapshot_row], $snapshot_summary), 'unchanged saved draft projection matches current report');
  $refunded_row = array_replace($snapshot_row, ['general_qty'=>2,'general_gross'=>24.0,'total_tickets'=>2,'gross_total'=>24.0,'refund_adjusted'=>true]);
  $refunded_summary = ['total_tickets'=>2,'gross_total'=>24.0];
  saved_report_assert(!$projection->invoke(null, [$snapshot_row], $snapshot_summary, [$refunded_row], $refunded_summary), 'later Square refund quantity and gross changes make the saved draft stale');
  saved_report_assert(!$projection->invoke(null, [['invalid-row']], $snapshot_summary, [], $snapshot_summary), 'malformed saved draft rows fail the freshness comparison closed');

  $rows = [];
  foreach ([[125,35,2,1,1790],[44,7,0,6,584],[0,0,0,9,0]] as $i=>[$g,$d,$group,$free,$gross]) {
    $rows[] = ['report_date'=>'2026-12-'.(18+$i),'show_time'=>'7:30 PM','film_title'=>$i===2?'Excluded screening':'Fixture',
      'general_qty'=>$g,'discount_qty'=>$d,'group_qty'=>$group,'live_qty'=>$free,'total_tickets'=>$g+$d+$group+$free,'gross_total'=>$gross];
  }
  $projected = \RoxyGrosses\Reporter::studio_rows($rows);
  saved_report_assert(array_column($projected,'total_tickets') === [162,51] && !isset($projected[0]['live_qty']), 'studio preview excludes attendance and screenings without paid tickets');
  $zero = array_replace($rows[2], ['refund_adjusted'=>true]);
  saved_report_assert(\RoxyGrosses\Reporter::studio_rows([$zero])[0]['total_tickets'] === 0, 'zero-paid refund corrections survive');
  \RoxyGrosses\Store::$snapshot = ['status'=>'emailed','report_end_date'=>'2026-12-19','rows'=>$rows,'summary'=>['total_tickets'=>220,'paid_tickets'=>220]];
  $send = static fn()=>\RoxyGrosses\Reporter::send_saved_report(41,'2bb11111-1111-4111-8111-111111111111',true);
  $GLOBALS['fixture_mail'] = [];
  $result = $send();
  $mail = $GLOBALS['fixture_mail'][0] ?? [];
  saved_report_assert(!empty($result['success']) && str_contains($mail['body'],'Total 162') && str_contains($mail['body'],'Total 51')
    && str_contains($mail['attachment'], '169,42,2,213,$2374.00'), 'legacy resend derives each paid total and aggregate from the paid categories');
  saved_report_assert(!preg_match('/free|attendance|220 admissions|Excluded screening/i',json_encode($mail)), 'templates and mixed totals cannot disclose attendance');
  $GLOBALS['tamper'] = ' plus seven free tickets';
  $result = $send();
  saved_report_assert(empty($result['success']) && empty($GLOBALS['guard']) && count(array_filter($GLOBALS['fixture_mail'],static fn($m)=>$m['attachment']!==''))===1, 'modified message blocked and send guard removed');
  unset($GLOBALS['tamper']);
  \RoxyGrosses\Store::$snapshot['rows'] = [$rows[2]];
  $GLOBALS['fixture_mail'] = [];
  $result = $send();
  saved_report_assert(empty($result['success']) && !$GLOBALS['fixture_mail'], 'no studio email for an attendance-only report');
  echo $GLOBALS['fixture_checks'] . " saved-report read-only checks passed; all mail is intercepted locally.\n";
}
