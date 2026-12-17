<?php
/** Guard schema-version stamping when dbDelta leaves a required Grosses table incomplete. */
define('ABSPATH', __DIR__ . '/');
const ARRAY_A = 'ARRAY_A';

$options = [];
function get_option($name, $default = false) { global $options; return $options[$name] ?? $default; }
function update_option($name, $value, $autoload = null) { global $options; $options[$name] = $value; return true; }
function esc_sql($value) { return addslashes($value); }
function dbDelta($sql) {
  global $wpdb;
  if (!preg_match('/CREATE TABLE\s+([a-zA-Z0-9_]+)/i', $sql, $match)) return [];
  $table = $match[1];
  if ($wpdb->fail_table === $table) { unset($wpdb->tables[$table]); return []; }
  preg_match_all('/^\s*([a-z][a-z0-9_]*)\s+(?:BIGINT|INT|TINYINT|DATETIME|DATE|CHAR|VARCHAR|DECIMAL|LONGTEXT|TEXT)/im', $sql, $columns);
  $wpdb->tables[$table] = array_fill_keys($columns[1], true);
  if ($wpdb->omit_column !== '') unset($wpdb->tables[$table][$wpdb->omit_column]);
  if (preg_match('/UNIQUE KEY\s+event_id\s*\(event_id\)/i', $sql)) $wpdb->tables[$table]['event_id_unique'] = true;
  if (preg_match('/UNIQUE KEY\s+fingerprint\s*\(fingerprint\)/i', $sql)) $wpdb->tables[$table]['fingerprint_unique'] = true;
  return [];
}

class FixtureWpdb {
  public string $prefix = 'wp_';
  public string $last_error = '';
  public string $fail_table = '';
  public string $omit_column = '';
  public array $tables = [];
  public function get_charset_collate(): string { return ''; }
  public function prepare(string $sql, ...$args): string { return vsprintf(str_replace('%s', "'%s'", $sql), $args); }
  public function esc_like(string $value): string { return addcslashes($value, '_%\\'); }
  public function get_var(string $sql) {
    $this->last_error = '';
    if (preg_match("/SHOW INDEX FROM `?([a-z0-9_]+)`? WHERE Key_name = '(event_id|fingerprint)' AND Non_unique = 0/i", $sql, $m)) {
      $key = $m[2] === 'event_id' ? 'event_id_unique' : 'fingerprint_unique';
      return isset($this->tables[$m[1]][$key]) ? $m[2] : null;
    }
    if (preg_match('/SHOW TABLES LIKE \'([^\']+)\'/i', $sql, $m)) { $name = stripslashes($m[1]); return isset($this->tables[$name]) ? $name : null; }
    if (preg_match('/SHOW COLUMNS FROM `?([a-z0-9_]+)`? LIKE \'([a-z0-9_]+)\'/i', $sql, $m)) return isset($this->tables[$m[1]][$m[2]]) ? $m[2] : null;
    $this->last_error = 'Unexpected fixture query';
    return null;
  }
}

