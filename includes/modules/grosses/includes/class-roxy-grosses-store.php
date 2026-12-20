<?php
namespace RoxyGrosses;

if (!defined('ABSPATH')) exit;

class Store {
  private static ?string $concession_allocation_lock = null;
  private static int $concession_allocation_owner = 0;
  private static $concession_allocation_db = null;
  public const TABLE = 'roxy_grosses_reports';
  public const LOG_TABLE = 'roxy_grosses_logs';
  public const HISTORY_TABLE = 'roxy_grosses_history';
  public const ENTRY_TABLE = 'roxy_grosses_entries';
  public const LIVE_ENTRY_TABLE = 'roxy_grosses_live_entries';
  public const RENTAL_ENTRY_TABLE = 'roxy_grosses_rental_entries';
  public const LEGACY_WEEKLY_TABLE = 'roxy_grosses_legacy_weekly';
  public const IMPORT_BATCH_TABLE = 'roxy_grosses_import_batches';
  public const IMPORT_FILE_TABLE = 'roxy_grosses_import_files';
  public const SCHEMA_OPTION = 'roxy_grosses_schema_version';
  public const HISTORY_BACKFILL_OPTION = 'roxy_grosses_history_backfilled';
  public const ENTRY_MIGRATION_OPTION = 'roxy_grosses_entries_migrated';
  public const ROW_LOCK_SCHEMA_OPTION = 'roxy_grosses_row_lock_schema';
  public const REFUND_REVIEW_TABLE = 'roxy_grosses_refund_reviews';
  public const REFUND_WEBHOOK_TABLE = 'roxy_grosses_refund_webhook_events';
  public const UNMATCHED_CONCESSION_TABLE = 'roxy_grosses_unmatched_concessions';
  public const SCHEMA_VERSION = 'verified-6';
  private static ?bool $refund_review_schema_exists = null;
  private static int $refund_review_lock_depth = 0;
  private const METADATA_ENRICH_HOOK = 'roxy_grosses_enrich_movie_metadata';

  public static function init_metadata_enrichment(): void {
    add_action(self::METADATA_ENRICH_HOOK, [__CLASS__, 'handle_metadata_enrichment_job'], 10, 3);
  }

  private static function schedule_metadata_enrichment(array $row, int $after_id = 0): bool {
    $title = sanitize_text_field((string) ($row['movie_title'] ?? ''));
    $date = (string) ($row['report_date'] ?? '');
    if ($title === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
      || (trim((string) ($row['studio'] ?? '')) !== '' && trim((string) ($row['genre'] ?? '')) !== '')) return true;
    $year = (int) substr($date, 0, 4);
    $args = [$title, $year, max(0, $after_id)];
    if (wp_next_scheduled(self::METADATA_ENRICH_HOOK, $args)) return true;
    $scheduled = wp_schedule_single_event(time() + 60, self::METADATA_ENRICH_HOOK, $args);
    if ($scheduled && !is_wp_error($scheduled)) return true;
    if (!is_wp_error($scheduled) && wp_next_scheduled(self::METADATA_ENRICH_HOOK, $args)) return true;
    error_log('Roxy Grosses could not queue movie metadata enrichment for report entry; the primary report save succeeded.');
    return false;
  }

  /** Enrich missing labels outside the report save request, filling blanks only. */
  public static function handle_metadata_enrichment_job($title = '', $year = 0, $after_id = 0): void {
    if (!is_string($title) || !is_numeric($year) || !is_numeric($after_id)) {
      error_log('Roxy Grosses ignored a malformed background metadata-enrichment job.');
      return;
    }
    try {
      self::run_metadata_enrichment_job($title, (int) $year, (int) $after_id);
    } catch (\Throwable $error) {
      error_log('Roxy Grosses background metadata enrichment failed; report data was not changed: ' . substr($error->getMessage(), 0, 1000));
    }
  }

  /** Public worker body kept separately so database fault paths are testable. */
  public static function run_metadata_enrichment_job(string $title, int $year, int $after_id = 0): array {
    global $wpdb;
    $title = sanitize_text_field($title);
    $year = max(0, $year);
    $after_id = max(0, $after_id);
    if ($title === '' || $year < 1900 || $year > 2200) throw new \InvalidArgumentException('Invalid movie metadata enrichment identity.');
    $normalized = self::normalize_title($title);
    $from = sprintf('%04d-01-01', $year);
    $through = sprintf('%04d-12-31', $year);
    $wpdb->last_error = '';
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT id, report_date, normalized_title, studio, genre FROM ' . self::entries_table_name()
      . ' WHERE normalized_title = %s AND report_date >= %s AND report_date <= %s AND id > %d AND is_locked = 0'
      . " AND (studio IS NULL OR studio = '' OR genre IS NULL OR genre = '') ORDER BY id ASC LIMIT 100",
      $normalized, $from, $through, $after_id
    ), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) throw new \RuntimeException('Movie metadata enrichment could not read candidate rows.');
    if (!$rows) return ['processed' => 0, 'updated' => 0, 'scheduled' => false];

    $metadata = Metadata::metadata_for_movie($title, $year);
    $studio = sanitize_text_field((string) ($metadata['studio'] ?? ''));
    $genre = sanitize_text_field((string) ($metadata['genre'] ?? ''));
    if ($studio === '' && $genre === '') return ['processed' => count($rows), 'updated' => 0, 'scheduled' => false];

    $updated = 0;
    $now = current_time('mysql');
    foreach ($rows as $row) {
      if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) throw new \RuntimeException('Movie metadata enrichment received a malformed candidate row.');
      $set = ['updated_at = %s'];
      $params = [$now];
      if ($studio !== '') {
        $set[] = "studio = IF(studio IS NULL OR studio = '', %s, studio)";
        $params[] = $studio;
      }
      if ($genre !== '') {
        $set[] = "genre = IF(genre IS NULL OR genre = '', %s, genre)";
        $params[] = $genre;
      }
      if (count($set) === 1) break;
      array_push($params, (int) $row['id'], $normalized, $from, $through);
      $wpdb->last_error = '';
      $result = $wpdb->query($wpdb->prepare(
        'UPDATE ' . self::entries_table_name() . ' SET ' . implode(', ', $set)
        . ' WHERE id = %d AND normalized_title = %s AND report_date >= %s AND report_date <= %s AND is_locked = 0'
        . " AND (studio IS NULL OR studio = '' OR genre IS NULL OR genre = '')",
        ...$params
      ));
      if ($result === false || $wpdb->last_error !== '') throw new \RuntimeException('Movie metadata enrichment row update failed.');
      if ($result > 0) $updated++;
    }

    $last_id = (int) ($rows[count($rows) - 1]['id'] ?? 0);
    $has_more = count($rows) === 100 && $last_id > $after_id;
    $scheduled = $has_more && self::schedule_metadata_enrichment(['movie_title' => $title, 'report_date' => $from, 'studio' => '', 'genre' => ''], $last_id);
    if ($has_more && !$scheduled) throw new \RuntimeException('Movie metadata enrichment continuation could not be queued.');
    return ['processed' => count($rows), 'updated' => $updated, 'scheduled' => $scheduled];
  }

  /** PHP 8.0-compatible equivalent of array_is_list(). */
  private static function is_list(array $value): bool {
    $expected = 0;
    foreach ($value as $key => $_) if ($key !== $expected++) return false;
    return true;
  }

  public static function table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::TABLE;
  }

  public static function log_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::LOG_TABLE;
  }

  public static function history_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::HISTORY_TABLE;
  }

  public static function entries_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::ENTRY_TABLE;
  }

  public static function legacy_weekly_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::LEGACY_WEEKLY_TABLE;
  }

  public static function live_entries_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::LIVE_ENTRY_TABLE;
  }

  public static function rental_entries_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::RENTAL_ENTRY_TABLE;
  }

  public static function import_batch_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::IMPORT_BATCH_TABLE;
  }

  public static function import_file_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::IMPORT_FILE_TABLE;
  }

  public static function refund_webhook_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::REFUND_WEBHOOK_TABLE;
  }

  public static function unmatched_concession_table_name(): string {
    global $wpdb;
    return $wpdb->prefix . self::UNMATCHED_CONCESSION_TABLE;
  }

  public static function install_schema(): bool {
    global $wpdb;

    if (!function_exists('dbDelta')) require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $wpdb->get_charset_collate();

    dbDelta("CREATE TABLE " . self::table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      report_end_date DATE NOT NULL,
      lookback_days INT UNSIGNED NOT NULL DEFAULT 0,
      mode VARCHAR(32) NOT NULL DEFAULT 'manual',
      status VARCHAR(32) NOT NULL DEFAULT 'draft',
      summary_gross DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      summary_tickets INT UNSIGNED NOT NULL DEFAULT 0,
      row_count INT UNSIGNED NOT NULL DEFAULT 0,
      emailed_at DATETIME NULL,
      payload_json LONGTEXT NOT NULL,
      PRIMARY KEY (id),
      KEY report_end_date (report_end_date),
      KEY status (status),
      KEY created_at (created_at)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::log_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      event_type VARCHAR(32) NOT NULL,
      mode VARCHAR(32) NOT NULL DEFAULT '',
      report_id BIGINT UNSIGNED NULL,
      report_end_date DATE NULL,
      success TINYINT(1) NOT NULL DEFAULT 1,
      message TEXT NULL,
      context_json LONGTEXT NULL,
      PRIMARY KEY (id),
      KEY created_at (created_at),
      KEY event_type (event_type),
      KEY report_id (report_id),
      KEY report_end_date (report_end_date)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::history_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      report_date DATE NOT NULL,
      showing_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      show_time VARCHAR(32) NOT NULL DEFAULT '',
      theater_name VARCHAR(190) NOT NULL DEFAULT '',
      film_title VARCHAR(190) NOT NULL DEFAULT '',
      general_qty INT UNSIGNED NOT NULL DEFAULT 0,
      discount_qty INT UNSIGNED NOT NULL DEFAULT 0,
      group_qty INT UNSIGNED NOT NULL DEFAULT 0,
      total_tickets INT UNSIGNED NOT NULL DEFAULT 0,
      gross_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      source_mode VARCHAR(32) NOT NULL DEFAULT '',
      source_report_id BIGINT UNSIGNED NULL,
      PRIMARY KEY (id),
      UNIQUE KEY report_showing (report_date, showing_id),
      KEY report_date (report_date),
      KEY film_title (film_title(100)),
      KEY source_report_id (source_report_id)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::entries_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      report_date DATE NOT NULL,
      movie_title VARCHAR(190) NOT NULL DEFAULT '',
      normalized_title VARCHAR(190) NOT NULL DEFAULT '',
      studio VARCHAR(190) NOT NULL DEFAULT '',
      genre VARCHAR(190) NOT NULL DEFAULT '',
      show_time VARCHAR(32) NOT NULL DEFAULT '',
      showing_id BIGINT UNSIGNED NULL,
      theater_name VARCHAR(190) NOT NULL DEFAULT '',
      general_qty INT UNSIGNED NOT NULL DEFAULT 0,
      discount_qty INT UNSIGNED NOT NULL DEFAULT 0,
      group_qty INT UNSIGNED NOT NULL DEFAULT 0,
      subscriber_qty INT UNSIGNED NOT NULL DEFAULT 0,
      live_qty INT UNSIGNED NOT NULL DEFAULT 0,
      other_qty INT UNSIGNED NOT NULL DEFAULT 0,
      total_tickets INT UNSIGNED NOT NULL DEFAULT 0,
      gross_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      concessions_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      source_type VARCHAR(32) NOT NULL DEFAULT '',
      source_ref VARCHAR(64) NOT NULL DEFAULT '',
      source_file VARCHAR(255) NOT NULL DEFAULT '',
      source_batch_id BIGINT UNSIGNED NULL,
      source_report_id BIGINT UNSIGNED NULL,
      notes TEXT NULL,
      is_locked TINYINT(1) NOT NULL DEFAULT 0,
      PRIMARY KEY (id),
      UNIQUE KEY day_title_time (report_date, normalized_title(100), show_time),
      KEY report_date (report_date),
      KEY normalized_title (normalized_title(100)),
      KEY studio (studio(100)),
      KEY genre (genre(100)),
      KEY source_batch_id (source_batch_id),
      KEY source_type (source_type)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::live_entries_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      report_date DATE NOT NULL,
      show_title VARCHAR(190) NOT NULL DEFAULT '',
      normalized_title VARCHAR(190) NOT NULL DEFAULT '',
      show_time VARCHAR(32) NOT NULL DEFAULT '',
      showing_id BIGINT UNSIGNED NULL,
      theater_name VARCHAR(190) NOT NULL DEFAULT '',
      presale_qty INT UNSIGNED NOT NULL DEFAULT 0,
      online_qty INT UNSIGNED NOT NULL DEFAULT 0,
      door_qty INT UNSIGNED NOT NULL DEFAULT 0,
      group_sub_qty INT UNSIGNED NOT NULL DEFAULT 0,
      total_tickets INT UNSIGNED NOT NULL DEFAULT 0,
      gross_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      concessions_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      roxy_ticket_share_percent DECIMAL(5,2) NOT NULL DEFAULT 100.00,
      settlement_type VARCHAR(16) NOT NULL DEFAULT 'none',
      settlement_value DECIMAL(9,4) NOT NULL DEFAULT 0.0000,
      source_type VARCHAR(32) NOT NULL DEFAULT '',
      source_ref VARCHAR(64) NOT NULL DEFAULT '',
      notes TEXT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY day_title_time (report_date, normalized_title(100), show_time),
      KEY report_date (report_date),
      KEY normalized_title (normalized_title(100)),
      KEY source_type (source_type)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::rental_entries_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      report_date DATE NOT NULL,
      rental_title VARCHAR(190) NOT NULL DEFAULT '',
      normalized_title VARCHAR(190) NOT NULL DEFAULT '',
      rental_type VARCHAR(64) NOT NULL DEFAULT '',
      show_time VARCHAR(32) NOT NULL DEFAULT '',
      reserved_start_at DATETIME NULL,
      reserved_end_at DATETIME NULL,
      customer_name VARCHAR(190) NOT NULL DEFAULT '',
      status VARCHAR(32) NOT NULL DEFAULT '',
      invoice_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      concessions_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      source_type VARCHAR(32) NOT NULL DEFAULT '',
      source_ref VARCHAR(64) NOT NULL DEFAULT '',
      notes TEXT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY day_title_time (report_date, normalized_title(100), show_time),
      KEY report_date (report_date),
      KEY normalized_title (normalized_title(100)),
      KEY rental_type (rental_type),
      KEY source_type (source_type)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::legacy_weekly_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL,
      week_start_date DATE NOT NULL,
      week_end_date DATE NULL,
      week_label VARCHAR(64) NOT NULL DEFAULT '',
      movie_title VARCHAR(190) NOT NULL DEFAULT '',
      normalized_title VARCHAR(190) NOT NULL DEFAULT '',
      rating VARCHAR(16) NOT NULL DEFAULT '',
      weeks_run VARCHAR(16) NOT NULL DEFAULT '',
      general_qty INT UNSIGNED NOT NULL DEFAULT 0,
      discount_qty INT UNSIGNED NOT NULL DEFAULT 0,
      free_qty INT UNSIGNED NOT NULL DEFAULT 0,
      total_attendance INT UNSIGNED NOT NULL DEFAULT 0,
      gross_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      concessions_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      source_type VARCHAR(32) NOT NULL DEFAULT '',
      source_file VARCHAR(255) NOT NULL DEFAULT '',
      notes TEXT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY week_title (week_start_date, normalized_title(100)),
      KEY week_start_date (week_start_date),
      KEY normalized_title (normalized_title(100)),
      KEY source_type (source_type)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::import_batch_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      created_at DATETIME NOT NULL,
      created_by BIGINT UNSIGNED NULL,
      source_kind VARCHAR(32) NOT NULL DEFAULT '',
      label VARCHAR(190) NOT NULL DEFAULT '',
      file_count INT UNSIGNED NOT NULL DEFAULT 0,
      rows_created INT UNSIGNED NOT NULL DEFAULT 0,
      rows_updated INT UNSIGNED NOT NULL DEFAULT 0,
      rows_skipped INT UNSIGNED NOT NULL DEFAULT 0,
      warning_count INT UNSIGNED NOT NULL DEFAULT 0,
      status VARCHAR(32) NOT NULL DEFAULT 'draft',
      summary_json LONGTEXT NULL,
      PRIMARY KEY (id),
      KEY created_at (created_at),
      KEY source_kind (source_kind),
      KEY status (status)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::import_file_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      batch_id BIGINT UNSIGNED NOT NULL,
      created_at DATETIME NOT NULL,
      original_name VARCHAR(255) NOT NULL DEFAULT '',
      stored_path TEXT NULL,
      parser_type VARCHAR(64) NOT NULL DEFAULT '',
      status VARCHAR(32) NOT NULL DEFAULT 'draft',
      rows_parsed INT UNSIGNED NOT NULL DEFAULT 0,
      rows_imported INT UNSIGNED NOT NULL DEFAULT 0,
      warning_count INT UNSIGNED NOT NULL DEFAULT 0,
      error_message TEXT NULL,
      PRIMARY KEY (id),
      KEY batch_id (batch_id),
      KEY created_at (created_at),
      KEY status (status)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::refund_webhook_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      event_id VARCHAR(191) NOT NULL,
      refund_id VARCHAR(191) NOT NULL,
      payment_id VARCHAR(191) NOT NULL DEFAULT '',
      order_id VARCHAR(191) NOT NULL DEFAULT '',
      location_id VARCHAR(191) NOT NULL DEFAULT '',
      status VARCHAR(32) NOT NULL DEFAULT '',
      amount_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
      currency CHAR(3) NOT NULL DEFAULT '',
      event_created_at DATETIME NOT NULL,
      refund_created_at DATETIME NULL,
      refund_updated_at DATETIME NULL,
      payload_hash CHAR(64) NOT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY event_id (event_id),
      KEY refund_id (refund_id),
      KEY status (status),
      KEY event_created_at (event_created_at)
    ) {$charset};");

    dbDelta("CREATE TABLE " . self::unmatched_concession_table_name() . " (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      fingerprint CHAR(64) NOT NULL,
      report_date DATE NOT NULL,
      square_order_id VARCHAR(191) NOT NULL DEFAULT '',
      square_line_uid VARCHAR(191) NOT NULL DEFAULT '',
      catalog_object_id VARCHAR(191) NOT NULL DEFAULT '',
      item_name VARCHAR(255) NOT NULL DEFAULT '',
      closed_at VARCHAR(64) NOT NULL DEFAULT '',
      amount_cents BIGINT UNSIGNED NOT NULL DEFAULT 0,
      reason VARCHAR(96) NOT NULL DEFAULT 'no_show_row_match',
      status VARCHAR(16) NOT NULL DEFAULT 'open',
      occurrences INT UNSIGNED NOT NULL DEFAULT 1,
      first_seen_at DATETIME NOT NULL,
      last_seen_at DATETIME NOT NULL,
      resolved_at DATETIME NULL,
      resolved_by BIGINT UNSIGNED NULL,
      PRIMARY KEY (id),
      UNIQUE KEY fingerprint (fingerprint),
      KEY report_status_date (report_date,status,last_seen_at)
    ) {$charset};");

    if (!self::required_schema_is_present()) {
      error_log('Roxy Grosses schema installation did not produce the required tables and columns; retry pending.');
      return false;
    }
    update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION);
    return (string) get_option(self::SCHEMA_OPTION, '') === self::SCHEMA_VERSION;
  }

  /** Verify core table/column presence before recording the schema version. */
  private static function required_schema_is_present(): bool {
    global $wpdb;
    $required = [
      self::table_name() => ['id', 'report_end_date', 'payload_json'],
      self::log_table_name() => ['id', 'created_at', 'event_type', 'success'],
      self::history_table_name() => ['id', 'report_date', 'showing_id'],
      self::entries_table_name() => ['id', 'report_date', 'normalized_title'],
      self::live_entries_table_name() => ['id', 'report_date', 'presale_qty'],
      self::rental_entries_table_name() => ['id', 'report_date', 'rental_title', 'reserved_start_at', 'reserved_end_at'],
      self::legacy_weekly_table_name() => ['id', 'week_start_date'],
      self::import_batch_table_name() => ['id', 'created_at', 'status'],
      self::import_file_table_name() => ['id', 'batch_id', 'status'],
      self::refund_webhook_table_name() => ['id', 'event_id', 'refund_id', 'status', 'amount_cents', 'event_created_at', 'payload_hash'],
      self::unmatched_concession_table_name() => ['id', 'fingerprint', 'report_date', 'square_order_id', 'square_line_uid', 'catalog_object_id', 'item_name', 'closed_at', 'amount_cents', 'reason', 'status', 'occurrences', 'first_seen_at', 'last_seen_at', 'resolved_at', 'resolved_by'],
    ];
    foreach ($required as $table => $columns) {
      $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
      if ((string) $exists !== (string) $table || $wpdb->last_error !== '') return false;
      foreach ($columns as $column) {
        if (!$wpdb->get_var("SHOW COLUMNS FROM `{$table}` LIKE '" . esc_sql($column) . "'") || $wpdb->last_error !== '') return false;
      }
    }
    $unique_event_index = $wpdb->get_var("SHOW INDEX FROM `" . self::refund_webhook_table_name() . "` WHERE Key_name = 'event_id' AND Non_unique = 0");
    if (!$unique_event_index || $wpdb->last_error !== '') return false;
    $unique_unmatched_fingerprint = $wpdb->get_var("SHOW INDEX FROM `" . self::unmatched_concession_table_name() . "` WHERE Key_name = 'fingerprint' AND Non_unique = 0");
    if (!$unique_unmatched_fingerprint || $wpdb->last_error !== '') return false;
    return true;
  }

  /** Return matching provider completion-event evidence for a current Square refund snapshot. */
  public static function refund_completion_event(array $refund, string $refund_updated_at): ?array {
    global $wpdb;
    foreach (['id', 'payment_id', 'location_id'] as $field) {
      if (!is_string($refund[$field] ?? null) || $refund[$field] === '') throw new \RuntimeException('Square refund event lookup lacks a stable identity.');
    }
    $money = $refund['amount_money'] ?? null;
    if (!is_array($money) || !is_int($money['amount'] ?? null) || $money['amount'] < 0 || ($money['currency'] ?? null) !== 'USD') {
      throw new \RuntimeException('Square refund event lookup lacks a verified USD amount.');
    }
    $table = self::refund_webhook_table_name();
    $row = $wpdb->get_row($wpdb->prepare(
      "SELECT event_id,event_created_at FROM {$table} WHERE refund_id = %s AND payment_id = %s AND location_id = %s AND status = 'COMPLETED' AND amount_cents = %d AND currency = 'USD' AND refund_updated_at = %s ORDER BY event_created_at DESC,id DESC LIMIT 1",
      $refund['id'], $refund['payment_id'], $refund['location_id'], $money['amount'], $refund_updated_at
    ), ARRAY_A);
    if ($wpdb->last_error !== '') throw new \RuntimeException('Square refund completion evidence could not be read.');
    if (!is_array($row)) return null;
    if (!is_string($row['event_id'] ?? null) || $row['event_id'] === ''
      || !is_string($row['event_created_at'] ?? null)
      || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $row['event_created_at'])) {
      throw new \RuntimeException('Stored Square refund completion evidence is malformed.');
    }
    return $row;
  }

  /** Find bounded signed completion events by their event-created day, not the refund object's update day. */
  public static function completed_refund_events_created_between(string $start_utc, string $end_utc, array $location_ids): array {
    global $wpdb;
    $utc = new \DateTimeZone('UTC');
    $start = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start_utc, $utc);
    $start_errors = \DateTimeImmutable::getLastErrors();
    $end = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $end_utc, $utc);
    $end_errors = \DateTimeImmutable::getLastErrors();
    if (!$start || $start->format('Y-m-d H:i:s') !== $start_utc
      || ($start_errors && ($start_errors['warning_count'] || $start_errors['error_count']))
      || !$end || $end->format('Y-m-d H:i:s') !== $end_utc
      || ($end_errors && ($end_errors['warning_count'] || $end_errors['error_count']))
      || $start >= $end) {
      throw new \RuntimeException('Invalid Square refund-event discovery window.');
    }

    if (!self::is_list($location_ids) || !$location_ids || count($location_ids) > 10) {
      throw new \RuntimeException('Square refund-event discovery requires the configured report locations.');
    }
    foreach ($location_ids as $location_id) {
      if (!is_string($location_id) || $location_id === '' || strlen($location_id) > 255 || trim($location_id) !== $location_id) {
        throw new \RuntimeException('Square refund-event discovery contains an invalid report location.');
      }
    }
    $location_ids = array_values(array_unique($location_ids));

    $table = self::refund_webhook_table_name();
    $location_placeholders = implode(',', array_fill(0, count($location_ids), '%s'));
    $query = "SELECT event_id,refund_id,payment_id,location_id,amount_cents,currency,event_created_at,refund_updated_at FROM {$table} WHERE status = 'COMPLETED' AND currency = 'USD' AND event_created_at >= %s AND event_created_at < %s AND location_id IN ({$location_placeholders}) ORDER BY event_created_at DESC,id DESC LIMIT 101";
    $query_args = array_merge([$start_utc, $end_utc], $location_ids);
    $rows = $wpdb->get_results($wpdb->prepare($query, ...$query_args), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows) || !self::is_list($rows)) {
      throw new \RuntimeException('Square refund completion events could not be read.');
    }
    if (count($rows) > 100) throw new \RuntimeException('Square refund completion-event discovery exceeded its 100-event safety limit.');

    $events = [];
    foreach ($rows as $row) {
      if (!is_array($row)) throw new \RuntimeException('Square refund completion-event data is malformed.');
      foreach (['event_id', 'refund_id', 'payment_id', 'location_id'] as $field) {
        if (!is_string($row[$field] ?? null) || $row[$field] === '' || strlen($row[$field]) > 191) {
          throw new \RuntimeException('Square refund completion-event identity is malformed.');
        }
      }
      $amount = $row['amount_cents'] ?? null;
      if (!is_string($row['currency'] ?? null) || $row['currency'] !== 'USD'
        || (!is_string($amount) && !is_int($amount)) || !preg_match('/^(?:0|[1-9]\d*)$/D', (string) $amount)
        || filter_var((string) $amount, FILTER_VALIDATE_INT) === false) {
        throw new \RuntimeException('Square refund completion-event amount is malformed.');
      }
      foreach (['event_created_at', 'refund_updated_at'] as $field) {
        $value = $row[$field] ?? null;
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
          throw new \RuntimeException('Square refund completion-event timestamp is malformed.');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $utc);
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $value || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
          throw new \RuntimeException('Square refund completion-event timestamp is invalid.');
        }
      }
      // Rows are newest-first; a refund contributes at most once even if Square emitted
      // more than one completed-state event for the same current refund snapshot.
      if (!isset($events[$row['refund_id']])) $events[$row['refund_id']] = $row;
    }
    return array_values($events);
  }

  private static function report_schema_upgrade_failure(string $message): void {
    error_log('Roxy Grosses schema upgrade incomplete; retry pending.');
    add_action('admin_notices', static function () use ($message): void {
      if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
    });
  }

  public static function maybe_upgrade_schema(): bool {
    if (get_option(self::SCHEMA_OPTION) !== self::SCHEMA_VERSION) {
      if (!self::install_schema()) {
        self::report_schema_upgrade_failure('Grosses database tables could not be verified. Reporting may be incomplete; the upgrade will retry automatically. Check database/storage health.');
        return false;
      }
    }
    $presale_ready = self::ensure_live_presale_column();
    $settlement_ready = self::ensure_live_settlement_columns();
    $share_ready = self::ensure_live_ticket_share_column();
    $deal_migrated = $share_ready && self::migrate_legacy_live_deals();
    $row_locks_ready = self::ensure_row_lock_columns();
    if (!$presale_ready || !$settlement_ready || !$share_ready || !$deal_migrated || !$row_locks_ready) {
      self::report_schema_upgrade_failure('Grosses database columns could not be upgraded. Reporting may be incomplete; the upgrade will retry automatically. Check database/storage health.');
      return false;
    }
    return true;
  }

  /** Read the sale dates that must be available before a booking sync can change source rows. */
  public static function event_booking_sync_preview_dates(string $date_from, string $date_to): array {
    global $wpdb;
    $report_timezone = new \DateTimeZone(\RoxyGrosses\Settings::get_report_timezone());
    foreach ([$date_from, $date_to] as $date) {
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $report_timezone);
      if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new \InvalidArgumentException('Choose a valid rental synchronization date range.');
    }
    if ($date_from > $date_to) throw new \InvalidArgumentException('Rental synchronization dates must be in order.');
    $source = $wpdb->prefix . 'roxy_event_bookings';
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($source)));
    if ($wpdb->last_error !== '') throw new \RuntimeException('Could not check the Roxy Event Booking source table.');
    if ((string) $found !== $source) throw new \RuntimeException('The Roxy Event Booking source table is unavailable; rental synchronization cannot be verified.');
    $site_timezone = wp_timezone();
    $range_start = (new \DateTimeImmutable($date_from . ' 00:00:00', $report_timezone))->setTimezone($site_timezone)->format('Y-m-d H:i:s');
    $range_end = (new \DateTimeImmutable($date_to . ' 00:00:00', $report_timezone))->modify('+1 day')->setTimezone($site_timezone)->format('Y-m-d H:i:s');
    $table = self::rental_entries_table_name();
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT b.id,b.status,b.reserved_start_at,r.report_date AS existing_report_date,r.is_locked AS existing_is_locked FROM `{$source}` AS b LEFT JOIN `{$table}` AS r ON r.source_type = %s AND r.source_ref = CONCAT('booking:', b.id) WHERE (b.visibility = %s OR LOWER(TRIM(b.status)) = 'confirmed' OR r.id IS NOT NULL) AND ((b.reserved_start_at >= %s AND b.reserved_start_at < %s) OR (r.report_date >= %s AND r.report_date <= %s) OR (LOWER(TRIM(b.status)) IN (%s, %s) AND r.id IS NOT NULL)) ORDER BY b.id ASC",
      'event_booking', 'private', $range_start, $range_end, $date_from, $date_to, 'cancelled', 'canceled'
    ), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) throw new \RuntimeException('Could not preview private booking dates for rental synchronization.');
    $dates = [];
    foreach ($rows as $row) {
      $start = (string) ($row['reserved_start_at'] ?? '');
      $start_dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start, $site_timezone);
      if (!$start_dt || $start_dt->format('Y-m-d H:i:s') !== $start) throw new \RuntimeException('A private event booking has an invalid reservation start; no rental row was synchronized.');
      $current_date = $start_dt->setTimezone($report_timezone)->format('Y-m-d');
      $existing_date = (string) ($row['existing_report_date'] ?? '');
      $cancelled = in_array(strtolower(trim((string) ($row['status'] ?? ''))), ['cancelled', 'canceled'], true);
      if (!$cancelled && empty($row['existing_is_locked'])) {
        if ($existing_date !== '' && $existing_date !== $current_date) $dates[$existing_date] = true;
        $dates[$current_date] = true;
      }
    }
    $dates = array_keys($dates);
    sort($dates, SORT_STRING);
    return $dates;
  }

  /** Copy private event bookings into the Grosses rental ledger without touching manual rows. */
  public static function sync_event_bookings_to_rentals(string $date_from, string $date_to): array {
    global $wpdb;
    $report_timezone = new \DateTimeZone(\RoxyGrosses\Settings::get_report_timezone());
    foreach ([$date_from, $date_to] as $date) {
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $report_timezone);
      if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new \InvalidArgumentException('Choose a valid rental synchronization date range.');
    }
    if ($date_from > $date_to) throw new \InvalidArgumentException('Rental synchronization dates must be in order.');

    $source = $wpdb->prefix . 'roxy_event_bookings';
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($source)));
    if ($wpdb->last_error !== '') throw new \RuntimeException('Could not check the Roxy Event Booking source table.');
    if ((string) $found !== $source) throw new \RuntimeException('The Roxy Event Booking source table is unavailable; rental synchronization cannot continue.');

    $site_timezone = wp_timezone();
    $range_start = (new \DateTimeImmutable($date_from . ' 00:00:00', $report_timezone))->setTimezone($site_timezone)->format('Y-m-d H:i:s');
    $range_end = (new \DateTimeImmutable($date_to . ' 00:00:00', $report_timezone))->modify('+1 day')->setTimezone($site_timezone)->format('Y-m-d H:i:s');
    $table = self::rental_entries_table_name();
    $bookings = $wpdb->get_results($wpdb->prepare(
      "SELECT b.* FROM `{$source}` AS b LEFT JOIN `{$table}` AS r ON r.source_type = %s AND r.source_ref = CONCAT('booking:', b.id) WHERE (b.visibility = %s OR LOWER(TRIM(b.status)) = 'confirmed' OR r.id IS NOT NULL) AND ((b.reserved_start_at >= %s AND b.reserved_start_at < %s) OR (r.report_date >= %s AND r.report_date <= %s) OR (LOWER(TRIM(b.status)) IN (%s, %s) AND r.id IS NOT NULL)) ORDER BY b.reserved_start_at ASC, b.id ASC",
      'event_booking', 'private', $range_start, $range_end, $date_from, $date_to, 'cancelled', 'canceled'
    ), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($bookings)) {
      $detail = $wpdb->last_error !== '' ? ' Database error: ' . sanitize_text_field((string) $wpdb->last_error) : '';
      throw new \RuntimeException('Could not read private event bookings for the rental synchronization.' . $detail);
    }

    $created = 0; $updated = 0; $skipped = 0; $dates = [];
    foreach ($bookings as $booking) {
      $booking_id = (int) ($booking['id'] ?? 0);
      $booking_status = sanitize_text_field((string) ($booking['status'] ?? ''));
      $is_cancelled = in_array(strtolower(trim($booking_status)), ['cancelled', 'canceled'], true);
      $start = (string) ($booking['reserved_start_at'] ?? '');
      $end = (string) ($booking['reserved_end_at'] ?? '');
      $start_dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start, wp_timezone());
      $end_dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $end, wp_timezone());
      if ($booking_id <= 0 || !$start_dt || !$end_dt || $end_dt <= $start_dt || $start_dt->format('Y-m-d H:i:s') !== $start || $end_dt->format('Y-m-d H:i:s') !== $end) {
        throw new \RuntimeException('A private event booking has an invalid reservation window; no rental row was synchronized.');
      }
      $report_date = $start_dt->setTimezone($report_timezone)->format('Y-m-d');
      $within_requested_range = $report_date >= $date_from && $report_date <= $date_to;
      $company = trim((string) ($booking['business_name'] ?? ''));
      $event_title = trim((string) (($booking['event_format'] ?? '') === 'movie' ? ($booking['movie_title'] ?? '') : ($booking['live_description'] ?? '')));
      $title_context = $company !== '' ? $company : ($event_title !== '' ? $event_title : trim((string) ($booking['customer_first_name'] ?? '') . ' ' . (string) ($booking['customer_last_name'] ?? '')));
      $title_context = $title_context !== '' ? $title_context : 'Booking ' . $booking_id;
      // Visibility controls who can attend, not whether this is a rental.
      $rental_type = ($booking['visibility'] ?? '') === 'public' ? 'Public Rental' : 'Private Rental';
      $rental_title = sanitize_text_field($rental_type . ' - ' . $title_context);
      $rental_title = function_exists('mb_substr') ? mb_substr($rental_title, 0, 190) : substr($rental_title, 0, 190);
      $customer_name = sanitize_text_field(trim((string) ($booking['customer_first_name'] ?? '') . ' ' . (string) ($booking['customer_last_name'] ?? '')));
      $invoice_status = sanitize_text_field((string) ($booking['invoice_status'] ?? ''));
      $doors_raw = (string) ($booking['doors_open_at'] ?? '');
      $doors_dt = $doors_raw !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $doors_raw, wp_timezone()) : false;
      $display_status = $is_cancelled ? 'Cancelled' : ($invoice_status !== '' && $invoice_status !== 'not_needed'
        ? ucfirst(str_replace('_', ' ', $invoice_status))
        : ucfirst(str_replace('_', ' ', $booking_status)));
      $payload = [
        'updated_at' => current_time('mysql'),
        'report_date' => $report_date,
        'rental_title' => $rental_title,
        'normalized_title' => self::normalize_title($rental_title),
        'rental_type' => $rental_type,
        'show_time' => $doors_dt && $doors_dt->format('Y-m-d H:i:s') === $doors_raw
          ? $doors_dt->setTimezone($report_timezone)->format('g:i A')
          : $start_dt->setTimezone($report_timezone)->format('g:i A'),
        'reserved_start_at' => $start,
        'reserved_end_at' => $end,
        'customer_name' => $customer_name,
        'status' => $display_status,
        'invoice_amount' => $is_cancelled ? 0.0 : round(max(0, (float) ($booking['total_price'] ?? 0)), 2),
        'source_type' => 'event_booking',
        'source_ref' => 'booking:' . $booking_id,
        'notes' => 'Synced from Roxy Event Booking #' . $booking_id . ($invoice_status !== '' ? ' (' . $display_status . ')' : ''),
      ];
      $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM `{$table}` WHERE source_type = %s AND source_ref = %s LIMIT 1",
        'event_booking', $payload['source_ref']
      ), ARRAY_A);
      if ($wpdb->last_error !== '') throw new \RuntimeException('Could not check the existing Grosses rental booking.');
      if (!$is_cancelled && function_exists('get_option')) {
        foreach (get_option('roxy_grosses_rental_invoice_links', []) as $link) {
          if ($link['booking'] !== $payload['source_ref']) continue;
          $payload['invoice_amount'] = ($link['rental_cents'] ?? 0) / 100;
          $payload['status'] = ($payload['invoice_amount'] ? '' : 'Complimentary / ') . ($link['label'] ?? $display_status);
          $payload['notes'] = 'Booking #' . $booking_id . '; Square invoice #' . $link['number'] . ' (concessions counted separately)';
          break;
        }
      }
      $existing_report_date = (string) ($existing['report_date'] ?? '');
      $was_in_requested_range = $existing_report_date >= $date_from && $existing_report_date <= $date_to;
      if (!$within_requested_range && !$was_in_requested_range && !$is_cancelled) continue;
      if ($existing) {
        if (!empty($existing['is_locked'])) {
          // A manager lock protects manual rental details, not source-of-truth
          // cancellation accounting. Keep the row and concessions, but never
          // leave a cancelled booking's invoice in Grosses.
          if ($is_cancelled && ((string) ($existing['status'] ?? '') !== 'Cancelled'
              || (int) round((float) ($existing['invoice_amount'] ?? 0) * 100) !== 0)) {
            $updated_locked = $wpdb->update($table, [
              'updated_at' => current_time('mysql'),
              'status' => 'Cancelled',
              'invoice_amount' => 0.0,
            ], ['id' => (int) $existing['id'], 'is_locked' => 1]);
            if ($updated_locked === false) throw new \RuntimeException('Could not clear the invoice for a cancelled, manager-locked rental.');
            $updated++;
            if ($was_in_requested_range) $dates[$existing_report_date] = true;
          } else {
            $skipped++;
          }
          continue;
        }
        $same = true;
        foreach ($payload as $column => $value) {
          if ($column === 'updated_at') continue;
          $old_value = $existing[$column] ?? null;
          if ($column === 'invoice_amount') {
            if ((int) round((float) $old_value * 100) !== (int) round((float) $value * 100)) { $same = false; break; }
            continue;
          }
          if ((string) ($old_value ?? '') !== (string) ($value ?? '')) { $same = false; break; }
        }
        if ($same) { $skipped++; if ($within_requested_range || $was_in_requested_range) $dates[$report_date] = true; continue; }
        if (!self::update_protected_row($table, $payload, (int) $existing['id'])) throw new \RuntimeException('Could not refresh a synchronized Grosses rental booking.');
        $updated++;
        if (!$is_cancelled && $existing_report_date !== '' && $existing_report_date !== $report_date) $dates[$existing_report_date] = true;
      } else {
        // If this reservation was already entered manually, preserve it and only
        // attach the exact interval/source identity needed for safe attribution.
        $manual = $wpdb->get_row($wpdb->prepare(
          "SELECT id,is_locked FROM `{$table}` WHERE report_date = %s AND normalized_title = %s AND show_time = %s LIMIT 1",
          $report_date, $payload['normalized_title'], $payload['show_time']
        ), ARRAY_A);
        if ($wpdb->last_error !== '') throw new \RuntimeException('Could not check for a manually entered Grosses rental.');
        if ($manual) {
          if (!empty($manual['is_locked'])) { $skipped++; continue; }
          $link_payload = ['updated_at' => current_time('mysql'), 'reserved_start_at' => $start, 'reserved_end_at' => $end,
            'source_type' => 'event_booking', 'source_ref' => $payload['source_ref']];
          if (!self::update_protected_row($table, $link_payload, (int) $manual['id'])) throw new \RuntimeException('Could not link the event booking to its existing Grosses rental row.');
          $updated++;
        } else {
          $payload['created_at'] = current_time('mysql');
          if ($wpdb->insert($table, $payload) === false) throw new \RuntimeException('Could not insert a synchronized Grosses rental booking.');
          $created++;
        }
      }
      if ($within_requested_range || $was_in_requested_range) $dates[$report_date] = true;
      if (!$is_cancelled && $existing && $existing_report_date !== '' && $existing_report_date !== $report_date) $dates[$report_date] = true;
    }
    return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'dates' => array_keys($dates)];
  }

  public static function ensure_row_lock_columns(): bool {
    global $wpdb;
    if ((string)get_option(self::ROW_LOCK_SCHEMA_OPTION, '') === '1') return true;
    foreach ([self::entries_table_name(),self::live_entries_table_name(),self::rental_entries_table_name(),self::legacy_weekly_table_name()] as $table) {
      $column=$wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'is_locked'");
      if ($wpdb->last_error !== '') return false;
      if (!$column && $wpdb->query("ALTER TABLE {$table} ADD is_locked TINYINT(1) NOT NULL DEFAULT 0") === false) return false;
      if (!$wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'is_locked'") || $wpdb->last_error !== '') return false;
    }
    update_option(self::ROW_LOCK_SCHEMA_OPTION, '1', false);
    return (string)get_option(self::ROW_LOCK_SCHEMA_OPTION, '') === '1';
  }

  /** One SQL predicate protects against a correction committed after the lookup. */
  private static function update_protected_row(string $table, array $payload, int $id, bool $manual = false): bool {
    global $wpdb;
    $where=['id'=>$id];
    if (!$manual) {
      $where['is_locked']=0;
      unset($payload['is_locked']);
    }
    if (self::$concession_allocation_lock !== null) {
      self::assert_concession_allocation_owner();
      $allowed_tables = [self::entries_table_name(), self::live_entries_table_name(), self::rental_entries_table_name()];
      if (!in_array($table, $allowed_tables, true) || $manual || !$payload) throw new \RuntimeException('Unexpected report write during concessions allocation.');
      $sets = [];
      $values = [];
      foreach ($payload as $column => $value) {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', (string) $column)) throw new \RuntimeException('Invalid report field during concessions allocation.');
        $sets[] = '`' . $column . '` = %s';
        $values[] = $value;
      }
      $values[] = $id;
      $values[] = self::$concession_allocation_lock;
      $sql = $wpdb->prepare(
        'UPDATE `' . $table . '` SET ' . implode(',', $sets) . ' WHERE `id` = %d AND `is_locked` = 0 AND IS_USED_LOCK(%s) = CONNECTION_ID()',
        ...$values
      );
      $result = $wpdb->query($sql);
      if ($result !== false) self::assert_concession_allocation_owner();
      if ($result === 0) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT id,is_locked FROM {$table} WHERE id=%d", $id), ARRAY_A);
        self::assert_concession_allocation_owner();
        if ($wpdb->last_error !== '' || !$row || !empty($row['is_locked'])) return false;
      }
    } else {
      $result=$wpdb->update($table,$payload,$where);
    }
    if ($result === false) return false;
    // A zero count can be a valid unchanged update, a missing row or a raced lock.
    if ($result === 0) {
      $row=$wpdb->get_row($wpdb->prepare("SELECT id,is_locked FROM {$table} WHERE id=%d",$id),ARRAY_A);
      if ($wpdb->last_error !== '' || !$row || (!$manual && !empty($row['is_locked']))) return false;
    }
    return true;
  }

  /** Serialize allocation reads/writes by date so competing pulls use one source snapshot. */
  public static function with_concession_allocation_lock(string $report_date, callable $operation) {
    global $wpdb;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $report_date)) throw new \InvalidArgumentException('Invalid concessions allocation date.');
    if (self::$concession_allocation_lock !== null) throw new \RuntimeException('A concessions allocation is already active on this connection.');
    $lock = 'roxy_grosses_alloc_' . substr(hash('sha256', self::entries_table_name() . '|' . $report_date), 0, 24);
    $owner = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    if ($owner <= 0 || $wpdb->last_error !== '') throw new \RuntimeException('Could not establish the concessions allocation database connection.');
    $claimed = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
    if ($wpdb->last_error !== '' || (string) $claimed !== '1') throw new \RuntimeException('A concessions allocation for this date is already running or its lock is unavailable.');
    self::$concession_allocation_lock = $lock;
    self::$concession_allocation_owner = $owner;
    self::$concession_allocation_db = $wpdb;
    try {
      self::assert_concession_allocation_owner();
      return $operation();
    } finally {
      $owner_db = self::$concession_allocation_db;
      if (is_object($owner_db) && (int) $owner_db->get_var('SELECT CONNECTION_ID()') === $owner
        && (int) $owner_db->get_var($owner_db->prepare('SELECT IS_USED_LOCK(%s)', $lock)) === $owner) {
        $owner_db->get_var($owner_db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
      }
      self::$concession_allocation_lock = null;
      self::$concession_allocation_owner = 0;
      self::$concession_allocation_db = null;
    }
  }

  /** Serialize a manual row edit against allocations for both its old and new report dates. */
  public static function with_report_edit_allocation_locks(array $report_dates, callable $operation) {
    global $wpdb;
    if (self::$concession_allocation_lock !== null) throw new \RuntimeException('A concessions allocation is already active on this connection.');
    $dates = [];
    foreach ($report_dates as $report_date) {
      $report_date = (string) $report_date;
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $report_date)) throw new \InvalidArgumentException('Invalid report date for a protected row edit.');
      $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $report_date, new \DateTimeZone('UTC'));
      $errors = \DateTimeImmutable::getLastErrors();
      if (!$parsed || $parsed->format('Y-m-d') !== $report_date || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))) {
        throw new \InvalidArgumentException('Invalid calendar date for a protected row edit.');
      }
      $dates[$report_date] = true;
    }
    $dates = array_keys($dates);
    sort($dates, SORT_STRING);
    if (!$dates) throw new \InvalidArgumentException('A protected row edit needs at least one report date.');
    $owner = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    if ($owner <= 0 || $wpdb->last_error !== '') throw new \RuntimeException('Could not establish the report-edit database connection.');
    $locks = [];
    foreach ($dates as $date) $locks[] = 'roxy_grosses_alloc_' . substr(hash('sha256', self::entries_table_name() . '|' . $date), 0, 24);
    $claimed = [];
    try {
      foreach ($locks as $lock) {
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
        if ($wpdb->last_error !== '' || (string) $result !== '1') throw new \RuntimeException('A Grosses allocation for this date is running; the row was not changed. Retry the edit.');
        $claimed[] = $lock;
      }
      foreach ($claimed as $lock) {
        $used_by = (int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $lock));
        if ($wpdb->last_error !== '' || $used_by !== $owner || (int) $wpdb->get_var('SELECT CONNECTION_ID()') !== $owner) {
          throw new \RuntimeException('The protected row-edit lock could not be verified; the row was not changed.');
        }
      }
      $result = $operation();
      foreach ($claimed as $lock) {
        $used_by = (int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $lock));
        if ($wpdb->last_error !== '' || $used_by !== $owner || (int) $wpdb->get_var('SELECT CONNECTION_ID()') !== $owner) {
          throw new \RuntimeException('The protected row-edit lock was lost; verify the row before retrying.');
        }
      }
      return $result;
    } finally {
      if ((int) $wpdb->get_var('SELECT CONNECTION_ID()') === $owner) {
        foreach (array_reverse($claimed) as $lock) {
          if ((int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $lock)) === $owner) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
      }
    }
  }

  /** Run all daily allocation writes atomically, only on verified InnoDB tables. */
  public static function with_concession_allocation_transaction(callable $operation) {
    global $wpdb;
    self::assert_concession_allocation_owner();
    $owner_db = self::$concession_allocation_db;
    $tables = [self::entries_table_name(), self::live_entries_table_name(), self::rental_entries_table_name()];
    foreach ($tables as $table) {
      $status = $owner_db->get_row($owner_db->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
      if ($owner_db->last_error !== '' || !is_array($status) || strcasecmp((string) ($status['Engine'] ?? ''), 'InnoDB') !== 0) {
        throw new \RuntimeException('Concessions allocation requires verified InnoDB report tables; no rows were changed.');
      }
    }
    $in_transaction = self::concession_allocation_transaction_state($owner_db);
    if ($in_transaction === null || $in_transaction !== '0') {
      $state = $owner_db->last_error !== '' ? 'query failed: ' . $owner_db->last_error : var_export($in_transaction, true);
      throw new \RuntimeException('The database transaction state is unavailable or already active (' . $state . '); no concessions rows were changed.');
    }
    $owner = self::$concession_allocation_owner;
    if ($owner_db->query('START TRANSACTION') === false) throw new \RuntimeException('Could not start the concessions allocation transaction.');
    $started = true;
    try {
      self::assert_concession_allocation_owner();
      if (self::concession_allocation_transaction_state($owner_db) !== '1') throw new \RuntimeException('The concessions transaction could not be verified.');
      $result = $operation();
      self::assert_concession_allocation_owner();
      if ($owner_db->query('COMMIT') === false) throw new \RuntimeException('The concessions allocation commit could not be confirmed.');
      $started = false;
      self::assert_concession_allocation_owner();
      if (self::concession_allocation_transaction_state($owner_db) !== '0') throw new \RuntimeException('The concessions allocation commit state could not be verified.');
      return $result;
    } catch (\Throwable $error) {
      if ($started && (int) $owner_db->get_var('SELECT CONNECTION_ID()') === $owner) {
        $rollback = $owner_db->query('ROLLBACK');
        if ($rollback === false) throw new \RuntimeException('Concessions allocation failed and rollback could not be confirmed; inspect this date before retrying.');
      }
      throw $error;
    }
  }

  private static function concession_allocation_transaction_state($db): ?string {
    $savepoint = 'roxy_alloc_probe_' . bin2hex(random_bytes(6));
    $was_suppressed = $db->suppress_errors(true);
    try {
      if ($db->query('SAVEPOINT `' . $savepoint . '`') === false) return null;
      if ($db->query('ROLLBACK TO SAVEPOINT `' . $savepoint . '`') === false) {
        $error = (string) $db->last_error;
        if (stripos($error, 'SAVEPOINT') === false || stripos($error, 'does not exist') === false) return null;
        $db->get_var('SELECT 1'); // Clear the expected no-active-transaction error.
        return $db->last_error === '' ? '0' : null;
      }
      if ($db->query('RELEASE SAVEPOINT `' . $savepoint . '`') === false) return null;
      return $db->last_error === '' ? '1' : null;
    } finally {
      $db->suppress_errors($was_suppressed);
    }
  }

  private static function assert_concession_allocation_owner(): void {
    global $wpdb;
    $owner_db = self::$concession_allocation_db;
    if (self::$concession_allocation_lock === null || self::$concession_allocation_owner <= 0
      || !is_object($owner_db) || $wpdb !== $owner_db
      || (int) $owner_db->get_var('SELECT CONNECTION_ID()') !== self::$concession_allocation_owner
      || (int) $owner_db->get_var($owner_db->prepare('SELECT IS_USED_LOCK(%s)', self::$concession_allocation_lock)) !== self::$concession_allocation_owner
      || $owner_db->last_error !== '') {
      throw new \RuntimeException('The concessions allocation lost its database owner; no further rows were changed.');
    }
  }

  private static function ensure_live_presale_column(): bool {
    global $wpdb;
    $table = self::live_entries_table_name();
    $column = $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'presale_qty'");
    if ($column && $wpdb->last_error === '') return true;
    if ($wpdb->last_error !== '') return false;
    if ($wpdb->query("ALTER TABLE {$table} ADD presale_qty INT UNSIGNED NOT NULL DEFAULT 0 AFTER theater_name") === false) return false;
    return (bool) $wpdb->get_var("SHOW COLUMNS FROM {$table} LIKE 'presale_qty'") && $wpdb->last_error === '';
  }

  private static function ensure_live_settlement_columns(): bool {
    global $wpdb;
    $table = self::live_entries_table_name();
    $columns = [
      'settlement_type' => "VARCHAR(16) NOT NULL DEFAULT 'none'",
      'settlement_value' => 'DECIMAL(9,4) NOT NULL DEFAULT 0.0000',
    ];
    foreach ($columns as $name => $definition) {
      $column = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", $name));
      if ($wpdb->last_error !== '') return false;
      if (!$column && $wpdb->query("ALTER TABLE {$table} ADD {$name} {$definition}") === false) return false;
      if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", $name)) || $wpdb->last_error !== '') return false;
    }
    return true;
  }

  private static function ensure_live_ticket_share_column(): bool {
    global $wpdb;
    $table = self::live_entries_table_name();
    $column = $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", 'roxy_ticket_share_percent'));
    if ($wpdb->last_error !== '') return false;
    if (!$column && $wpdb->query("ALTER TABLE {$table} ADD roxy_ticket_share_percent DECIMAL(5,2) NOT NULL DEFAULT 100.00") === false) return false;
    return (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM {$table} LIKE %s", 'roxy_ticket_share_percent')) && $wpdb->last_error === '';
  }

  private static function migrate_legacy_live_deals(): bool {
    global $wpdb;
    $option = 'roxy_grosses_live_deal_share_migrated';
    if (get_option($option, '') === '1') return true;
    $table = self::live_entries_table_name();
    $result = $wpdb->query("UPDATE {$table} SET roxy_ticket_share_percent = CASE WHEN settlement_type = 'percent' THEN GREATEST(0, LEAST(100, CASE WHEN settlement_value > 0 THEN settlement_value ELSE 100 + settlement_value END)) ELSE 100 END, settlement_value = CASE WHEN settlement_type = 'percent' THEN 0 ELSE settlement_value END, settlement_type = CASE WHEN settlement_type = 'percent' THEN 'none' ELSE settlement_type END");
    if ($result === false || $wpdb->last_error !== '') return false;
    return update_option($option, '1', false);
  }

  public static function live_settlement_amount(array $row): float {
    $split = self::live_financial_split($row);
    return round($split['roxy_ticket_share'] + $split['transfer_to_roxy'] - $split['ticket_gross'], 2);
  }

  public static function normalize_live_settlement_terms($type, $value): array {
    $type = in_array((string) $type, ['none', 'percent', 'flat'], true) ? (string) $type : 'none';
    $value = is_numeric($value) ? (float) $value : 0.0;
    if ($type === 'percent') return ['settlement_type' => $type, 'settlement_value' => round(max(-100, min(100, $value)), 4)];
    if ($type === 'flat') return ['settlement_type' => $type, 'settlement_value' => round(max(-99999.99, min(99999.99, $value)), 2)];
    return ['settlement_type' => 'none', 'settlement_value' => 0.0];
  }

  public static function live_financial_split(array $row): array {
    $ticket_gross = round((float) ($row['gross_total'] ?? 0), 2);
    $concessions_gross = round((float) ($row['concessions_total'] ?? 0), 2);
    if (array_key_exists('roxy_ticket_share_percent', $row)) {
      $share_percent = max(0, min(100, (float) $row['roxy_ticket_share_percent']));
    } elseif ((string) ($row['settlement_type'] ?? 'none') === 'percent') {
      $legacy_percent = (float) ($row['settlement_value'] ?? 0);
      $share_percent = max(0, min(100, $legacy_percent > 0 ? $legacy_percent : 100 + $legacy_percent));
    } else {
      $share_percent = 100.0;
    }
    $transfer = (string) ($row['settlement_type'] ?? 'none') === 'flat'
      ? round((float) ($row['settlement_value'] ?? 0), 2)
      : 0.0;
    $roxy_ticket_share = round($ticket_gross * $share_percent / 100, 2);
    $performer_ticket_share = round($ticket_gross - $roxy_ticket_share, 2);
    return [
      'ticket_gross' => $ticket_gross,
      'concessions_gross' => $concessions_gross,
      'roxy_share_percent' => $share_percent,
      'roxy_ticket_share' => $roxy_ticket_share,
      'performer_ticket_share' => $performer_ticket_share,
      'transfer_to_roxy' => $transfer,
      'roxy_net' => round($roxy_ticket_share + $transfer + $concessions_gross, 2),
      'performer_net' => round($performer_ticket_share - $transfer, 2),
    ];
  }

  public static function maybe_backfill_history(): void {
    global $wpdb;
    // These are one-time data migrations, not plugin-version synchronization.
    // Existing legacy version markers already mean completed; do not replay them.
    $pending = static fn(string $option): bool => (string)get_option($option, '') === '';
    if (!$pending(self::HISTORY_BACKFILL_OPTION) && !$pending(self::ENTRY_MIGRATION_OPTION)) return;
    $lock='roxy_grosses_migration_'.substr(hash('sha256', $wpdb->prefix),0,24);
    if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock)) !== '1') return;
    try {
      if ($pending(self::HISTORY_BACKFILL_OPTION)) {
        self::backfill_history_from_saved_reports();
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()',$lock)) !== '1') throw new \RuntimeException('Migration ownership was lost.');
        update_option(self::HISTORY_BACKFILL_OPTION, '1', false);
        if ($pending(self::HISTORY_BACKFILL_OPTION)) throw new \RuntimeException('History migration completion could not be saved.');
      }
      if ($pending(self::ENTRY_MIGRATION_OPTION)) {
        self::migrate_history_to_entries();
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()',$lock)) !== '1') throw new \RuntimeException('Migration ownership was lost.');
        update_option(self::ENTRY_MIGRATION_OPTION, '1', false);
        if ($pending(self::ENTRY_MIGRATION_OPTION)) throw new \RuntimeException('Entry migration completion could not be saved.');
      }
    } catch (\Throwable $e) {
      // Keep the website available and leave incomplete work retryable.
      error_log('Roxy Grosses data migration failed; retry pending.');
      add_action('admin_notices', static function (): void {
        if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p>Grosses historical migration is incomplete and will retry. Existing corrections were not replaced. Check storage/database health before running reporting.</p></div>';
      });
    } finally {
      $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
    }
  }

  private static function backfill_history_from_saved_reports(): void {
    global $wpdb;
    $table = self::table_name();
    [$maximum, $expected] = self::migration_read_boundary($table, 'saved reports');
    $cursor = $maximum + 1;
    $processed = 0;
    $seen = [];
    while ($cursor > 1) {
      $batch = $wpdb->get_results($wpdb->prepare(
        'SELECT id, mode, payload_json FROM ' . $table . ' WHERE id < %d AND id <= %d ORDER BY id DESC LIMIT %d',
        $cursor,
        $maximum,
        100
      ), ARRAY_A);
      if ($wpdb->last_error !== '' || !is_array($batch)) throw new \RuntimeException('Saved report migration page could not be read.');
      if (!$batch) break;
      foreach ($batch as $saved_report) {
        $id = (int) ($saved_report['id'] ?? 0);
        if ($id <= 0 || $id >= $cursor || $id > $maximum) throw new \RuntimeException('Saved report migration page was invalid or repeated.');
        $cursor = $id;
        $processed++;
        $payload = json_decode((string) ($saved_report['payload_json'] ?? ''), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)
          || !is_array($payload['rows'] ?? null) || !self::is_list($payload['rows'])) {
          throw new \RuntimeException('Saved report payload is malformed; history migration stopped for review.');
        }
        $rows = $payload['rows'];
        $fresh_rows = [];
        foreach ($rows as $row) {
          if (!is_array($row)) throw new \RuntimeException('Saved report contains a malformed history row.');
          $report_date = sanitize_text_field((string) ($row['report_date'] ?? ''));
          $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $report_date, new \DateTimeZone('UTC'));
          $date_errors = \DateTimeImmutable::getLastErrors();
          if (!$date || $date->format('Y-m-d') !== $report_date || ($date_errors && ($date_errors['warning_count'] || $date_errors['error_count']))) {
            throw new \RuntimeException('Saved report contains an invalid history date.');
          }
          $film_title = sanitize_text_field((string) ($row['film_title'] ?? $row['movie_title'] ?? ''));
          $show_time = sanitize_text_field((string) ($row['show_time'] ?? ''));
          if ($film_title === '') throw new \RuntimeException('Saved report contains a history row without a title.');
          $showing_id = max(0, (int) ($row['showing_id'] ?? 0));
          if ($showing_id <= 0) $showing_id = abs(crc32($report_date . '|' . strtolower($film_title) . '|' . strtolower($show_time)));
          $key = $report_date . '|' . $showing_id;
          if (isset($seen[$key])) continue;
          $seen[$key] = true;
          $fresh_rows[] = array_merge($row, ['film_title' => $film_title, 'show_time' => $show_time, 'showing_id' => $showing_id]);
        }
        if ($fresh_rows) self::upsert_history_rows($fresh_rows, (string) ($saved_report['mode'] ?? ''), $id, true);
      }
      if (count($batch) < 100) break;
    }
    if ($processed !== $expected) throw new \RuntimeException('Saved report rows changed or could not be read through the fixed migration boundary.');
  }

  private static function migrate_history_to_entries(): void {
    global $wpdb;
    $table = self::history_table_name();
    [$maximum, $expected] = self::migration_read_boundary($table, 'legacy history');
    $cursor_id = 0;
    $processed = 0;
    while ($processed < $expected) {
      $sql = 'SELECT id, report_date, showing_id, show_time, theater_name, film_title, general_qty, discount_qty, group_qty, total_tickets, gross_total, source_mode, source_report_id FROM ' . $table;
      $sql .= ' WHERE id <= %d AND id > %d ORDER BY id ASC LIMIT %d';
      $rows = $wpdb->get_results($wpdb->prepare($sql, $maximum, $cursor_id, 100), ARRAY_A);
      if ($wpdb->last_error !== '' || !is_array($rows)) throw new \RuntimeException('Legacy history migration page could not be read.');
      if (!$rows) break;
      $entries = [];
      foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $row_date = (string) ($row['report_date'] ?? '');
        $source_title = (string) ($row['film_title'] ?? '');
        $row_title = sanitize_text_field($source_title);
        $parsed_date = \DateTimeImmutable::createFromFormat('!Y-m-d', $row_date, new \DateTimeZone('UTC'));
        $date_errors = \DateTimeImmutable::getLastErrors();
        if (!$parsed_date || $parsed_date->format('Y-m-d') !== $row_date || ($date_errors && ($date_errors['warning_count'] || $date_errors['error_count']))) {
          throw new \RuntimeException('Legacy history contains an invalid report date; migration stopped for review.');
        }
        if ($row_title === '') throw new \RuntimeException('Legacy history contains a row without a title; migration stopped for review.');
        if ($id <= 0 || $id > $maximum) throw new \RuntimeException('Legacy history migration page was invalid or repeated.');
        // A unique numeric source key avoids collation and sanitization
        // differences between stored titles and the keyset cursor.
        $cursor_id = $id;
        $processed++;
        $entries[] = [
          'report_date' => (string) ($row['report_date'] ?? ''),
          'movie_title' => (string) ($row['film_title'] ?? ''),
          'show_time' => (string) ($row['show_time'] ?? ''),
          'showing_id' => max(0, (int) ($row['showing_id'] ?? 0)),
          'theater_name' => (string) ($row['theater_name'] ?? ''),
          'general_qty' => max(0, (int) ($row['general_qty'] ?? 0)),
          'discount_qty' => max(0, (int) ($row['discount_qty'] ?? 0)),
          'group_qty' => max(0, (int) ($row['group_qty'] ?? 0)),
          'subscriber_qty' => 0,
          'live_qty' => 0,
          'other_qty' => 0,
          'total_tickets' => max(0, (int) ($row['total_tickets'] ?? 0)),
          'gross_total' => round((float) ($row['gross_total'] ?? 0), 2),
          'source_type' => 'saved_report_migration',
          'source_ref' => (string) ($row['source_mode'] ?? ''),
          'source_report_id' => !empty($row['source_report_id']) ? (int) $row['source_report_id'] : null,
          'notes' => 'Migrated from historical grosses rows',
        ];
      }
      // History does not contain all current fields; never replace a current row.
      self::upsert_entries($entries, 'skip');
      if (count($rows) < 100) break;
    }
    if ($processed !== $expected) throw new \RuntimeException('Legacy history rows changed or could not be read through the fixed migration boundary.');
  }

  /** Capture fixed ID and row-count boundaries before a retryable, paged one-time migration. */
  private static function migration_read_boundary(string $table, string $label): array {
    global $wpdb;
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) throw new \RuntimeException('Invalid ' . $label . ' migration table.');
    $maximum = $wpdb->get_var('SELECT COALESCE(MAX(id), 0) FROM ' . $table);
    if ($wpdb->last_error !== '' || !is_numeric($maximum)) throw new \RuntimeException('Could not establish the ' . $label . ' migration boundary.');
    $expected = $wpdb->get_var('SELECT COUNT(*) FROM ' . $table . ' WHERE id <= ' . (int) $maximum);
    if ($wpdb->last_error !== '' || !is_numeric($expected)) throw new \RuntimeException('Could not count the ' . $label . ' migration boundary.');
    return [(int) $maximum, (int) $expected];
  }

  public static function create_report(string $report_end_date, int $lookback_days, string $mode, string $status, array $summary, array $rows): int {
    global $wpdb;
    $now = current_time('mysql');
    $ok = $wpdb->insert(self::table_name(), [
      'created_at' => $now,
      'updated_at' => $now,
      'report_end_date' => $report_end_date,
      'lookback_days' => max(0, $lookback_days),
      'mode' => sanitize_text_field($mode),
      'status' => sanitize_text_field($status),
      'summary_gross' => round((float) ($summary['gross_total'] ?? 0), 2),
      'summary_tickets' => max(0, (int) ($summary['total_tickets'] ?? 0)),
      'row_count' => count($rows),
      'emailed_at' => $status === 'emailed' ? $now : null,
      'payload_json' => wp_json_encode(['summary' => $summary, 'rows' => array_values($rows)]),
    ]);
    return $ok ? (int) $wpdb->insert_id : 0;
  }

  public static function mark_emailed(int $report_id): bool {
    global $wpdb;
    $ok = $wpdb->update(self::table_name(), [
      'updated_at' => current_time('mysql'),
      'status' => 'emailed',
      'emailed_at' => current_time('mysql'),
    ], ['id' => $report_id]);
    return $ok !== false;
  }

  public static function get_report(int $report_id): ?array {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table_name() . ' WHERE id = %d', $report_id), ARRAY_A);
    if (!$row) {
      return null;
    }
    $payload = json_decode((string) $row['payload_json'], true);
    $row['summary'] = is_array($payload['summary'] ?? null) ? $payload['summary'] : [];
    $row['rows'] = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
    $row['refund_review'] = self::refund_reviews([$report_id])[$report_id] ?? [];
    return $row;
  }

  public static function get_saved_report(int $report_id): ?array {
    $report = self::get_report($report_id);
    if (!$report) return null;
    // Leave the original audit record intact. Older snapshots used attendance.
    $report['rows'] = Reporter::studio_rows($report['rows']);
    $paid = array_sum(array_column($report['rows'], 'total_tickets'));
    $report['summary_tickets'] = $report['summary']['paid_tickets'] = $report['summary']['total_tickets'] = $paid;
    $report['row_count'] = count($report['rows']);
    unset($report['payload_json']);
    return $report;
  }

  public static function list_reports(int $limit = 50): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT id, created_at, report_end_date, lookback_days, mode, status, summary_gross, summary_tickets, row_count, emailed_at, payload_json
       FROM ' . self::table_name() . ' ORDER BY report_end_date DESC, id DESC LIMIT %d',
      max(1, min(200, $limit))
    ), ARRAY_A);
    if (!is_array($rows)) return [];
    $reviews = self::refund_reviews(array_column($rows, 'id'));
    foreach ($rows as &$row) {
      $row['refund_review'] = $reviews[(int) $row['id']] ?? [];
      $payload = json_decode((string) $row['payload_json'], true);
      unset($row['payload_json']);
      $row['summary_tickets'] = 0;
      $row['row_count'] = 0;
      foreach (($payload['rows'] ?? []) as $item) {
        $paid = self::studio_paid_count($item);
        if ($paid || !empty($item['refund_adjusted'])) $row['row_count']++;
        $row['summary_tickets'] += $paid;
      }
    }
    unset($row);
    return $rows;
  }

  public static function list_saved_reports(int $limit = 50): array {
    return self::list_reports($limit);
  }

  public static function insert_log(string $event_type, string $mode, ?int $report_id, ?string $report_end_date, bool $success, string $message, array $context = []): int {
    global $wpdb;
    $ok = $wpdb->insert(self::log_table_name(), [
      'created_at' => current_time('mysql'),
      'event_type' => sanitize_text_field($event_type),
      'mode' => sanitize_text_field($mode),
      'report_id' => $report_id ?: null,
      'report_end_date' => $report_end_date ?: null,
      'success' => $success ? 1 : 0,
      'message' => sanitize_text_field($message),
      'context_json' => wp_json_encode($context),
    ]);
    if ($ok) {
      return (int) $wpdb->insert_id;
    }
    // Do not include caller data or try logging through the database again.
    error_log('Roxy Grosses: audit log insert failed.');
    return 0;
  }

  /** Persist unmatched Square lines without changing any report or allocation rows. */
  public static function record_unmatched_concession_lines(string $report_date, array $lines): int {
    global $wpdb;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $report_date)) throw new \InvalidArgumentException('Invalid unmatched-concessions report date.');
    $table = self::unmatched_concession_table_name();
    $now = current_time('mysql', true);
    $recorded = 0;
    foreach ($lines as $line) {
      if (!is_array($line) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($line['fingerprint'] ?? ''))
        || !is_int($line['amount_cents'] ?? null) || $line['amount_cents'] <= 0) throw new \InvalidArgumentException('Malformed unmatched Square concession line.');
      $sql = $wpdb->prepare(
        "INSERT INTO {$table} (fingerprint,report_date,square_order_id,square_line_uid,catalog_object_id,item_name,closed_at,amount_cents,reason,status,occurrences,first_seen_at,last_seen_at)
         VALUES (%s,%s,%s,%s,%s,%s,%s,%d,%s,'open',1,%s,%s)
         ON DUPLICATE KEY UPDATE report_date=VALUES(report_date),square_order_id=VALUES(square_order_id),square_line_uid=VALUES(square_line_uid),catalog_object_id=VALUES(catalog_object_id),item_name=VALUES(item_name),closed_at=VALUES(closed_at),amount_cents=VALUES(amount_cents),reason=VALUES(reason),status='open',occurrences=LEAST(occurrences+1,4294967295),last_seen_at=VALUES(last_seen_at),resolved_at=NULL,resolved_by=NULL",
        (string) $line['fingerprint'], $report_date,
        substr(sanitize_text_field((string) ($line['square_order_id'] ?? '')), 0, 191),
        substr(sanitize_text_field((string) ($line['square_line_uid'] ?? '')), 0, 191),
        substr(sanitize_text_field((string) ($line['catalog_object_id'] ?? '')), 0, 191),
        substr(sanitize_text_field((string) ($line['item_name'] ?? '')), 0, 255),
        substr(sanitize_text_field((string) ($line['closed_at'] ?? '')), 0, 64),
        $line['amount_cents'], substr(sanitize_text_field((string) ($line['reason'] ?? 'no_show_row_match')), 0, 96), $now, $now
      );
      if ($wpdb->query($sql) === false || $wpdb->last_error !== '') throw new \RuntimeException('Could not persist all unmatched Square concession lines for manager review.');
      $recorded++;
    }
    return $recorded;
  }

  /** Read a bounded recent queue; open items are always shown before resolved history. */
  public static function list_unmatched_concession_lines(string $status = 'all', int $limit = 100): array {
    global $wpdb;
    if (!in_array($status, ['all', 'open', 'resolved'], true)) throw new \InvalidArgumentException('Invalid unmatched-concession status filter.');
    $where = $status === 'all' ? '' : $wpdb->prepare(' WHERE status = %s', $status);
    $rows = $wpdb->get_results('SELECT id,fingerprint,report_date,square_order_id,square_line_uid,catalog_object_id,item_name,closed_at,amount_cents,reason,status,occurrences,first_seen_at,last_seen_at,resolved_at,resolved_by FROM ' . self::unmatched_concession_table_name() . $where . ' ORDER BY (status = \'open\') DESC,last_seen_at DESC,id DESC LIMIT ' . max(1, min(500, $limit)), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) throw new \RuntimeException('Could not read the unmatched Square concessions review queue.');
    return $rows;
  }

  /** Resolve only an open queue item; this does not edit Grosses rows or Square data. */
  public static function resolve_unmatched_concession_line(int $id): bool {
    global $wpdb;
    if ($id <= 0) return false;
    $changed = $wpdb->update(self::unmatched_concession_table_name(), [
      'status' => 'resolved',
      'resolved_at' => current_time('mysql', true),
      'resolved_by' => function_exists('get_current_user_id') ? get_current_user_id() : 0,
    ], ['id' => $id, 'status' => 'open']);
    if ($changed === false || $wpdb->last_error !== '') throw new \RuntimeException('Could not resolve the unmatched Square concession queue item.');
    return $changed === 1;
  }

  /** Immutable emailed snapshots are flagged separately, never rewritten/resent. */
  public static function flag_emailed_refund_changes(string $date, array $new_rows): array {
    return self::with_refund_review_lock(static fn() => self::flag_emailed_report_changes_locked($date, $new_rows, self::refund_review_lock_name(), false));
  }

  /** Closed-day reconciliation is scoped to the provisional report for that exact sale date. */
  public static function flag_emailed_closed_day_changes(string $date, array $new_rows): array {
    return self::with_refund_review_lock(static fn() => self::flag_emailed_report_changes_locked($date, $new_rows, self::refund_review_lock_name(), true));
  }

  /** Read the post-upsert row state, including protected manual values and rebalanced allocations. */
  public static function closed_day_report_rows(string $date): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT report_date, movie_title AS film_title, show_time, showing_id, theater_name, general_qty, discount_qty, group_qty, live_qty, total_tickets, gross_total, concessions_total
       FROM ' . self::entries_table_name() . ' WHERE report_date = %s ORDER BY id ASC',
      $date
    ), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) throw new \RuntimeException('Could not read final closed-day Grosses rows for manager review.');
    return $rows;
  }

  private static function refund_review_lock_name(): string {
    return 'roxy_grosses_refund_review_' . substr(hash('sha256', self::table_name()), 0, 24);
  }

  /** Serialize review evidence and the managed movie email decision/dispatch. */
  public static function with_refund_review_lock(callable $operation) {
    global $wpdb;
    $lock = self::refund_review_lock_name();
    $outermost = self::$refund_review_lock_depth === 0;
    if ($outermost && (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) throw new \RuntimeException('Refund review or report email is already running, or its lock is unavailable. Retry after it completes.');
    self::$refund_review_lock_depth++;
    try {
      self::assert_refund_review_lock();
      return $operation();
    } finally {
      self::$refund_review_lock_depth--;
      if ($outermost) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
  }

  public static function assert_refund_review_lock(): void {
    global $wpdb;
    if (self::$refund_review_lock_depth < 1 || (int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::refund_review_lock_name())) !== 1) throw new \RuntimeException('Reporting lost its refund-review lock. No further email dispatch is permitted.');
  }

  private static function flag_emailed_report_changes_locked(string $date, array $new_rows, string $lock, bool $closed_day_only): array {
    global $wpdb;
    $after = self::studio_report_projection($date, $new_rows);
    $flagged = [];
    $cursor = 0;
    $date_filter = $closed_day_only ? 'report_end_date = %s' : 'report_end_date >= %s';
    do {
      $reports = $wpdb->get_results($wpdb->prepare('SELECT id, payload_json FROM ' . self::table_name() . " WHERE status = 'emailed' AND {$date_filter} AND id > %d ORDER BY id ASC LIMIT 50", $date, $cursor), ARRAY_A);
      if ($wpdb->last_error || !is_array($reports)) throw new \RuntimeException('Could not check emailed reports for changes.');
      foreach ($reports as $report) {
        $cursor = (int) $report['id'];
        $payload = json_decode($report['payload_json'], true);
        if (!is_array($payload) || !is_array($payload['rows'] ?? null) || !self::is_list($payload['rows'])) throw new \RuntimeException('A saved report snapshot is unreadable; manager review requires attention.');
        $before = self::studio_report_projection($date, $payload['rows']);
        if ($before === $after || (!$closed_day_only && !$before)) continue;
        self::ensure_refund_review_schema();
        $table = $wpdb->prefix . self::REFUND_REVIEW_TABLE;
        $existing = $wpdb->get_var($wpdb->prepare("SELECT changes_json FROM $table WHERE report_id = %d", $cursor));
        if ($wpdb->last_error) throw new \RuntimeException('Could not read refund review evidence.');
        $changes = $existing === null ? [] : json_decode($existing, true);
        if (!is_array($changes)) throw new \RuntimeException('Existing refund review evidence is unreadable.');
        $changes[$date] = ['reason' => $closed_day_only ? 'closed_day_refresh' : 'refund_correction', 'before' => $before, 'after' => $after];
        ksort($changes);
        $json = wp_json_encode($changes);
        if (!is_string($json)) throw new \RuntimeException('Could not encode refund review evidence.');
        if ($json !== $existing) {
          if ((int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock)) !== 1) throw new \RuntimeException('Refund review lost its database lock. Retry before sending.');
          $now = current_time('mysql');
          $result = $wpdb->query($wpdb->prepare("INSERT INTO $table (report_id, created_at, updated_at, changes_json) VALUES (%d, %s, %s, %s) ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at), changes_json = VALUES(changes_json)", $cursor, $now, $now, $json));
          if ($result === false) throw new \RuntimeException('Could not save refund review flag. No automatic corrected report was sent.');
        }
        $flagged[] = $cursor;
      }
    } while (count($reports) === 50);
    return $flagged;
  }

  public static function refund_reviews(array $report_ids): array {
    global $wpdb;
    $ids = array_values(array_unique(array_filter(array_map('intval', $report_ids), static fn($id) => $id > 0)));
    if (!$ids || !self::refund_review_schema_present()) return [];
    $rows = $wpdb->get_results('SELECT report_id, changes_json FROM ' . $wpdb->prefix . self::REFUND_REVIEW_TABLE . ' WHERE report_id IN (' . implode(',', $ids) . ')', ARRAY_A);
    if ($wpdb->last_error || !is_array($rows)) throw new \RuntimeException('Could not read refund review flags.');
    $reviews = [];
    foreach ($rows as $row) {
      $changes = json_decode($row['changes_json'], true);
      if (!is_array($changes)) throw new \RuntimeException('Unreadable refund review flag.');
      $reviews[(int) $row['report_id']] = $changes;
    }
    return $reviews;
  }

  private static function studio_paid_count(array $row): int {
    return max(0, (int) ($row['general_qty'] ?? 0)) + max(0, (int) ($row['discount_qty'] ?? 0)) + max(0, (int) ($row['group_qty'] ?? 0));
  }

  private static function studio_report_projection(string $date, array $rows): array {
    $projection = [];
    foreach ($rows as $row) {
      if (!is_array($row)) throw new \RuntimeException('A saved studio report row is unreadable.');
      if (($row['report_date'] ?? '') !== $date) continue;
      $tickets = self::studio_paid_count($row);
      if ($tickets <= 0) continue;
      $projection[] = [(int) ($row['showing_id'] ?? 0), (string) ($row['show_time'] ?? ''), (string) ($row['film_title'] ?? $row['movie_title'] ?? ''), (int) ($row['general_qty'] ?? 0), (int) ($row['discount_qty'] ?? 0), (int) ($row['group_qty'] ?? 0), $tickets, number_format((float) ($row['gross_total'] ?? 0), 2, '.', ''), number_format((float) ($row['concessions_total'] ?? 0), 2, '.', '')];
    }
    sort($projection);
    return $projection;
  }

  /** Refund refresh changes ticket columns only: never allocations/metadata/locks. */
  public static function nominal_ticket_prices_for_showing(string $date, int $showing_id, array $fallback, bool $require_baseline = false, array $required_categories = []): array {
    global $wpdb;
    $cursor = PHP_INT_MAX;
    do {
      $reports = $wpdb->get_results($wpdb->prepare('SELECT id, payload_json FROM ' . self::table_name() . " WHERE status = 'emailed' AND report_end_date >= %s AND id < %d ORDER BY id DESC LIMIT 50", $date, $cursor), ARRAY_A);
      if ($wpdb->last_error || !is_array($reports)) throw new \RuntimeException('Could not read original studio prices for a refund.');
      foreach ($reports as $saved) {
        $cursor = (int) $saved['id'];
        $payload = json_decode($saved['payload_json'], true);
        if (!is_array($payload['rows'] ?? null) || !self::is_list($payload['rows'])) throw new \RuntimeException('Original studio price evidence is unreadable.');
        $matching = [];
        foreach ($payload['rows'] as $row) {
          if (!is_array($row)) throw new \RuntimeException('Original studio price row is unreadable.');
          if (($row['report_date'] ?? '') !== $date || (int) ($row['showing_id'] ?? 0) !== $showing_id) continue;
          $matching[] = $row;
        }
        if (count($matching) > 1) throw new \RuntimeException('Original studio price evidence has duplicate showing rows. Review it manually.');
        if ($matching) {
          $row = $matching[0];
          $quantity = 0;
          foreach (['general','discount','group','live'] as $category) {
            $qty = $row[$category . '_qty'] ?? 0;
            if (!is_numeric($qty) || !is_finite((float) $qty) || (float) $qty < 0 || (float) $qty !== (float) (int) $qty) throw new \RuntimeException('Invalid original studio ticket quantities.');
            $quantity += (int) $qty;
          }
          if ($quantity > 0) {
            $prices = self::prices_from_nominal_baseline($row, $fallback);
            if ($require_baseline && !self::has_required_nominal_categories($row, $required_categories)) continue;
            return $prices;
          }
        }
      }
    } while (count($reports) === 50);
    if (!$require_baseline) return $fallback;
    $rows = $wpdb->get_results($wpdb->prepare('SELECT general_qty, discount_qty, group_qty, live_qty, gross_total FROM ' . self::entries_table_name() . ' WHERE report_date = %s AND showing_id = %d LIMIT 2', $date, $showing_id), ARRAY_A);
    if ($wpdb->last_error || !is_array($rows) || count($rows) !== 1) throw new \RuntimeException('No unique original nominal-price evidence exists for this past refund. Review the sale day manually.');
    $prices = self::prices_from_nominal_baseline($rows[0], $fallback);
    if (!self::has_required_nominal_categories($rows[0], $required_categories)) throw new \RuntimeException('Original nominal price evidence is missing for a remaining ticket category. Review the sale day manually.');
    return $prices;
  }

  private static function has_required_nominal_categories(array $row, array $required_categories): bool {
    $allowed = ['general', 'discount', 'group', 'live'];
    $seen = [];
    foreach ($required_categories as $category) {
      if (!is_string($category) || !in_array($category, $allowed, true)) throw new \RuntimeException('A remaining ticket category is invalid; original nominal prices need review.');
      if (isset($seen[$category])) continue;
      $seen[$category] = true;
      $quantity = $row[$category . '_qty'] ?? 0;
      if (!is_numeric($quantity) || !is_finite((float) $quantity) || (float) $quantity < 0 || (float) $quantity !== (float) (int) $quantity) throw new \RuntimeException('Invalid original studio ticket quantities.');
      if ((int) $quantity <= 0) return false;
    }
    return true;
  }

  private static function prices_from_nominal_baseline(array $row, array $fallback): array {
    $nonzero = [];
    foreach (['general','discount','group','live'] as $category) {
      $qty = $row[$category . '_qty'] ?? 0;
      if (!is_numeric($qty) || (float) $qty < 0 || (float) $qty !== (float) (int) $qty) throw new \RuntimeException('Invalid original studio ticket quantities.');
      if ((int) $qty > 0) $nonzero[$category] = (int) $qty;
    }
    if (!$nonzero) throw new \RuntimeException('Original nominal ticket prices cannot be inferred from an empty historical row. Review it manually.');
    $prices = $fallback;
    foreach ($nonzero as $category => $qty) {
      $gross = $row[$category . '_gross'] ?? (count($nonzero) === 1 ? ($row['gross_total'] ?? null) : null);
      if (!is_numeric($gross) || !is_finite((float) $gross) || (float) $gross < 0) throw new \RuntimeException('Original nominal category prices are unavailable; no historical repricing was applied.');
      $scaled = (float) $gross * 100;
      if (!is_finite($scaled) || $scaled >= PHP_INT_MAX || abs($scaled - round($scaled)) > 0.000001) throw new \RuntimeException('Original nominal price evidence has invalid fractional cents. Review it manually.');
      $cents = (int) round($scaled);
      if ($cents % $qty !== 0) throw new \RuntimeException('Original nominal price evidence is ambiguous; review the refund manually.');
      $prices[$category] = (float) (($cents / $qty) / 100);
    }
    return $prices;
  }

  public static function update_refunded_movie_quantities(array $reports): array {
    global $wpdb;
    $updated = 0; $protected = 0;
    foreach ($reports as $report) {
      if (empty($report['refund_adjusted'])) continue;
      $candidates = $wpdb->get_results($wpdb->prepare('SELECT id, is_locked FROM ' . self::entries_table_name() . ' WHERE report_date = %s AND ((showing_id = %d AND showing_id > 0) OR (normalized_title = %s AND show_time = %s)) LIMIT 2', (string) $report['report_date'], (int) ($report['showing_id'] ?? 0), self::normalize_title((string) $report['film_title']), (string) ($report['show_time'] ?? '')), ARRAY_A);
      if ($wpdb->last_error || !is_array($candidates)) throw new \RuntimeException('Could not find the original refunded movie row.');
      if (count($candidates) !== 1) throw new \RuntimeException('A refunded original showing has no unique stored movie row. Review it before refreshing historical figures.');
      $existing = $candidates[0];
      if (!empty($existing['is_locked'])) { $protected++; continue; }
      $payload = ['updated_at' => current_time('mysql')];
      foreach (['general_qty', 'discount_qty', 'group_qty', 'live_qty', 'total_tickets'] as $field) $payload[$field] = max(0, (int) ($report[$field] ?? 0));
      $payload['gross_total'] = round((float) ($report['gross_total'] ?? 0), 2);
      if (!self::update_protected_row(self::entries_table_name(), $payload, (int) $existing['id'])) {
        if ($wpdb->last_error) throw new \RuntimeException('Could not refresh refunded movie ticket totals. Retry after storage recovery.');
        $protected++;
      } else $updated++;
    }
    return ['updated' => $updated, 'protected' => $protected];
  }

  private static function refund_review_schema_present(): bool {
    global $wpdb;
    if (self::$refund_review_schema_exists !== null) return self::$refund_review_schema_exists;
    $table = $wpdb->prefix . self::REFUND_REVIEW_TABLE;
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ($wpdb->last_error) throw new \RuntimeException('Could not verify refund review storage.');
    return self::$refund_review_schema_exists = ($found === $table);
  }

  private static function ensure_refund_review_schema(): void {
    global $wpdb;
    if (self::refund_review_schema_present()) return;
    $table = $wpdb->prefix . self::REFUND_REVIEW_TABLE;
    if ($wpdb->query("CREATE TABLE IF NOT EXISTS $table (report_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, changes_json LONGTEXT NOT NULL, PRIMARY KEY (report_id)) ENGINE=InnoDB " . $wpdb->get_charset_collate()) === false) throw new \RuntimeException('Could not create refund review storage.');
    self::$refund_review_schema_exists = null;
    if (!self::refund_review_schema_present()) throw new \RuntimeException('Refund review storage is unavailable.');
  }

  public static function count_logs(array $filters = []): int {
    global $wpdb;
    [$where, $params] = self::log_where_sql($filters);
    $sql = 'SELECT COUNT(*) FROM ' . self::log_table_name() . ' ' . $where;
    return (int) $wpdb->get_var(self::prepare_query($sql, $params));
  }

  public static function list_logs(array $filters = [], int $limit = 100, int $offset = 0): array {
    global $wpdb;
    [$where, $params] = self::log_where_sql($filters);
    $params[] = max(1, min(500, $limit));
    $params[] = max(0, $offset);
    $sql = 'SELECT id, created_at, event_type, mode, report_id, report_end_date, success, message
       FROM ' . self::log_table_name() . ' ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function upsert_history_rows(array $rows, string $source_mode = '', ?int $report_id = null, bool $insert_only = false): int {
    global $wpdb;
    $count = 0;
    $now = current_time('mysql');

    foreach ($rows as $row) {
      $report_date = sanitize_text_field((string) ($row['report_date'] ?? ''));
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $report_date)) {
        continue;
      }
      $film_title = sanitize_text_field((string) ($row['film_title'] ?? $row['movie_title'] ?? ''));
      $show_time = sanitize_text_field((string) ($row['show_time'] ?? ''));
      $showing_id = max(0, (int) ($row['showing_id'] ?? 0));
      if ($showing_id <= 0) {
        $showing_id = abs(crc32($report_date . '|' . strtolower($film_title) . '|' . strtolower($show_time)));
      }

      if ($insert_only) {
        $existing=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.self::history_table_name().' WHERE report_date=%s AND showing_id=%d LIMIT 1',$report_date,$showing_id));
        if ($wpdb->last_error !== '') throw new \RuntimeException('History lookup failed; migration stopped without replacing data.');
        if ($existing) continue;
      }
      $write=$insert_only?'insert':'replace';
      $ok = $wpdb->$write(self::history_table_name(), [
        'created_at' => $now,
        'updated_at' => $now,
        'report_date' => $report_date,
        'showing_id' => $showing_id,
        'show_time' => $show_time,
        'theater_name' => sanitize_text_field((string) ($row['theater_name'] ?? '')),
        'film_title' => $film_title,
        'general_qty' => max(0, (int) ($row['general_qty'] ?? 0)),
        'discount_qty' => max(0, (int) ($row['discount_qty'] ?? 0)),
        'group_qty' => max(0, (int) ($row['group_qty'] ?? 0)),
        'total_tickets' => max(0, (int) ($row['total_tickets'] ?? 0)),
        'gross_total' => round((float) ($row['gross_total'] ?? 0), 2),
        'source_mode' => sanitize_text_field($source_mode),
        'source_report_id' => $report_id ?: null,
      ]);

      if ($ok !== false) {
        $count++;
      } else {
        throw new \RuntimeException('Grosses history write failed. Some earlier rows may have saved; retry after storage recovery.');
      }
    }

    return $count;
  }

  public static function history_rows_for_year(int $year): array {
    global $wpdb;
    $start = sprintf('%04d-01-01', $year);
    $end = sprintf('%04d-12-31', $year);
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT report_date, showing_id, show_time, theater_name, film_title, general_qty, discount_qty, group_qty, total_tickets, gross_total
       FROM ' . self::history_table_name() . '
       WHERE report_date BETWEEN %s AND %s
       ORDER BY report_date ASC, show_time ASC, film_title ASC, showing_id ASC',
      $start,
      $end
    ), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function entry_rows_for_year(int $year): array {
    global $wpdb;
    $start = sprintf('%04d-01-01', $year);
    $end = sprintf('%04d-12-31', $year);
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT report_date, showing_id, show_time, theater_name, movie_title, general_qty, discount_qty, group_qty, subscriber_qty, live_qty, other_qty, total_tickets, gross_total, source_type, source_file
       FROM ' . self::entries_table_name() . '
       WHERE report_date BETWEEN %s AND %s
       ORDER BY report_date ASC, show_time ASC, movie_title ASC, showing_id ASC',
      $start,
      $end
    ), ARRAY_A);

    if (!is_array($rows)) {
      return [];
    }

    return array_map(static function (array $row): array {
      $row['film_title'] = (string) ($row['movie_title'] ?? '');
      return $row;
    }, $rows);
  }

  public static function history_rows_all(): array {
    global $wpdb;
    $rows = $wpdb->get_results(
      'SELECT report_date, showing_id, show_time, theater_name, film_title, general_qty, discount_qty, group_qty, total_tickets, gross_total, source_mode, source_report_id
       FROM ' . self::history_table_name() . ' ORDER BY report_date ASC, film_title ASC',
      ARRAY_A
    );
    if ($wpdb->last_error !== '') throw new \RuntimeException('Grosses history read failed; migration remains incomplete.');
    return is_array($rows) ? $rows : [];
  }

  public static function normalize_title(string $title): string {
    $title = strtolower(trim($title));
    $title = preg_replace('/\s+/', ' ', $title) ?? $title;
    $title = str_replace(['—', '–'], '-', $title);
    return trim($title);
  }

  public static function upsert_entries(array $rows, string $mode = 'update'): array {
    global $wpdb;

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $table = self::entries_table_name();
    $now = current_time('mysql');

    foreach ($rows as $row) {
      $report_date = sanitize_text_field((string) ($row['report_date'] ?? ''));
      $movie_title = sanitize_text_field((string) ($row['movie_title'] ?? $row['film_title'] ?? ''));
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $report_date) || $movie_title === '') {
        $skipped++;
        continue;
      }

      $show_time = sanitize_text_field((string) ($row['show_time'] ?? ''));
      $showing_id = !empty($row['showing_id']) ? max(0, (int) $row['showing_id']) : 0;
      $normalized_title = self::normalize_title($movie_title);
      $existing = self::find_existing_entry($report_date, $normalized_title, $show_time, $showing_id);
      if ($existing && ($mode === 'skip' || !empty($existing['is_locked']))) { $skipped++; continue; }
      $enriched_row = Metadata::enrich_movie_row([
        'report_date' => $report_date,
        'movie_title' => $movie_title,
        'studio' => (string) ($row['studio'] ?? ($existing['studio'] ?? '')),
        'genre' => (string) ($row['genre'] ?? ($existing['genre'] ?? '')),
      ], false, false);

      $payload = [
        'updated_at' => $now,
        'report_date' => $report_date,
        'movie_title' => $movie_title,
        'normalized_title' => $normalized_title,
        'studio' => sanitize_text_field((string) ($enriched_row['studio'] ?? ($existing['studio'] ?? ''))),
        'genre' => sanitize_text_field((string) ($enriched_row['genre'] ?? ($existing['genre'] ?? ''))),
        'show_time' => $show_time,
        'showing_id' => $showing_id > 0 ? $showing_id : null,
        'theater_name' => sanitize_text_field((string) ($row['theater_name'] ?? 'Newport Roxy Theater')),
        'general_qty' => max(0, (int) ($row['general_qty'] ?? 0)),
        'discount_qty' => max(0, (int) ($row['discount_qty'] ?? 0)),
        'group_qty' => max(0, (int) ($row['group_qty'] ?? 0)),
        'subscriber_qty' => max(0, (int) ($row['subscriber_qty'] ?? 0)),
        'live_qty' => max(0, (int) ($row['live_qty'] ?? 0)),
        'other_qty' => max(0, (int) ($row['other_qty'] ?? 0)),
        'total_tickets' => max(0, (int) ($row['total_tickets'] ?? 0)),
        'gross_total' => round((float) ($row['gross_total'] ?? 0), 2),
        'concessions_total' => round((float) ($row['concessions_total'] ?? 0), 2),
        'source_type' => sanitize_text_field((string) ($row['source_type'] ?? 'manual_entry')),
        'source_ref' => sanitize_text_field((string) ($row['source_ref'] ?? '')),
        'source_file' => sanitize_text_field((string) ($row['source_file'] ?? '')),
        'source_batch_id' => !empty($row['source_batch_id']) ? (int) $row['source_batch_id'] : null,
        'source_report_id' => !empty($row['source_report_id']) ? (int) $row['source_report_id'] : null,
        'notes' => isset($row['notes']) ? sanitize_text_field((string) $row['notes']) : (string)($existing['notes'] ?? ''),
        'is_locked' => !empty($row['is_locked']) ? 1 : 0,
      ];

      if ($existing) {
        if ($mode === 'skip') {
          $skipped++;
          continue;
        }
        $ok = self::update_protected_row($table, $payload, (int)$existing['id']);
        if ($ok) {
          $updated++;
          self::schedule_metadata_enrichment($payload);
        } else {
          if ($wpdb->last_error !== '') throw new \RuntimeException('Grosses update failed. Some earlier rows may have saved; retry after storage recovery.');
          $skipped++;
        }
        continue;
      }

      $payload['created_at'] = $now;
      $ok = $wpdb->insert($table, $payload);
      if ($ok !== false) {
        $created++;
        self::schedule_metadata_enrichment($payload);
      } else {
        throw new \RuntimeException('Grosses insert failed. Some earlier rows may have saved; retry after storage recovery.');
      }
    }

    return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
  }

  private static function find_existing_entry(string $report_date, string $normalized_title, string $show_time = '', int $showing_id = 0): ?array {
    global $wpdb;

    if ($showing_id > 0) {
      $row = $wpdb->get_row($wpdb->prepare(
        'SELECT id, studio, genre, is_locked, notes FROM ' . self::entries_table_name() . ' WHERE report_date = %s AND showing_id = %d LIMIT 1',
        $report_date,
        $showing_id
      ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }
      if ($row) {
        return $row;
      }
    }

    if ($show_time !== '') {
      $row = $wpdb->get_row($wpdb->prepare(
        'SELECT id, studio, genre, is_locked, notes FROM ' . self::entries_table_name() . ' WHERE report_date = %s AND normalized_title = %s AND show_time = %s LIMIT 1',
        $report_date,
        $normalized_title,
        $show_time
      ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }
      if ($row) {
        return $row;
      }
    }

    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT id, studio, genre, is_locked, notes FROM ' . self::entries_table_name() . ' WHERE report_date = %s AND normalized_title = %s AND show_time = %s LIMIT 1',
      $report_date,
      $normalized_title,
      ''
    ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }

    return $row ?: null;
  }

  /** Complete, bounded reads for exports/analytics; normal screen pagination stays capped. */
  public static function iterate_dataset(string $dataset, array $filters = []): \Generator {
    global $wpdb;
    switch ($dataset) {
      case 'movies':
        $table = self::entries_table_name();
        [$where, $params] = self::entry_where_sql($filters);
        $sort = ['report_date' => 'DESC', 'show_time' => 'DESC', 'movie_title' => 'ASC', 'id' => 'ASC'];
        break;
      case 'live':
        $table = self::live_entries_table_name();
        [$where, $params] = self::live_entry_where_sql($filters);
        $sort = ['report_date' => 'DESC', 'show_time' => 'DESC', 'show_title' => 'ASC', 'id' => 'ASC'];
        break;
      case 'rentals':
        $table = self::rental_entries_table_name();
        [$where, $params] = self::rental_entry_where_sql($filters);
        $sort = ['report_date' => 'DESC', 'show_time' => 'DESC', 'rental_title' => 'ASC', 'id' => 'ASC'];
        break;
      case 'legacy':
        $table = self::legacy_weekly_table_name();
        [$where, $params] = self::legacy_weekly_where_sql($filters);
        $sort = ['week_start_date' => 'DESC', 'movie_title' => 'ASC', 'id' => 'ASC'];
        break;
      default:
        throw new \InvalidArgumentException('Unknown grosses dataset.');
    }
    $ceiling = $wpdb->get_var(self::prepare_query('SELECT MAX(id) FROM ' . $table . ' ' . $where, $params));
    if ($wpdb->last_error !== '') {
      throw new \RuntimeException('Could not read grosses data.');
    }
    if ($ceiling === null) {
      return;
    }
    $order = [];
    foreach ($sort as $column => $direction) {
      // COALESCE gives legacy NULL strings a stable cursor, with SQL collation preserved.
      $order[] = ($column === 'id' ? 'id' : "COALESCE($column, '')") . ' ' . $direction;
    }
    $cursor = null;
    do {
      $page_params = array_merge($params, [(int) $ceiling]);
      $seek = '';
      if ($cursor !== null) {
        $branches = [];
        $equals = [];
        $equal_values = [];
        foreach ($sort as $column => $direction) {
          $expr = $column === 'id' ? 'id' : "COALESCE($column, '')";
          $placeholder = $column === 'id' ? '%d' : '%s';
          $value = $cursor[$column] ?? '';
          $branches[] = '(' . implode(' AND ', array_merge($equals, [$expr . ($direction === 'DESC' ? ' < ' : ' > ') . $placeholder])) . ')';
          $page_params = array_merge($page_params, $equal_values, [$value]);
          $equals[] = $expr . ' = ' . $placeholder;
          $equal_values[] = $value;
        }
        $seek = ' AND (' . implode(' OR ', $branches) . ')';
      }
      $sql = 'SELECT * FROM ' . $table . ' ' . $where . ' AND id <= %d' . $seek . ' ORDER BY ' . implode(', ', $order) . ' LIMIT 500';
      $rows = $wpdb->get_results(self::prepare_query($sql, $page_params), ARRAY_A);
      if ($wpdb->last_error !== '' || !is_array($rows)) {
        throw new \RuntimeException('Could not read complete grosses data.');
      }
      foreach ($rows as $row) {
        yield $row;
      }
      if ($rows) {
        $cursor = $rows[count($rows) - 1];
      }
    } while (count($rows) === 500);
  }

  public static function list_entries(array $filters = [], int $limit = 100, int $offset = 0): array {
    global $wpdb;
    [$where, $params] = self::entry_where_sql($filters);
    $params[] = max(1, min(1000, $limit));
    $params[] = max(0, $offset);
    $sql = 'SELECT * FROM ' . self::entries_table_name() . ' ' . $where . ' ORDER BY report_date DESC, show_time DESC, movie_title ASC LIMIT %d OFFSET %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  /** Read every movie row for a date using a fixed, bounded keyset scan for financial backfills. */
  public static function list_entries_for_backfill_date(string $report_date): array {
    return self::list_backfill_rows_for_date(self::entries_table_name(), $report_date, 'movie');
  }

  /** Read every live-show row for a date using a fixed, bounded keyset scan for financial backfills. */
  public static function list_live_entries_for_backfill_date(string $report_date): array {
    return self::list_backfill_rows_for_date(self::live_entries_table_name(), $report_date, 'live-show');
  }

  private static function list_backfill_rows_for_date(string $table, string $report_date, string $dataset): array {
    global $wpdb;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $report_date)) throw new \InvalidArgumentException('Invalid report date for ' . $dataset . ' backfill.');
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $report_date, new \DateTimeZone('UTC'));
    $date_errors = \DateTimeImmutable::getLastErrors();
    if (!$date || $date->format('Y-m-d') !== $report_date || ($date_errors && ($date_errors['warning_count'] || $date_errors['error_count']))) {
      throw new \InvalidArgumentException('Invalid calendar date for ' . $dataset . ' backfill.');
    }
    if (!is_object($wpdb) || !isset($wpdb->last_error)) throw new \RuntimeException('Could not read all ' . $dataset . ' backfill rows.');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) throw new \RuntimeException('Invalid ' . $dataset . ' backfill table name.');

    $wpdb->last_error = '';
    $maximum = $wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM {$table} WHERE report_date = %s", $report_date));
    if ($wpdb->last_error !== '') throw new \RuntimeException('Could not establish the ' . $dataset . ' backfill read boundary.');
    if ($maximum === null) return [];
    if (!is_numeric($maximum) || (int) $maximum <= 0) throw new \RuntimeException('Invalid ' . $dataset . ' backfill read boundary.');
    $maximum = (int) $maximum;

    $cursor = 0;
    $rows = [];
    $seen = [];
    for ($page = 0; $cursor < $maximum; $page++) {
      if ($page >= 200) throw new \RuntimeException('The ' . $dataset . ' backfill exceeds its 100,000-row safety limit.');
      $wpdb->last_error = '';
      $batch = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$table} WHERE report_date = %s AND id > %d AND id <= %d ORDER BY id ASC LIMIT 500",
        $report_date,
        $cursor,
        $maximum
      ), ARRAY_A);
      if ($wpdb->last_error !== '' || !is_array($batch)) throw new \RuntimeException('Could not read all ' . $dataset . ' backfill rows.');
      if (!$batch) break;
      foreach ($batch as $row) {
        $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
        if ($id <= $cursor || $id > $maximum || isset($seen[$id]) || (string) ($row['report_date'] ?? '') !== $report_date) {
          throw new \RuntimeException('The ' . $dataset . ' backfill read returned an invalid or repeated row.');
        }
        $seen[$id] = true;
        $rows[] = $row;
      }
      $next_cursor = (int) ($batch[count($batch) - 1]['id'] ?? 0);
      if ($next_cursor <= $cursor) throw new \RuntimeException('The ' . $dataset . ' backfill read did not advance.');
      $cursor = $next_cursor;
    }
    if ($cursor < $maximum) throw new \RuntimeException('The ' . $dataset . ' backfill rows changed or could not be read through the fixed boundary.');
    return $rows;
  }

  /** Read every row for one allocation day without the admin table's 1,000-row page cap. */
  public static function list_all_entries_for_rebalance(string $dataset, string $report_date): array {
    global $wpdb;
    $tables = [
      'movie' => self::entries_table_name(),
      'live' => self::live_entries_table_name(),
      'rental' => self::rental_entries_table_name(),
    ];
    if (!isset($tables[$dataset]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $report_date)) throw new \InvalidArgumentException('Invalid dataset or report date for concessions allocation.');
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $report_date, new \DateTimeZone('UTC'));
    $errors = \DateTimeImmutable::getLastErrors();
    if (!$date || $date->format('Y-m-d') !== $report_date || ($errors && ($errors['warning_count'] || $errors['error_count']))) throw new \InvalidArgumentException('Invalid calendar date for concessions allocation.');
    $table = $tables[$dataset];
    $day_start = $report_date . ' 00:00:00';
    $next_date = $date->modify('+1 day')->format('Y-m-d');
    $day_end = $next_date . ' 00:00:00';
    $where = $dataset === 'rental'
      ? $wpdb->prepare('(report_date = %s OR (reserved_start_at < %s AND reserved_end_at >= %s))', $report_date, $day_end, $day_start)
      : $wpdb->prepare('report_date = %s', $report_date);
    $maximum = $wpdb->get_var("SELECT MAX(id) FROM $table WHERE $where");
    if ($wpdb->last_error !== '') throw new \RuntimeException('Could not establish the concessions allocation read boundary.');
    if ($maximum === null) return [];
    if (!is_numeric($maximum) || (int) $maximum <= 0) throw new \RuntimeException('Concessions allocation read boundary is invalid.');
    $maximum = (int) $maximum;
    $cursor = 0;
    $rows = [];
    $seen = [];
    for ($page = 0; $cursor < $maximum; $page++) {
      if ($page >= 200) throw new \RuntimeException('Concessions allocation exceeded its per-day row safety limit.');
      $batch = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table WHERE $where AND id > %d AND id <= %d ORDER BY id ASC LIMIT 500",
        $cursor,
        $maximum
      ), ARRAY_A);
      if ($wpdb->last_error !== '' || !is_array($batch)) throw new \RuntimeException('Could not read all rows for the concessions allocation date.');
      if (!$batch) break;
      foreach ($batch as $row) {
        $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
        $belongs_to_day = (string) ($row['report_date'] ?? '') === $report_date;
        if ($dataset === 'rental') {
          $start = (string) ($row['reserved_start_at'] ?? '');
          $end = (string) ($row['reserved_end_at'] ?? '');
          $belongs_to_day = $belongs_to_day || ($start !== '' && $end !== '' && $start < $day_end && $end >= $day_start);
        }
        if ($id <= $cursor || $id > $maximum || isset($seen[$id]) || !$belongs_to_day) throw new \RuntimeException('Concessions allocation page contained an invalid or repeated row.');
        $seen[$id] = true;
        $rows[] = $row;
      }
      $cursor = (int) ($batch[count($batch) - 1]['id'] ?? 0);
      if ($cursor <= 0) throw new \RuntimeException('Concessions allocation pagination did not advance.');
    }
    if ($cursor < $maximum) throw new \RuntimeException('Concessions allocation rows changed or could not be read through the fixed boundary.');
    return $rows;
  }

  public static function count_entries(array $filters = []): int {
    global $wpdb;
    [$where, $params] = self::entry_where_sql($filters);
    $sql = 'SELECT COUNT(*) FROM ' . self::entries_table_name() . ' ' . $where;
    return (int) $wpdb->get_var(self::prepare_query($sql, $params));
  }

  public static function delete_entry(int $entry_id): bool {
    global $wpdb;
    if ($entry_id <= 0) {
      return false;
    }

    $deleted = $wpdb->delete(self::entries_table_name(), ['id' => $entry_id], ['%d']);
    return $deleted !== false && $deleted > 0;
  }

  public static function get_entry(int $entry_id): ?array {
    global $wpdb;
    if ($entry_id <= 0) {
      return null;
    }

    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT * FROM ' . self::entries_table_name() . ' WHERE id = %d LIMIT 1',
      $entry_id
    ), ARRAY_A);

    return is_array($row) ? $row : null;
  }

  public static function update_entry(int $entry_id, array $data, bool $manual = false): bool {
    global $wpdb;
    $existing = self::get_entry($entry_id);
    if (!$existing) {
      return false;
    }

    $movie_title = sanitize_text_field((string) ($data['movie_title'] ?? $existing['movie_title']));
    $enriched_row = Metadata::enrich_movie_row([
      'report_date' => sanitize_text_field((string) ($data['report_date'] ?? $existing['report_date'])),
      'movie_title' => $movie_title,
      'studio' => (string) ($data['studio'] ?? $existing['studio'] ?? ''),
      'genre' => (string) ($data['genre'] ?? $existing['genre'] ?? ''),
    ], false, false);
    $payload = [
      'updated_at' => current_time('mysql'),
      'report_date' => sanitize_text_field((string) ($data['report_date'] ?? $existing['report_date'])),
      'movie_title' => $movie_title,
      'normalized_title' => self::normalize_title($movie_title),
      'studio' => sanitize_text_field((string) ($enriched_row['studio'] ?? '')),
      'genre' => sanitize_text_field((string) ($enriched_row['genre'] ?? '')),
      'show_time' => sanitize_text_field((string) ($data['show_time'] ?? $existing['show_time'])),
      'general_qty' => max(0, (int) ($data['general_qty'] ?? $existing['general_qty'])),
      'discount_qty' => max(0, (int) ($data['discount_qty'] ?? $existing['discount_qty'])),
      'group_qty' => max(0, (int) ($data['group_qty'] ?? $existing['group_qty'])),
      'live_qty' => max(0, (int) ($data['live_qty'] ?? $existing['live_qty'])),
      'total_tickets' => max(0, (int) ($data['total_tickets'] ?? $existing['total_tickets'])),
      'gross_total' => round((float) ($data['gross_total'] ?? $existing['gross_total']), 2),
      'concessions_total' => round((float) ($data['concessions_total'] ?? $existing['concessions_total']), 2),
      'notes' => isset($data['notes']) ? sanitize_text_field((string) $data['notes']) : (string) ($existing['notes'] ?? ''),
    ];

    if ($manual) $payload['is_locked']=isset($data['is_locked']) ? (!empty($data['is_locked'])?1:0) : 1;
    $saved = self::update_protected_row(self::entries_table_name(), $payload, $entry_id, $manual);
    if ($saved) self::schedule_metadata_enrichment($payload);
    return $saved;
  }

  /** Persist one bounded batch of allocation-only changes under the daily owner lock. */
  public static function update_concessions_allocation_batch(string $dataset, array $allocations): bool {
    global $wpdb;
    self::assert_concession_allocation_owner();
    $tables = [
      'movie' => self::entries_table_name(),
      'live' => self::live_entries_table_name(),
      'rental' => self::rental_entries_table_name(),
    ];
    if (!isset($tables[$dataset])) throw new \InvalidArgumentException('Invalid concessions allocation dataset.');
    $table = $tables[$dataset];
    $expected = [];
    foreach ($allocations as $entry_id => $cents) {
      $id = filter_var($entry_id, FILTER_VALIDATE_INT);
      if ($id === false || $id <= 0 || !is_numeric($cents) || !is_finite((float) $cents)
        || floor((float) $cents) !== (float) $cents || (float) $cents < 0 || (float) $cents > 999999999999) return false;
      $expected[(int) $id] = (int) $cents;
    }
    if (!$expected) return true;

    $owner_db = self::$concession_allocation_db;
    $lock = self::$concession_allocation_lock;
    $updated_at = current_time('mysql');
    foreach (array_chunk($expected, 200, true) as $chunk) {
      self::assert_concession_allocation_owner();
      $ids = array_keys($chunk);
      $case_sql = [];
      $params = [];
      foreach ($chunk as $id => $cents) {
        $case_sql[] = 'WHEN %d THEN %s';
        $params[] = $id;
        $params[] = number_format($cents / 100, 2, '.', '');
      }
      $id_placeholders = implode(',', array_fill(0, count($ids), '%d'));
      $params[] = $updated_at;
      array_push($params, ...$ids);
      $params[] = $lock;
      $sql = $owner_db->prepare(
        'UPDATE `' . $table . '` SET `concessions_total` = CASE `id` ' . implode(' ', $case_sql)
          . ' ELSE `concessions_total` END, `updated_at` = %s WHERE `id` IN (' . $id_placeholders
          . ') AND `is_locked` = 0 AND IS_USED_LOCK(%s) = CONNECTION_ID()',
        ...$params
      );
      $owner_db->last_error = '';
      if ($owner_db->query($sql) === false || $owner_db->last_error !== '') return false;
      self::assert_concession_allocation_owner();

      // MySQL reports zero changed rows for a valid no-op update. Verify each
      // requested value and lock state instead of relying on affected_rows.
      $read_sql = $owner_db->prepare(
        'SELECT `id`, `is_locked`, ROUND(`concessions_total` * 100) AS `cents` FROM `' . $table
          . '` WHERE `id` IN (' . $id_placeholders . ')',
        ...$ids
      );
      $owner_db->last_error = '';
      $rows = $owner_db->get_results($read_sql, ARRAY_A);
      if ($owner_db->last_error !== '' || !is_array($rows) || count($rows) !== count($chunk)) return false;
      foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if (!array_key_exists($id, $chunk) || !empty($row['is_locked']) || !is_numeric($row['cents'] ?? null)
          || (int) $row['cents'] !== $chunk[$id]) return false;
      }
      self::assert_concession_allocation_owner();
    }
    return true;
  }

  public static function entries_summary(array $filters = []): array {
    global $wpdb;
    [$where, $params] = self::entry_where_sql($filters);
    $sql = 'SELECT COUNT(*) AS row_count,
                   COALESCE(SUM(total_tickets),0) AS admissions,
                   COALESCE(SUM(gross_total),0) AS gross,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::entries_table_name() . ' ' . $where;
    $row = $wpdb->get_row(self::prepare_query($sql, $params), ARRAY_A);
    $row_count = (int) ($row['row_count'] ?? 0);
    $admissions = (int) ($row['admissions'] ?? 0);
    $gross = round((float) ($row['gross'] ?? 0), 2);
    $concessions = round((float) ($row['concessions'] ?? 0), 2);
    return [
      'row_count' => $row_count,
      'admissions' => $admissions,
      'gross' => $gross,
      'concessions' => $concessions,
      'average_gross' => $row_count > 0 ? round($gross / $row_count, 2) : 0.0,
      'average_concessions' => $row_count > 0 ? round($concessions / $row_count, 2) : 0.0,
      'average_admissions' => $row_count > 0 ? round($admissions / $row_count, 1) : 0.0,
    ];
  }

  private static function entry_where_sql(array $filters): array {
    global $wpdb;

    $where = ['1=1'];
    $params = [];

    if (!empty($filters['search'])) {
      $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
      $where[] = '(movie_title LIKE %s OR studio LIKE %s OR genre LIKE %s OR theater_name LIKE %s OR source_file LIKE %s)';
      $params[] = $like;
      $params[] = $like;
      $params[] = $like;
      $params[] = $like;
      $params[] = $like;
    }
    if (!empty($filters['date_from'])) {
      $where[] = 'report_date >= %s';
      $params[] = (string) $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
      $where[] = 'report_date <= %s';
      $params[] = (string) $filters['date_to'];
    }
    if (!empty($filters['year'])) {
      $where[] = 'YEAR(report_date) = %d';
      $params[] = (int) $filters['year'];
    }
    if (!empty($filters['month'])) {
      $where[] = 'DATE_FORMAT(report_date, %s) = %s';
      $params[] = '%Y-%m';
      $params[] = (string) $filters['month'];
    }
    if (!empty($filters['day'])) {
      $where[] = 'report_date = %s';
      $params[] = (string) $filters['day'];
    }
    if (!empty($filters['source_type'])) {
      $where[] = 'source_type = %s';
      $params[] = (string) $filters['source_type'];
    }
    if (!empty($filters['source_batch_id'])) {
      $where[] = 'source_batch_id = %d';
      $params[] = (int) $filters['source_batch_id'];
    }

    return ['WHERE ' . implode(' AND ', $where), $params];
  }

  private static function live_entry_where_sql(array $filters): array {
    global $wpdb;

    $where = ['1=1'];
    $params = [];

    if (!empty($filters['search'])) {
      $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
      $where[] = '(show_title LIKE %s OR theater_name LIKE %s)';
      $params[] = $like;
      $params[] = $like;
    }
    if (!empty($filters['date_from'])) {
      $where[] = 'report_date >= %s';
      $params[] = (string) $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
      $where[] = 'report_date <= %s';
      $params[] = (string) $filters['date_to'];
    }
    if (!empty($filters['year'])) {
      $where[] = 'YEAR(report_date) = %d';
      $params[] = (int) $filters['year'];
    }
    if (!empty($filters['month'])) {
      $where[] = 'DATE_FORMAT(report_date, %s) = %s';
      $params[] = '%Y-%m';
      $params[] = (string) $filters['month'];
    }
    if (!empty($filters['day'])) {
      $where[] = 'report_date = %s';
      $params[] = (string) $filters['day'];
    }

    return ['WHERE ' . implode(' AND ', $where), $params];
  }

  public static function overview_metrics(): array {
    $today = wp_date('Y-m-d', null, new \DateTimeZone(Settings::get_report_timezone()));
    $month_key = wp_date('Y-m', null, new \DateTimeZone(Settings::get_report_timezone()));
    $year = (int) substr($today, 0, 4);

    return [
      'month' => self::entries_summary(['month' => $month_key]),
      'year' => self::entries_summary(['year' => $year]),
      'recent_import' => self::latest_import_batch(),
      'entry_count' => self::count_entries(),
    ];
  }

  public static function monthly_trends(int $year): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT DATE_FORMAT(report_date, %s) AS month_key, MIN(report_date) AS month_date, COUNT(*) AS row_count,
              COALESCE(SUM(total_tickets),0) AS admissions, COALESCE(SUM(gross_total),0) AS gross
       FROM ' . self::entries_table_name() . '
       WHERE YEAR(report_date) = %d
       GROUP BY DATE_FORMAT(report_date, %s)
       ORDER BY month_key ASC',
      '%Y-%m', $year, '%Y-%m'
    ), ARRAY_A);

    return is_array($rows) ? array_map(static function (array $row): array {
      return [
        'month_key' => (string) ($row['month_key'] ?? ''),
        'month_name' => !empty($row['month_date']) ? wp_date('F', strtotime((string) $row['month_date'])) : '',
        'row_count' => (int) ($row['row_count'] ?? 0),
        'admissions' => (int) ($row['admissions'] ?? 0),
        'gross' => round((float) ($row['gross'] ?? 0), 2),
      ];
    }, $rows) : [];
  }

  public static function top_titles(array $filters = [], int $limit = 10): array {
    global $wpdb;
    [$where, $params] = self::entry_where_sql($filters);
    $params[] = max(1, min(50, $limit));
    $sql = 'SELECT movie_title, COUNT(*) AS row_count, COALESCE(SUM(total_tickets),0) AS admissions, COALESCE(SUM(gross_total),0) AS gross
            FROM ' . self::entries_table_name() . ' ' . $where . '
            GROUP BY normalized_title, movie_title
            ORDER BY gross DESC, admissions DESC
            LIMIT %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function top_movie_titles(array $filters = [], int $limit = 5, string $order_by = 'gross'): array {
    global $wpdb;
    [$where, $params] = self::entry_where_sql($filters);
    $params[] = max(1, min(25, $limit));
    $order_sql = $order_by === 'concessions'
      ? 'concessions DESC, gross DESC, admissions DESC'
      : 'gross DESC, concessions DESC, admissions DESC';
    $sql = 'SELECT movie_title,
                   COUNT(*) AS row_count,
                   COALESCE(SUM(total_tickets),0) AS admissions,
                   COALESCE(SUM(gross_total),0) AS gross,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::entries_table_name() . ' ' . $where . '
            GROUP BY normalized_title, movie_title
            ORDER BY ' . $order_sql . '
            LIMIT %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function distinct_years(): array {
    global $wpdb;
    $years = $wpdb->get_col('SELECT DISTINCT YEAR(report_date) AS y FROM ' . self::entries_table_name() . ' ORDER BY y DESC');
    return array_values(array_filter(array_map('intval', (array) $years)));
  }

  public static function list_live_entries(array $filters = [], int $limit = 100, int $offset = 0): array {
    global $wpdb;
    [$where, $params] = self::live_entry_where_sql($filters);
    $params[] = max(1, min(1000, $limit));
    $params[] = max(0, $offset);
    $sql = 'SELECT * FROM ' . self::live_entries_table_name() . ' ' . $where . ' ORDER BY report_date DESC, show_time DESC, show_title ASC LIMIT %d OFFSET %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function live_entries_summary(array $filters = []): array {
    global $wpdb;
    [$where, $params] = self::live_entry_where_sql($filters);
    $sql = 'SELECT COUNT(*) AS row_count,
                   COALESCE(SUM(total_tickets),0) AS admissions,
                   COALESCE(SUM(gross_total),0) AS gross,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::live_entries_table_name() . ' ' . $where;
    $row = $wpdb->get_row(self::prepare_query($sql, $params), ARRAY_A);
    $row_count = (int) ($row['row_count'] ?? 0);
    $admissions = (int) ($row['admissions'] ?? 0);
    $gross = round((float) ($row['gross'] ?? 0), 2);
    $concessions = round((float) ($row['concessions'] ?? 0), 2);
    return [
      'row_count' => $row_count,
      'admissions' => $admissions,
      'gross' => $gross,
      'concessions' => $concessions,
      'average_gross' => $row_count > 0 ? round($gross / $row_count, 2) : 0.0,
      'average_concessions' => $row_count > 0 ? round($concessions / $row_count, 2) : 0.0,
    ];
  }

  public static function distinct_live_years(): array {
    global $wpdb;
    $years = $wpdb->get_col('SELECT DISTINCT YEAR(report_date) AS y FROM ' . self::live_entries_table_name() . ' ORDER BY y DESC');
    return array_values(array_filter(array_map('intval', (array) $years)));
  }

  public static function count_live_entries(array $filters = []): int {
    global $wpdb;
    [$where, $params] = self::live_entry_where_sql($filters);
    $sql = 'SELECT COUNT(*) FROM ' . self::live_entries_table_name() . ' ' . $where;
    return (int) $wpdb->get_var(self::prepare_query($sql, $params));
  }

  public static function top_live_titles(array $filters = [], int $limit = 5, string $order_by = 'gross'): array {
    global $wpdb;
    [$where, $params] = self::live_entry_where_sql($filters);
    $params[] = max(1, min(25, $limit));
    $order_sql = $order_by === 'concessions'
      ? 'concessions DESC, gross DESC, admissions DESC'
      : 'gross DESC, concessions DESC, admissions DESC';
    $sql = 'SELECT show_title,
                   COUNT(*) AS row_count,
                   COALESCE(SUM(total_tickets),0) AS admissions,
                   COALESCE(SUM(gross_total),0) AS gross,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::live_entries_table_name() . ' ' . $where . '
            GROUP BY normalized_title, show_title
            ORDER BY ' . $order_sql . '
            LIMIT %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function get_live_entry(int $entry_id): ?array {
    global $wpdb;
    if ($entry_id <= 0) {
      return null;
    }

    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT * FROM ' . self::live_entries_table_name() . ' WHERE id = %d LIMIT 1',
      $entry_id
    ), ARRAY_A);

    return is_array($row) ? $row : null;
  }

  public static function update_live_entry(int $entry_id, array $data, bool $manual = false): bool {
    global $wpdb;
    $existing = self::get_live_entry($entry_id);
    if (!$existing) {
      return false;
    }

    $show_title = sanitize_text_field((string) ($data['show_title'] ?? $existing['show_title']));
    $has_split_fields = array_key_exists('roxy_ticket_share_percent', $data);
    if ($has_split_fields) {
      $share_percent = is_numeric($data['roxy_ticket_share_percent'])
        ? round(max(0, min(100, (float) $data['roxy_ticket_share_percent'])), 2)
        : 100.0;
      $settlement = self::normalize_live_settlement_terms('flat', $data['settlement_value'] ?? 0);
      if (abs((float) $settlement['settlement_value']) < 0.005) $settlement = ['settlement_type' => 'none', 'settlement_value' => 0.0];
    } else {
      $settlement = self::normalize_live_settlement_terms(
        $data['settlement_type'] ?? $existing['settlement_type'] ?? 'none',
        $data['settlement_value'] ?? $existing['settlement_value'] ?? 0
      );
      $share_percent = is_numeric($existing['roxy_ticket_share_percent'] ?? null)
        ? max(0, min(100, (float) $existing['roxy_ticket_share_percent']))
        : 100.0;
      if ($settlement['settlement_type'] === 'percent') {
        $legacy_percent = (float) $settlement['settlement_value'];
        $share_percent = max(0, min(100, $legacy_percent > 0 ? $legacy_percent : 100 + $legacy_percent));
        $settlement = ['settlement_type' => 'none', 'settlement_value' => 0.0];
      }
    }
    $payload = [
      'updated_at' => current_time('mysql'),
      'report_date' => sanitize_text_field((string) ($data['report_date'] ?? $existing['report_date'])),
      'show_title' => $show_title,
      'normalized_title' => self::normalize_title($show_title),
      'show_time' => sanitize_text_field((string) ($data['show_time'] ?? $existing['show_time'])),
      'presale_qty' => max(0, (int) ($data['presale_qty'] ?? $existing['presale_qty'] ?? 0)),
      'online_qty' => max(0, (int) ($data['online_qty'] ?? $existing['online_qty'])),
      'door_qty' => max(0, (int) ($data['door_qty'] ?? $existing['door_qty'])),
      'group_sub_qty' => max(0, (int) ($data['group_sub_qty'] ?? $existing['group_sub_qty'])),
      'total_tickets' => max(0, (int) ($data['total_tickets'] ?? $existing['total_tickets'])),
      'gross_total' => round((float) ($data['gross_total'] ?? $existing['gross_total']), 2),
      'concessions_total' => round((float) ($data['concessions_total'] ?? $existing['concessions_total']), 2),
      'roxy_ticket_share_percent' => $share_percent,
      'settlement_type' => $settlement['settlement_type'],
      'settlement_value' => $settlement['settlement_value'],
      'notes' => isset($data['notes']) ? sanitize_text_field((string) $data['notes']) : (string) ($existing['notes'] ?? ''),
    ];

    if ($manual) $payload['is_locked']=isset($data['is_locked']) ? (!empty($data['is_locked'])?1:0) : 1;
    return self::update_protected_row(self::live_entries_table_name(), $payload, $entry_id, $manual);
  }

  public static function upsert_live_entries(array $rows, string $mode = 'update'): array {
    global $wpdb;

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $table = self::live_entries_table_name();
    $now = current_time('mysql');

    foreach ($rows as $row) {
      $report_date = sanitize_text_field((string) ($row['report_date'] ?? ''));
      $show_title = sanitize_text_field((string) ($row['show_title'] ?? ''));
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $report_date) || $show_title === '') {
        $skipped++;
        continue;
      }

      $show_time = sanitize_text_field((string) ($row['show_time'] ?? ''));
      $showing_id = !empty($row['showing_id']) ? (int) $row['showing_id'] : 0;
      $normalized_title = self::normalize_title($show_title);
      $existing = self::find_existing_live_entry($report_date, $normalized_title, $show_time, $showing_id);
      if ($existing && ($mode === 'skip' || !empty($existing['is_locked']))) { $skipped++; continue; }

      $payload = [
        'updated_at' => $now,
        'report_date' => $report_date,
        'show_title' => $show_title,
        'normalized_title' => $normalized_title,
        'show_time' => $show_time,
        'showing_id' => $showing_id > 0 ? $showing_id : null,
        'theater_name' => sanitize_text_field((string) ($row['theater_name'] ?? '')),
        'presale_qty' => max(0, (int) ($row['presale_qty'] ?? 0)),
        'online_qty' => max(0, (int) ($row['online_qty'] ?? 0)),
        'door_qty' => max(0, (int) ($row['door_qty'] ?? 0)),
        'group_sub_qty' => max(0, (int) ($row['group_sub_qty'] ?? 0)),
        'total_tickets' => max(0, (int) ($row['total_tickets'] ?? 0)),
        'gross_total' => round((float) ($row['gross_total'] ?? 0), 2),
        'concessions_total' => round((float) ($row['concessions_total'] ?? 0), 2),
        'source_type' => sanitize_text_field((string) ($row['source_type'] ?? '')),
        'source_ref' => sanitize_text_field((string) ($row['source_ref'] ?? '')),
        'notes' => isset($row['notes']) ? sanitize_text_field((string) $row['notes']) : (string)($existing['notes'] ?? ''),
      ];

      if ($existing) {
        if ($mode === 'skip') {
          $skipped++;
          continue;
        }
        $ok = self::update_protected_row($table, $payload, (int)$existing['id']);
        if ($ok) {
          $updated++;
        } else {
          if ($wpdb->last_error !== '') throw new \RuntimeException('Grosses update failed. Some earlier rows may have saved; retry after storage recovery.');
          $skipped++;
        }
        continue;
      }

      $payload['created_at'] = $now;
      $ok = $wpdb->insert($table, $payload);
      if ($ok !== false) {
        $created++;
      } else {
        throw new \RuntimeException('Grosses insert failed. Some earlier rows may have saved; retry after storage recovery.');
      }
    }

    return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
  }

  private static function find_existing_live_entry(string $report_date, string $normalized_title, string $show_time, int $showing_id = 0): ?array {
    global $wpdb;
    if ($showing_id > 0) {
      $row = $wpdb->get_row($wpdb->prepare(
        'SELECT id,is_locked,notes FROM ' . self::live_entries_table_name() . ' WHERE report_date = %s AND showing_id = %d LIMIT 1',
        $report_date,
        $showing_id
      ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }
      if ($row) {
        return $row;
      }
    }

    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT id,is_locked,notes FROM ' . self::live_entries_table_name() . ' WHERE report_date = %s AND normalized_title = %s AND show_time = %s LIMIT 1',
      $report_date,
      $normalized_title,
      $show_time
    ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }
    return $row ?: null;
  }

  public static function distinct_entry_dates(array $filters = []): array {
    global $wpdb;
    [$where, $params] = self::entry_where_sql($filters);
    $sql = 'SELECT DISTINCT report_date FROM ' . self::entries_table_name() . ' ' . $where . ' ORDER BY report_date ASC';
    $dates = $wpdb->get_col(self::prepare_query($sql, $params));
    if ($wpdb->last_error !== '' || !is_array($dates)) {
      throw new \RuntimeException('Could not read Grosses movie dates from storage.');
    }
    return array_values(array_filter(array_map('strval', (array) $dates)));
  }

  public static function distinct_live_entry_dates(array $filters = []): array {
    global $wpdb;
    [$where, $params] = self::live_entry_where_sql($filters);
    $sql = 'SELECT DISTINCT report_date FROM ' . self::live_entries_table_name() . ' ' . $where . ' ORDER BY report_date ASC';
    $dates = $wpdb->get_col(self::prepare_query($sql, $params));
    if ($wpdb->last_error !== '' || !is_array($dates)) {
      throw new \RuntimeException('Could not read Grosses live-show dates from storage.');
    }
    return array_values(array_filter(array_map('strval', (array) $dates)));
  }

  public static function list_rental_entries(array $filters = [], int $limit = 100, int $offset = 0): array {
    global $wpdb;
    [$where, $params] = self::rental_entry_where_sql($filters);
    $params[] = max(1, min(1000, $limit));
    $params[] = max(0, $offset);
    $sql = 'SELECT * FROM ' . self::rental_entries_table_name() . ' ' . $where . ' ORDER BY report_date DESC, show_time DESC, rental_title ASC LIMIT %d OFFSET %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function rental_entries_summary(array $filters = []): array {
    global $wpdb;
    [$where, $params] = self::rental_entry_where_sql($filters);
    $sql = "SELECT COUNT(*) AS row_count,
                   SUM(CASE WHEN LOWER(TRIM(status)) NOT IN ('cancelled', 'canceled') THEN 1 ELSE 0 END) AS invoice_row_count,
                   COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) NOT IN ('cancelled', 'canceled') THEN invoice_amount ELSE 0 END),0) AS invoice_total,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM " . self::rental_entries_table_name() . ' ' . $where;
    $row = $wpdb->get_row(self::prepare_query($sql, $params), ARRAY_A);
    $row_count = (int) ($row['row_count'] ?? 0);
    $invoice_row_count = (int) ($row['invoice_row_count'] ?? 0);
    $invoice_total = round((float) ($row['invoice_total'] ?? 0), 2);
    $concessions = round((float) ($row['concessions'] ?? 0), 2);
    return [
      'row_count' => $row_count,
      'invoice_row_count' => $invoice_row_count,
      'invoice_total' => $invoice_total,
      'concessions' => $concessions,
      'average_invoice' => $invoice_row_count > 0 ? round($invoice_total / $invoice_row_count, 2) : 0.0,
      'average_concessions' => $row_count > 0 ? round($concessions / $row_count, 2) : 0.0,
    ];
  }

  public static function distinct_rental_years(): array {
    global $wpdb;
    $years = $wpdb->get_col('SELECT DISTINCT YEAR(report_date) AS y FROM ' . self::rental_entries_table_name() . ' ORDER BY y DESC');
    return array_values(array_filter(array_map('intval', (array) $years)));
  }

  public static function count_rental_entries(array $filters = []): int {
    global $wpdb;
    [$where, $params] = self::rental_entry_where_sql($filters);
    $sql = 'SELECT COUNT(*) FROM ' . self::rental_entries_table_name() . ' ' . $where;
    return (int) $wpdb->get_var(self::prepare_query($sql, $params));
  }

  public static function get_rental_entry(int $entry_id): ?array {
    global $wpdb;
    if ($entry_id <= 0) {
      return null;
    }

    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT * FROM ' . self::rental_entries_table_name() . ' WHERE id = %d LIMIT 1',
      $entry_id
    ), ARRAY_A);

    return is_array($row) ? $row : null;
  }

  public static function update_rental_entry(int $entry_id, array $data, bool $manual = false): bool {
    global $wpdb;
    $existing = self::get_rental_entry($entry_id);
    if (!$existing) {
      return false;
    }

    $rental_title = sanitize_text_field((string) ($data['rental_title'] ?? $existing['rental_title']));
    $payload = [
      'updated_at' => current_time('mysql'),
      'report_date' => sanitize_text_field((string) ($data['report_date'] ?? $existing['report_date'])),
      'rental_title' => $rental_title,
      'normalized_title' => self::normalize_title($rental_title),
      'rental_type' => sanitize_text_field((string) ($data['rental_type'] ?? $existing['rental_type'])),
      'show_time' => sanitize_text_field((string) ($data['show_time'] ?? $existing['show_time'])),
      'reserved_start_at' => $data['reserved_start_at'] ?? ($existing['reserved_start_at'] ?? null),
      'reserved_end_at' => $data['reserved_end_at'] ?? ($existing['reserved_end_at'] ?? null),
      'customer_name' => sanitize_text_field((string) ($data['customer_name'] ?? $existing['customer_name'])),
      'status' => sanitize_text_field((string) ($data['status'] ?? $existing['status'])),
      'invoice_amount' => round((float) ($data['invoice_amount'] ?? $existing['invoice_amount']), 2),
      'concessions_total' => round((float) ($data['concessions_total'] ?? $existing['concessions_total']), 2),
      'notes' => isset($data['notes']) ? sanitize_text_field((string) $data['notes']) : (string) ($existing['notes'] ?? ''),
    ];

    if ($manual) $payload['is_locked']=isset($data['is_locked']) ? (!empty($data['is_locked'])?1:0) : 1;
    return self::update_protected_row(self::rental_entries_table_name(), $payload, $entry_id, $manual);
  }

  public static function upsert_rental_entries(array $rows, string $mode = 'update'): array {
    global $wpdb;

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $table = self::rental_entries_table_name();
    $now = current_time('mysql');

    foreach ($rows as $row) {
      $report_date = sanitize_text_field((string) ($row['report_date'] ?? ''));
      $rental_title = sanitize_text_field((string) ($row['rental_title'] ?? ''));
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $report_date) || $rental_title === '') {
        $skipped++;
        continue;
      }

      $show_time = sanitize_text_field((string) ($row['show_time'] ?? ''));
      $normalized_title = self::normalize_title($rental_title);
      $existing = self::find_existing_rental_entry($report_date, $normalized_title, $show_time);
      if ($existing && ($mode === 'skip' || !empty($existing['is_locked']))) { $skipped++; continue; }

      $payload = [
        'updated_at' => $now,
        'report_date' => $report_date,
        'rental_title' => $rental_title,
        'normalized_title' => $normalized_title,
        'rental_type' => sanitize_text_field((string) ($row['rental_type'] ?? '')),
        'show_time' => $show_time,
        'reserved_start_at' => $row['reserved_start_at'] ?? null,
        'reserved_end_at' => $row['reserved_end_at'] ?? null,
        'customer_name' => sanitize_text_field((string) ($row['customer_name'] ?? '')),
        'status' => sanitize_text_field((string) ($row['status'] ?? '')),
        'invoice_amount' => round((float) ($row['invoice_amount'] ?? 0), 2),
        'concessions_total' => round((float) ($row['concessions_total'] ?? 0), 2),
        'source_type' => sanitize_text_field((string) ($row['source_type'] ?? 'invoice_import')),
        'source_ref' => sanitize_text_field((string) ($row['source_ref'] ?? '')),
        'notes' => isset($row['notes']) ? sanitize_text_field((string) $row['notes']) : (string)($existing['notes'] ?? ''),
      ];

      if ($existing) {
        if ($mode === 'skip') {
          $skipped++;
          continue;
        }
        $ok = self::update_protected_row($table, $payload, (int)$existing['id']);
        if ($ok) {
          $updated++;
        } else {
          if ($wpdb->last_error !== '') throw new \RuntimeException('Grosses update failed. Some earlier rows may have saved; retry after storage recovery.');
          $skipped++;
        }
        continue;
      }

      $payload['created_at'] = $now;
      $ok = $wpdb->insert($table, $payload);
      if ($ok !== false) {
        $created++;
      } else {
        throw new \RuntimeException('Grosses insert failed. Some earlier rows may have saved; retry after storage recovery.');
      }
    }

    return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
  }

  private static function find_existing_rental_entry(string $report_date, string $normalized_title, string $show_time): ?array {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT id,is_locked,notes FROM ' . self::rental_entries_table_name() . ' WHERE report_date = %s AND normalized_title = %s AND show_time = %s LIMIT 1',
      $report_date,
      $normalized_title,
      $show_time
    ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }
    return $row ?: null;
  }

  public static function upsert_legacy_weekly(array $rows, string $mode = 'update'): array {
    global $wpdb;

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $table = self::legacy_weekly_table_name();
    $now = current_time('mysql');

    foreach ($rows as $row) {
      $week_start_date = sanitize_text_field((string) ($row['week_start_date'] ?? ''));
      $movie_title = sanitize_text_field((string) ($row['movie_title'] ?? ''));
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $week_start_date) || $movie_title === '') {
        $skipped++;
        continue;
      }

      $normalized_title = self::normalize_title($movie_title);
      $existing = self::find_existing_legacy_weekly($week_start_date, $normalized_title);
      if ($existing && ($mode === 'skip' || !empty($existing['is_locked']))) { $skipped++; continue; }
      $payload = [
        'updated_at' => $now,
        'week_start_date' => $week_start_date,
        'week_end_date' => !empty($row['week_end_date']) ? sanitize_text_field((string) $row['week_end_date']) : null,
        'week_label' => sanitize_text_field((string) ($row['week_label'] ?? '')),
        'movie_title' => $movie_title,
        'normalized_title' => $normalized_title,
        'rating' => sanitize_text_field((string) ($row['rating'] ?? '')),
        'weeks_run' => sanitize_text_field((string) ($row['weeks_run'] ?? '')),
        'general_qty' => max(0, (int) ($row['general_qty'] ?? 0)),
        'discount_qty' => max(0, (int) ($row['discount_qty'] ?? 0)),
        'free_qty' => max(0, (int) ($row['free_qty'] ?? 0)),
        'total_attendance' => max(0, (int) ($row['total_attendance'] ?? 0)),
        'gross_total' => round((float) ($row['gross_total'] ?? 0), 2),
        'concessions_total' => round((float) ($row['concessions_total'] ?? 0), 2),
        'source_type' => sanitize_text_field((string) ($row['source_type'] ?? 'legacy_weekly_import')),
        'source_file' => sanitize_text_field((string) ($row['source_file'] ?? '')),
        'notes' => isset($row['notes']) ? sanitize_text_field((string) $row['notes']) : (string)($existing['notes'] ?? ''),
      ];

      if ($existing) {
        if ($mode === 'skip') {
          $skipped++;
          continue;
        }
        $ok = self::update_protected_row($table, $payload, (int)$existing['id']);
        if ($ok) {
          $updated++;
        } else {
          if ($wpdb->last_error !== '') throw new \RuntimeException('Grosses update failed. Some earlier rows may have saved; retry after storage recovery.');
          $skipped++;
        }
        continue;
      }

      $payload['created_at'] = $now;
      $ok = $wpdb->insert($table, $payload);
      if ($ok !== false) {
        $created++;
      } else {
        throw new \RuntimeException('Grosses insert failed. Some earlier rows may have saved; retry after storage recovery.');
      }
    }

    return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
  }

  private static function find_existing_legacy_weekly(string $week_start_date, string $normalized_title): ?array {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT id,is_locked,notes FROM ' . self::legacy_weekly_table_name() . ' WHERE week_start_date = %s AND normalized_title = %s LIMIT 1',
      $week_start_date,
      $normalized_title
    ), ARRAY_A);
      if ($wpdb->last_error !== '') {
        throw new \RuntimeException('Grosses lookup failed. No replacement row was inserted; retry the pull after storage recovery.');
      }
    return $row ?: null;
  }

  public static function list_legacy_weekly(array $filters = [], int $limit = 100, int $offset = 0): array {
    global $wpdb;
    [$where, $params] = self::legacy_weekly_where_sql($filters);
    $params[] = max(1, min(1000, $limit));
    $params[] = max(0, $offset);
    $sql = 'SELECT * FROM ' . self::legacy_weekly_table_name() . ' ' . $where . ' ORDER BY week_start_date DESC, movie_title ASC LIMIT %d OFFSET %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function legacy_weekly_summary(array $filters = []): array {
    global $wpdb;
    [$where, $params] = self::legacy_weekly_where_sql($filters);
    $sql = 'SELECT COUNT(*) AS row_count,
                   COALESCE(SUM(total_attendance),0) AS attendance,
                   COALESCE(SUM(general_qty + discount_qty),0) AS paid,
                   COALESCE(SUM(free_qty),0) AS free,
                   COALESCE(SUM(gross_total),0) AS gross,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::legacy_weekly_table_name() . ' ' . $where;
    $row = $wpdb->get_row(self::prepare_query($sql, $params), ARRAY_A);
    $row_count = (int) ($row['row_count'] ?? 0);
    $attendance = (int) ($row['attendance'] ?? 0);
    $paid = (int) ($row['paid'] ?? 0);
    $free = (int) ($row['free'] ?? 0);
    $gross = round((float) ($row['gross'] ?? 0), 2);
    $concessions = round((float) ($row['concessions'] ?? 0), 2);
    return [
      'row_count' => $row_count,
      'attendance' => $attendance,
      'paid' => $paid,
      'free' => $free,
      'gross' => $gross,
      'concessions' => $concessions,
      'average_attendance' => $row_count > 0 ? round($attendance / $row_count, 1) : 0.0,
      'average_gross' => $row_count > 0 ? round($gross / $row_count, 2) : 0.0,
      'average_concessions' => $row_count > 0 ? round($concessions / $row_count, 2) : 0.0,
    ];
  }

  private static function legacy_weekly_where_sql(array $filters): array {
    global $wpdb;

    $where = ['1=1'];
    $params = [];

    if (!empty($filters['search'])) {
      $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
      $where[] = '(movie_title LIKE %s OR source_file LIKE %s OR week_label LIKE %s)';
      $params[] = $like;
      $params[] = $like;
      $params[] = $like;
    }
    if (!empty($filters['date_from'])) {
      $where[] = 'week_start_date >= %s';
      $params[] = (string) $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
      $where[] = 'week_start_date <= %s';
      $params[] = (string) $filters['date_to'];
    }
    if (!empty($filters['year'])) {
      $where[] = 'YEAR(week_start_date) = %d';
      $params[] = (int) $filters['year'];
    }
    if (!empty($filters['month'])) {
      $where[] = 'DATE_FORMAT(week_start_date, %s) = %s';
      $params[] = '%Y-%m';
      $params[] = (string) $filters['month'];
    }
    if (!empty($filters['day'])) {
      $where[] = 'week_start_date = %s';
      $params[] = (string) $filters['day'];
    }

    return ['WHERE ' . implode(' AND ', $where), $params];
  }

  public static function distinct_legacy_weekly_years(): array {
    global $wpdb;
    $years = $wpdb->get_col('SELECT DISTINCT YEAR(week_start_date) AS y FROM ' . self::legacy_weekly_table_name() . ' ORDER BY y DESC');
    return array_values(array_filter(array_map('intval', (array) $years)));
  }

  public static function count_legacy_weekly(array $filters = []): int {
    global $wpdb;
    [$where, $params] = self::legacy_weekly_where_sql($filters);
    $sql = 'SELECT COUNT(*) FROM ' . self::legacy_weekly_table_name() . ' ' . $where;
    return (int) $wpdb->get_var(self::prepare_query($sql, $params));
  }

  public static function top_legacy_titles(array $filters = [], int $limit = 5, string $order_by = 'gross'): array {
    global $wpdb;
    [$where, $params] = self::legacy_weekly_where_sql($filters);
    $params[] = max(1, min(25, $limit));
    $order_sql = $order_by === 'concessions'
      ? 'concessions DESC, gross DESC, attendance DESC'
      : 'gross DESC, concessions DESC, attendance DESC';
    $sql = 'SELECT movie_title,
                   COUNT(*) AS row_count,
                   COALESCE(SUM(total_attendance),0) AS attendance,
                   COALESCE(SUM(gross_total),0) AS gross,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::legacy_weekly_table_name() . ' ' . $where . '
            GROUP BY normalized_title, movie_title
            ORDER BY ' . $order_sql . '
            LIMIT %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function get_legacy_weekly(int $entry_id): ?array {
    global $wpdb;
    if ($entry_id <= 0) {
      return null;
    }

    $row = $wpdb->get_row($wpdb->prepare(
      'SELECT * FROM ' . self::legacy_weekly_table_name() . ' WHERE id = %d LIMIT 1',
      $entry_id
    ), ARRAY_A);

    return is_array($row) ? $row : null;
  }

  public static function update_legacy_weekly(int $entry_id, array $data, bool $manual = false): bool {
    global $wpdb;
    $existing = self::get_legacy_weekly($entry_id);
    if (!$existing) {
      return false;
    }

    $movie_title = sanitize_text_field((string) ($data['movie_title'] ?? $existing['movie_title']));
    $payload = [
      'updated_at' => current_time('mysql'),
      'week_start_date' => sanitize_text_field((string) ($data['week_start_date'] ?? $existing['week_start_date'])),
      'week_end_date' => sanitize_text_field((string) ($data['week_end_date'] ?? $existing['week_end_date'])),
      'movie_title' => $movie_title,
      'normalized_title' => self::normalize_title($movie_title),
      'rating' => sanitize_text_field((string) ($data['rating'] ?? $existing['rating'])),
      'weeks_run' => sanitize_text_field((string) ($data['weeks_run'] ?? $existing['weeks_run'])),
      'general_qty' => max(0, (int) ($data['general_qty'] ?? $existing['general_qty'])),
      'discount_qty' => max(0, (int) ($data['discount_qty'] ?? $existing['discount_qty'])),
      'free_qty' => max(0, (int) ($data['free_qty'] ?? $existing['free_qty'])),
      'total_attendance' => max(0, (int) ($data['total_attendance'] ?? $existing['total_attendance'])),
      'gross_total' => round((float) ($data['gross_total'] ?? $existing['gross_total']), 2),
      'concessions_total' => round((float) ($data['concessions_total'] ?? $existing['concessions_total']), 2),
      'notes' => isset($data['notes']) ? sanitize_text_field((string) $data['notes']) : (string) ($existing['notes'] ?? ''),
    ];

    if ($manual) $payload['is_locked']=isset($data['is_locked']) ? (!empty($data['is_locked'])?1:0) : 1;
    return self::update_protected_row(self::legacy_weekly_table_name(), $payload, $entry_id, $manual);
  }

  private static function rental_entry_where_sql(array $filters): array {
    global $wpdb;

    $where = ['1=1'];
    $params = [];

    if (!empty($filters['search'])) {
      $like = '%' . $wpdb->esc_like((string) $filters['search']) . '%';
      $where[] = '(rental_title LIKE %s OR customer_name LIKE %s OR rental_type LIKE %s OR notes LIKE %s)';
      $params[] = $like;
      $params[] = $like;
      $params[] = $like;
      $params[] = $like;
    }
    if (!empty($filters['date_from'])) {
      $where[] = 'report_date >= %s';
      $params[] = (string) $filters['date_from'];
    }
    if (!empty($filters['date_to'])) {
      $where[] = 'report_date <= %s';
      $params[] = (string) $filters['date_to'];
    }
    if (!empty($filters['year'])) {
      $where[] = 'YEAR(report_date) = %d';
      $params[] = (int) $filters['year'];
    }
    if (!empty($filters['month'])) {
      $where[] = 'DATE_FORMAT(report_date, %s) = %s';
      $params[] = '%Y-%m';
      $params[] = (string) $filters['month'];
    }
    if (!empty($filters['day'])) {
      $where[] = 'report_date = %s';
      $params[] = (string) $filters['day'];
    }

    return ['WHERE ' . implode(' AND ', $where), $params];
  }

  public static function distinct_source_types(): array {
    global $wpdb;
    $values = $wpdb->get_col('SELECT DISTINCT source_type FROM ' . self::entries_table_name() . ' WHERE source_type <> "" ORDER BY source_type ASC');
    return array_values(array_filter(array_map('strval', (array) $values)));
  }

  public static function top_rentals(array $filters = [], int $limit = 5, string $order_by = 'concessions'): array {
    global $wpdb;
    [$where, $params] = self::rental_entry_where_sql($filters);
    $params[] = max(1, min(25, $limit));
    $order_sql = $order_by === 'invoice'
      ? 'invoice_total DESC, concessions DESC, row_count DESC'
      : 'concessions DESC, invoice_total DESC, row_count DESC';
    $sql = 'SELECT rental_title,
                   COUNT(*) AS row_count,
                   COALESCE(SUM(CASE WHEN LOWER(TRIM(status)) NOT IN (\'cancelled\', \'canceled\') THEN invoice_amount ELSE 0 END),0) AS invoice_total,
                   COALESCE(SUM(concessions_total),0) AS concessions
            FROM ' . self::rental_entries_table_name() . ' ' . $where . '
            GROUP BY normalized_title, rental_title
            ORDER BY ' . $order_sql . '
            LIMIT %d';
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function create_import_batch(string $source_kind, string $label): int {
    global $wpdb;
    $inserted = $wpdb->insert(self::import_batch_table_name(), [
      'created_at' => current_time('mysql'),
      'created_by' => get_current_user_id() ?: null,
      'source_kind' => sanitize_text_field($source_kind),
      'label' => sanitize_text_field($label),
      'status' => 'running',
    ]);
    return $inserted === false || (int) $inserted < 1 ? 0 : max(0, (int) $wpdb->insert_id);
  }

  public static function add_import_file(int $batch_id, string $original_name, string $stored_path, string $parser_type, string $status): int {
    global $wpdb;
    if ($batch_id < 1) return 0;
    $inserted = $wpdb->insert(self::import_file_table_name(), [
      'batch_id' => $batch_id,
      'created_at' => current_time('mysql'),
      'original_name' => sanitize_file_name($original_name),
      'stored_path' => $stored_path,
      'parser_type' => sanitize_text_field($parser_type),
      'status' => sanitize_text_field($status),
    ]);
    return $inserted === false || (int) $inserted < 1 ? 0 : max(0, (int) $wpdb->insert_id);
  }

  private static function import_update_succeeded(string $table, int $id, $updated): bool {
    global $wpdb;
    if ($updated === false || $id < 1) return false;
    if ((int) $updated > 0) return true;
    $found = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE id = %d", $id));
    return $wpdb->last_error === '' && (int) $found === $id;
  }

  public static function update_import_file_path(int $file_id, string $stored_path): bool {
    global $wpdb;
    if ($file_id < 1) return false;
    $table = self::import_file_table_name();
    $updated = $wpdb->update($table, ['stored_path' => $stored_path], ['id' => $file_id]);
    return self::import_update_succeeded($table, $file_id, $updated);
  }

  public static function update_import_file_status(int $file_id, string $status, int $rows_parsed, int $rows_imported, int $warning_count, string $error_message = ''): bool {
    global $wpdb;
    if ($file_id < 1) return false;
    $table = self::import_file_table_name();
    $updated = $wpdb->update($table, [
      'status' => sanitize_text_field($status),
      'rows_parsed' => max(0, $rows_parsed),
      'rows_imported' => max(0, $rows_imported),
      'warning_count' => max(0, $warning_count),
      'error_message' => $error_message,
    ], ['id' => $file_id]);
    return self::import_update_succeeded($table, $file_id, $updated);
  }

  public static function finish_import_batch(int $batch_id, int $file_count, int $rows_created, int $rows_updated, int $rows_skipped, int $warning_count, string $status): bool {
    global $wpdb;
    if ($batch_id < 1) return false;
    $table = self::import_batch_table_name();
    $updated = $wpdb->update($table, [
      'file_count' => max(0, $file_count),
      'rows_created' => max(0, $rows_created),
      'rows_updated' => max(0, $rows_updated),
      'rows_skipped' => max(0, $rows_skipped),
      'warning_count' => max(0, $warning_count),
      'status' => sanitize_text_field($status),
      'summary_json' => wp_json_encode([
        'rows_created' => $rows_created,
        'rows_updated' => $rows_updated,
        'rows_skipped' => $rows_skipped,
        'warning_count' => $warning_count,
      ]),
    ], ['id' => $batch_id]);
    return self::import_update_succeeded($table, $batch_id, $updated);
  }

  public static function latest_import_batch(): ?array {
    global $wpdb;
    $row = $wpdb->get_row('SELECT * FROM ' . self::import_batch_table_name() . ' ORDER BY id DESC LIMIT 1', ARRAY_A);
    return $row ?: null;
  }

  public static function latest_log(array $event_types = [], ?bool $success = null): ?array {
    global $wpdb;
    $where = ['1=1'];
    $params = [];

    if ($event_types) {
      $placeholders = implode(',', array_fill(0, count($event_types), '%s'));
      $where[] = 'event_type IN (' . $placeholders . ')';
      foreach ($event_types as $event_type) {
        $params[] = (string) $event_type;
      }
    }
    if ($success !== null) {
      $where[] = 'success = %d';
      $params[] = $success ? 1 : 0;
    }

    $sql = 'SELECT * FROM ' . self::log_table_name() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT 1';
    $row = $wpdb->get_row(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($row) ? $row : null;
  }

  public static function count_logs_by_type(string $event_type, int $days = 30): int {
    global $wpdb;
    $days = max(1, $days);
    $threshold = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));
    return (int) $wpdb->get_var($wpdb->prepare(
      'SELECT COUNT(*) FROM ' . self::log_table_name() . ' WHERE event_type = %s AND created_at >= %s',
      $event_type,
      $threshold
    ));
  }

  public static function backfill_movie_metadata(int $limit = 500, bool $force = false): array {
    global $wpdb;
    $limit = max(1, min(5000, $limit));
    $where = $force ? '1=1' : "(studio = '' OR genre = '' OR studio IS NULL OR genre IS NULL)";
    $where = 'is_locked = 0 AND (' . $where . ')';
    $wpdb->last_error = '';
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT id, report_date, movie_title, studio, genre FROM ' . self::entries_table_name() . ' WHERE ' . $where . ' ORDER BY report_date DESC, id DESC LIMIT %d',
      $limit
    ), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) {
      throw new \RuntimeException('Movie metadata backfill could not read candidate rows. No metadata lookups or row updates were attempted.');
    }

    $updated = 0;
    $skipped = 0;
    foreach ($rows as $row) {
      $enriched = Metadata::enrich_movie_row($row, $force);
      $studio = sanitize_text_field((string) ($enriched['studio'] ?? ''));
      $genre = sanitize_text_field((string) ($enriched['genre'] ?? ''));
      $current_studio = (string) ($row['studio'] ?? '');
      $current_genre = (string) ($row['genre'] ?? '');
      if ($studio === $current_studio && $genre === $current_genre) {
        $skipped++;
        continue;
      }

      $result = self::update_protected_row(
        self::entries_table_name(),
        [
          'updated_at' => current_time('mysql'),
          'studio' => $studio,
          'genre' => $genre,
        ],
        (int) $row['id']
      );
      if ($result) {
        $updated++;
      } else {
        $skipped++;
      }
    }

    return [
      'processed' => count((array) $rows),
      'updated' => $updated,
      'skipped' => $skipped,
    ];
  }

  public static function top_movie_group_average(array $filters, string $group_by, string $metric): ?array {
    global $wpdb;
    if ($group_by === 'genre') {
      return self::top_movie_genre_average($filters, $metric);
    }

    if ($group_by !== 'studio') {
      return null;
    }

    $metric_column = $metric === 'concessions' ? 'concessions_total' : 'gross_total';
    [$where, $params] = self::entry_where_sql($filters);
    $sql = 'SELECT ' . $group_by . ' AS label,
                   COUNT(*) AS row_count,
                   COALESCE(AVG(' . $metric_column . '),0) AS average_value,
                   COALESCE(SUM(' . $metric_column . '),0) AS total_value
            FROM ' . self::entries_table_name() . ' ' . $where . '
              AND ' . $group_by . " <> ''
            GROUP BY " . $group_by . '
            ORDER BY average_value DESC, total_value DESC, row_count DESC
            LIMIT 1';
    $row = $wpdb->get_row(self::prepare_query($sql, $params), ARRAY_A);
    return is_array($row) ? $row : null;
  }

  public static function top_movie_groups(array $filters, string $group_by, int $limit = 5, string $metric = 'gross'): array {
    if ($group_by === 'genre') {
      return self::top_movie_genre_groups($filters, $limit, $metric);
    }

    if ($group_by !== 'studio') {
      return [];
    }

    global $wpdb;
    $limit = max(1, min(20, $limit));
    $metric_column = $metric === 'concessions' ? 'concessions_total' : 'gross_total';
    $secondary_column = $metric === 'concessions' ? 'gross_total' : 'concessions_total';
    [$where, $params] = self::entry_where_sql($filters);
    $sql = 'SELECT studio AS label,
                   COUNT(*) AS row_count,
                   COALESCE(SUM(' . $metric_column . '),0) AS primary_total,
                   COALESCE(SUM(' . $secondary_column . '),0) AS secondary_total
            FROM ' . self::entries_table_name() . ' ' . $where . '
              AND studio <> ""
            GROUP BY studio
            ORDER BY primary_total DESC, secondary_total DESC, row_count DESC
            LIMIT %d';
    $params[] = $limit;
    $rows = $wpdb->get_results(self::prepare_query($sql, $params), ARRAY_A);
    return array_values(array_filter(array_map(static function ($row) {
      return is_array($row) ? $row : null;
    }, (array) $rows)));
  }

  private static function top_movie_genre_average(array $filters, string $metric): ?array {
    $rows = self::iterate_dataset('movies', $filters);

    $metric_key = $metric === 'concessions' ? 'concessions_total' : 'gross_total';
    $genres = [];
    foreach ($rows as $row) {
      $genre_value = trim((string) ($row['genre'] ?? ''));
      if ($genre_value === '') {
        continue;
      }

      $tokens = array_values(array_filter(array_map('trim', explode(',', $genre_value))));
      if (!$tokens) {
        continue;
      }

      $value = (float) ($row[$metric_key] ?? 0);
      foreach ($tokens as $token) {
        if (!isset($genres[$token])) {
          $genres[$token] = [
            'label' => $token,
            'row_count' => 0,
            'average_value' => 0.0,
            'total_value' => 0.0,
          ];
        }
        $genres[$token]['row_count']++;
        $genres[$token]['total_value'] += $value;
      }
    }

    if (!$genres) {
      return null;
    }

    foreach ($genres as &$genre_row) {
      $genre_row['average_value'] = $genre_row['row_count'] > 0
        ? $genre_row['total_value'] / $genre_row['row_count']
        : 0.0;
    }
    unset($genre_row);

    uasort($genres, static function (array $a, array $b): int {
      return [$b['average_value'], $b['total_value'], $b['row_count'], $a['label']]
        <=> [$a['average_value'], $a['total_value'], $a['row_count'], $b['label']];
    });

    $top = reset($genres);
    return is_array($top) ? $top : null;
  }

  private static function top_movie_genre_groups(array $filters, int $limit = 5, string $metric = 'gross'): array {
    $rows = self::iterate_dataset('movies', $filters);

    $primary_key = $metric === 'concessions' ? 'concessions_total' : 'gross_total';
    $secondary_key = $metric === 'concessions' ? 'gross_total' : 'concessions_total';
    $genres = [];
    foreach ($rows as $row) {
      $genre_value = trim((string) ($row['genre'] ?? ''));
      if ($genre_value === '') {
        continue;
      }

      $tokens = array_values(array_filter(array_map('trim', explode(',', $genre_value))));
      if (!$tokens) {
        continue;
      }

      $primary_value = (float) ($row[$primary_key] ?? 0);
      $secondary_value = (float) ($row[$secondary_key] ?? 0);
      foreach ($tokens as $token) {
        if (!isset($genres[$token])) {
          $genres[$token] = [
            'label' => $token,
            'row_count' => 0,
            'primary_total' => 0.0,
            'secondary_total' => 0.0,
          ];
        }
        $genres[$token]['row_count']++;
        $genres[$token]['primary_total'] += $primary_value;
        $genres[$token]['secondary_total'] += $secondary_value;
      }
    }

    uasort($genres, static function (array $a, array $b): int {
      $cmp = $b['primary_total'] <=> $a['primary_total'];
      if ($cmp !== 0) {
        return $cmp;
      }
      $cmp = $b['secondary_total'] <=> $a['secondary_total'];
      if ($cmp !== 0) {
        return $cmp;
      }
      return $b['row_count'] <=> $a['row_count'];
    });

    return array_slice(array_values($genres), 0, max(1, min(20, $limit)));
  }

  public static function dashboard_snapshot(string $scope = 'last12', int $year = 0): array {
    $timezone = new \DateTimeZone(Settings::get_report_timezone());
    $today = new \DateTimeImmutable('now', $timezone);
    $filters = [];
    $label = 'All time';

    if ($scope === 'year' && $year > 0) {
      $filters = ['year' => $year];
      $label = (string) $year;
    } elseif ($scope === 'last12') {
      $filters = [
        'date_from' => $today->modify('first day of -11 months')->format('Y-m-d'),
        'date_to' => $today->format('Y-m-d'),
      ];
      $label = $filters['date_from'] . ' to ' . $filters['date_to'];
    }

    return [
      'movies' => self::entries_summary($filters),
      'live' => self::live_entries_summary($filters),
      'rentals' => self::rental_entries_summary($filters),
      'legacy' => self::legacy_weekly_summary($filters),
      'last_sync' => self::latest_log(['sync_tables', 'scheduled_sync'], true),
      'last_grosses_email' => self::latest_log(['send_report'], true),
      'last_advertiser_email' => self::latest_log(['send_advertiser_summary'], true),
      'recent_anomalies' => self::count_logs_by_type('anomaly', 30),
      'top_movies_by_gross' => self::top_movie_titles($filters, 5, 'gross'),
      'top_movies_by_concessions' => self::top_movie_titles($filters, 5, 'concessions'),
      'top_studios_by_gross' => self::top_movie_groups($filters, 'studio', 5, 'gross'),
      'top_studios_by_concessions' => self::top_movie_groups($filters, 'studio', 5, 'concessions'),
      'top_genres_by_gross' => self::top_movie_groups($filters, 'genre', 5, 'gross'),
      'top_genres_by_concessions' => self::top_movie_groups($filters, 'genre', 5, 'concessions'),
      'top_live_by_gross' => self::top_live_titles($filters, 5, 'gross'),
      'top_rentals_by_concessions' => self::top_rentals($filters, 5, 'concessions'),
      'studio_avg_gross' => self::top_movie_group_average($filters, 'studio', 'gross'),
      'studio_avg_concessions' => self::top_movie_group_average($filters, 'studio', 'concessions'),
      'genre_avg_gross' => self::top_movie_group_average($filters, 'genre', 'gross'),
      'genre_avg_concessions' => self::top_movie_group_average($filters, 'genre', 'concessions'),
      'top_window_label' => $label,
      'scope' => $scope,
      'year' => $year,
    ];
  }

  public static function concessions_by_date(string $date_from, string $date_to): array {
    global $wpdb;
    $totals = [];

    $movie_rows = $wpdb->get_results($wpdb->prepare(
      'SELECT report_date AS date_key, COALESCE(SUM(concessions_total),0) AS total
       FROM ' . self::entries_table_name() . '
       WHERE report_date BETWEEN %s AND %s
       GROUP BY report_date',
      $date_from,
      $date_to
    ), ARRAY_A);
    if (!is_array($movie_rows) || !empty($wpdb->last_error)) throw new \RuntimeException('Could not read movie concessions totals.');
    foreach ((array) $movie_rows as $row) {
      $totals[(string) $row['date_key']]['movies'] = round((float) ($row['total'] ?? 0), 2);
    }

    $live_rows = $wpdb->get_results($wpdb->prepare(
      'SELECT report_date AS date_key, COALESCE(SUM(concessions_total),0) AS total
       FROM ' . self::live_entries_table_name() . '
       WHERE report_date BETWEEN %s AND %s
       GROUP BY report_date',
      $date_from,
      $date_to
    ), ARRAY_A);
    if (!is_array($live_rows) || !empty($wpdb->last_error)) throw new \RuntimeException('Could not read live-show concessions totals.');
    foreach ((array) $live_rows as $row) {
      $totals[(string) $row['date_key']]['live'] = round((float) ($row['total'] ?? 0), 2);
    }

    $rental_rows = $wpdb->get_results($wpdb->prepare(
      'SELECT report_date AS date_key, COALESCE(SUM(concessions_total),0) AS total
       FROM ' . self::rental_entries_table_name() . '
       WHERE report_date BETWEEN %s AND %s
       GROUP BY report_date',
      $date_from,
      $date_to
    ), ARRAY_A);
    if (!is_array($rental_rows) || !empty($wpdb->last_error)) throw new \RuntimeException('Could not read rental concessions totals.');
    foreach ((array) $rental_rows as $row) {
      $totals[(string) $row['date_key']]['rentals'] = round((float) ($row['total'] ?? 0), 2);
    }

    foreach ($totals as $date_key => $row) {
      $movies = (float) ($row['movies'] ?? 0);
      $live = (float) ($row['live'] ?? 0);
      $rentals = (float) ($row['rentals'] ?? 0);
      $totals[$date_key] = [
        'movies' => $movies,
        'live' => $live,
        'rentals' => $rentals,
        'assigned_total' => round($movies + $live + $rentals, 2),
      ];
    }

    return $totals;
  }

  private static function log_where_sql(array $filters): array {
    $where = ['WHERE 1=1'];
    $params = [];

    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
      $like = '%' . self::escape_like($search) . '%';
      $where[] = 'AND (event_type LIKE %s OR mode LIKE %s OR message LIKE %s OR report_end_date LIKE %s)';
      array_push($params, $like, $like, $like, $like);
    }

    $event_type = trim((string) ($filters['event_type'] ?? ''));
    if ($event_type !== '') {
      $where[] = 'AND event_type = %s';
      $params[] = $event_type;
    }

    $result = (string) ($filters['result'] ?? '');
    if ($result === 'review') {
      $where[] = "AND event_type = 'anomaly'";
    } elseif ($result === 'success') {
      $where[] = "AND success = 1 AND event_type <> 'anomaly'";
    } elseif ($result === 'failed') {
      $where[] = "AND success = 0 AND event_type <> 'anomaly'";
    } elseif (array_key_exists('success', $filters) && $filters['success'] !== '' && $filters['success'] !== null) {
      $where[] = 'AND success = %d';
      $params[] = (int) ((bool) $filters['success']);
    }

    $date_from = trim((string) ($filters['date_from'] ?? ''));
    if ($date_from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from)) {
      $where[] = 'AND created_at >= %s';
      $params[] = $date_from . ' 00:00:00';
    }

    $date_to = trim((string) ($filters['date_to'] ?? ''));
    if ($date_to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) {
      $where[] = 'AND created_at <= %s';
      $params[] = $date_to . ' 23:59:59';
    }

    return [implode(' ', $where), $params];
  }

  private static function escape_like(string $value): string {
    global $wpdb;
    return $wpdb->esc_like($value);
  }

  public static function list_import_batches(int $limit = 25): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT * FROM ' . self::import_batch_table_name() . ' ORDER BY id DESC LIMIT %d',
      max(1, min(200, $limit))
    ), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function list_import_files(int $batch_id): array {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
      'SELECT * FROM ' . self::import_file_table_name() . ' WHERE batch_id = %d ORDER BY id ASC',
      $batch_id
    ), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  public static function reset_grosses_data(): void {
    global $wpdb;

    foreach ([
      self::entries_table_name(),
      self::history_table_name(),
      self::table_name(),
      self::import_file_table_name(),
      self::import_batch_table_name(),
    ] as $table_name) {
      $wpdb->query('TRUNCATE TABLE ' . $table_name);
    }

    delete_option('roxy_grosses_workbook_snapshots');
  }

  public static function backup_table_names(): array {
    global $wpdb;
    $tables = [
      self::entries_table_name(),
      self::live_entries_table_name(),
      self::rental_entries_table_name(),
      self::legacy_weekly_table_name(),
      self::log_table_name(),
      self::table_name(),
      self::history_table_name(),
      self::import_batch_table_name(),
      self::import_file_table_name(),
    ];
    if (self::refund_review_schema_present()) $tables[] = $wpdb->prefix . self::REFUND_REVIEW_TABLE;
    return $tables;
  }

  public static function unresolved_movie_metadata_count(): int {
    global $wpdb;
    return (int) $wpdb->get_var(
      'SELECT COUNT(*) FROM ' . self::entries_table_name() . " WHERE studio = '' OR studio IS NULL OR genre = '' OR genre IS NULL"
    );
  }

  public static function unresolved_movie_metadata_titles(int $limit = 100): array {
    global $wpdb;
    $limit = max(1, min(500, $limit));
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT
        movie_title,
        COUNT(*) AS row_count,
        MIN(report_date) AS first_date,
        MAX(report_date) AS last_date,
        MAX(CASE WHEN studio = '' OR studio IS NULL THEN 1 ELSE 0 END) AS missing_studio,
        MAX(CASE WHEN genre = '' OR genre IS NULL THEN 1 ELSE 0 END) AS missing_genre
      FROM " . self::entries_table_name() . "
      WHERE studio = '' OR studio IS NULL OR genre = '' OR genre IS NULL
      GROUP BY movie_title
      ORDER BY last_date DESC, movie_title ASC
      LIMIT %d",
      $limit
    ), ARRAY_A);
    return is_array($rows) ? $rows : [];
  }

  private static function prepare_query(string $sql, array $params): string {
    global $wpdb;
    return $params ? $wpdb->prepare($sql, ...$params) : $sql;
  }
}