$wpdb = new FixtureWpdb();
require dirname(__DIR__) . '/includes/modules/grosses/includes/class-roxy-grosses-store.php';
$checks = 0;
$check = static function ($condition, string $message) use (&$checks): void {
  if (!$condition) throw new RuntimeException($message);
  echo "PASS: {$message}\n";
  $checks++;
};
$wpdb->fail_table = 'wp_roxy_grosses_logs';
$check(!\RoxyGrosses\Store::install_schema(), 'partial dbDelta result is not reported as installed');
$check(get_option(\RoxyGrosses\Store::SCHEMA_OPTION, '') === '', 'schema version remains retryable after missing table');
$wpdb->fail_table = '';
$check(\RoxyGrosses\Store::install_schema(), 'schema retry succeeds after database recovers');
$check(get_option(\RoxyGrosses\Store::SCHEMA_OPTION) === \RoxyGrosses\Store::SCHEMA_VERSION, 'schema version is stamped only after required tables and columns verify');
$check(abs(\RoxyGrosses\Store::live_settlement_amount(['gross_total' => 1000, 'settlement_type' => 'percent', 'settlement_value' => '-35']) + 350) < 0.001, 'negative percentage calculates Roxy performer payout from ticket gross');
$check(abs(\RoxyGrosses\Store::live_settlement_amount(['gross_total' => 1000, 'settlement_type' => 'flat', 'settlement_value' => '300']) - 300) < 0.001, 'positive flat settlement calculates amount owed to Roxy');
$check(\RoxyGrosses\Store::live_settlement_amount(['gross_total' => 1000, 'settlement_type' => 'none', 'settlement_value' => 0]) === 0.0, 'unset legacy terms do not alter existing gross rows');
$check(\RoxyGrosses\Store::normalize_live_settlement_terms('flat', '300')['settlement_value'] === 300.0, 'flat settlement values above 100 are preserved as dollars');
$check(\RoxyGrosses\Store::normalize_live_settlement_terms('percent', '300')['settlement_value'] === 100.0, 'percentage settlements remain capped at 100 percent');
$check(\RoxyGrosses\Store::normalize_live_settlement_terms('none', '300')['settlement_value'] === 0.0, 'no-terms mode clears an unused amount');
$split = \RoxyGrosses\Store::live_financial_split(['gross_total' => 1000, 'roxy_ticket_share_percent' => 100, 'settlement_type' => 'flat', 'settlement_value' => '-300']);
$check($split['roxy_ticket_share'] === 1000.0 && $split['performer_ticket_share'] === 0.0 && $split['roxy_net'] === 700.0 && $split['performer_net'] === 300.0, '100 percent Roxy ticket share with $300 performer payout reports both net amounts');
$split = \RoxyGrosses\Store::live_financial_split(['gross_total' => 1000, 'roxy_ticket_share_percent' => 50, 'settlement_type' => 'none', 'settlement_value' => 0]);
$check($split['roxy_ticket_share'] === 500.0 && $split['performer_ticket_share'] === 500.0 && $split['roxy_net'] === 500.0 && $split['performer_net'] === 500.0, '50/50 ticket split reports equal shares');
$split = \RoxyGrosses\Store::live_financial_split(['gross_total' => 1000, 'concessions_total' => 427.10, 'roxy_ticket_share_percent' => 0, 'settlement_type' => 'flat', 'settlement_value' => '300']);
$check($split['roxy_ticket_share'] === 0.0 && $split['performer_ticket_share'] === 1000.0 && $split['roxy_net'] === 727.1 && $split['performer_net'] === 700.0, 'performer keeps ticket sales and pays Roxy $300, while Roxy net includes $427.10 concessions');
$check(round($split['roxy_net'] + $split['performer_net'], 2) === round($split['ticket_gross'] + $split['concessions_gross'], 2), 'Roxy and performer net reconcile to ticket and concession gross');
$split = \RoxyGrosses\Store::live_financial_split(['gross_total' => 1000, 'settlement_type' => 'percent', 'settlement_value' => '-35']);
$check($split['roxy_ticket_share'] === 650.0 && $split['performer_ticket_share'] === 350.0, 'legacy negative percentage preserves the corresponding performer split');
$split = \RoxyGrosses\Store::live_financial_split(['gross_total' => 1000, 'settlement_type' => 'percent', 'settlement_value' => '35']);
$check($split['roxy_ticket_share'] === 350.0 && $split['performer_ticket_share'] === 650.0, 'legacy positive percentage maps to the stated Roxy ticket share');
$check(isset($wpdb->tables['wp_roxy_grosses_unmatched_concessions']['fingerprint_unique']), 'unmatched concession queue schema includes unique line identity');
$options[\RoxyGrosses\Store::SCHEMA_OPTION] = '';
$wpdb->omit_column = 'reserved_end_at';
$check(!\RoxyGrosses\Store::install_schema(), 'missing rental reservation-window column blocks schema verification');
$check(get_option(\RoxyGrosses\Store::SCHEMA_OPTION, '') === '', 'missing rental column leaves schema upgrade retryable');
$wpdb->omit_column = '';
$check(\RoxyGrosses\Store::install_schema(), 'rental reservation-window schema retry succeeds after column is available');
$options[\RoxyGrosses\Store::SCHEMA_OPTION] = '';
$wpdb->fail_table = 'wp_roxy_grosses_unmatched_concessions';
$check(!\RoxyGrosses\Store::install_schema(), 'missing unmatched queue table prevents schema version confirmation');
$check(get_option(\RoxyGrosses\Store::SCHEMA_OPTION, '') === '', 'missing unmatched queue leaves schema upgrade retryable');
$wpdb->fail_table = '';
$check(\RoxyGrosses\Store::install_schema(), 'unmatched queue schema retries after database recovery');
echo "Passed {$checks} Grosses schema bootstrap assertions.\n";
