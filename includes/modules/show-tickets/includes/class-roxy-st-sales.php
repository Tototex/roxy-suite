<?php
namespace RoxyST;

if (!defined('ABSPATH')) exit;

class Sales {
  private static array $stats_cache = [];
  private static array $stats_read_errors = [];
  /** Showing IDs captured before order-item mutations, keyed by order/item. */
  private static array $admin_item_save_showings = [];
  private static array $item_mutation_showings = [];
  private static array $deleted_item_orders = [];
  private const META_KEY = '_roxy_sales_stats';
  private const LEGACY_SCAN_COMPLETE_KEY = '_roxy_legacy_sales_scan_complete';
  private const CACHE_VERSION = 3;

  public static function init(): void {
    add_action('woocommerce_order_status_changed', [__CLASS__, 'on_order_changed'], 20, 1);
    add_action('woocommerce_checkout_order_processed', [__CLASS__, 'on_order_changed'], 20, 1);
    add_action('woocommerce_refund_created', [__CLASS__, 'on_refund_created'], 20, 2);
    add_action('woocommerce_refund_deleted', [__CLASS__, 'on_refund_deleted'], 20, 2);
    add_action('woocommerce_before_save_order_items', [__CLASS__, 'before_order_items_saved'], 1, 2);
    add_action('woocommerce_saved_order_items', [__CLASS__, 'on_order_items_saved'], 20, 2);
    add_action('woocommerce_update_order_item', [__CLASS__, 'on_order_item_updated'], 20, 3);
    add_action('woocommerce_before_delete_order_item', [__CLASS__, 'before_order_item_deleted'], 1, 1);
    add_action('woocommerce_delete_order_item', [__CLASS__, 'on_order_item_deleted'], 20, 1);
    add_action('save_post_' . CPT::POST_TYPE, [__CLASS__, 'on_showing_saved'], 30, 1);
  }

  /** Capture the old projection membership before Woo's admin line-item edits. */
  public static function before_order_items_saved(int $order_id, array $items = []): void {
    if ($order_id <= 0) return;
    self::$admin_item_save_showings[$order_id] = self::showing_ids_for_order($order_id);
  }

  /** Refresh once after Woo has finished applying all admin line-item changes. */
  public static function on_order_items_saved(int $order_id, array $items = []): void {
    if ($order_id <= 0) return;
    $previous = self::$admin_item_save_showings[$order_id] ?? [];
    unset(self::$admin_item_save_showings[$order_id]);
    self::refresh_order_projection($order_id, $previous);
    self::clear_order_item_mutation_state($order_id);
  }

  /** Generic Woo item update path, outside the batched admin save path. */
  public static function on_order_item_updated(int $item_id, $item_or_args, int $order_id = 0): void {
    // Woo emits this action as (id, item, order_id) through CRUD and as
    // (id, args) through wc_update_order_item(). Normalize both signatures.
    $item = is_object($item_or_args) ? $item_or_args
      : self::get_order_item($item_id);
    if ($order_id <= 0 && is_object($item) && method_exists($item, 'get_order_id')) {
      $order_id = (int) $item->get_order_id();
    }
    if ($order_id <= 0 || isset(self::$admin_item_save_showings[$order_id])) return;
    // Use the order's current mappings plus durable discovery markers. The
    // updated item may no longer map to a showing after ticket-to-merch edits.
    $showing_ids = self::showing_ids_for_order($order_id);
    if (!$showing_ids) return;
    self::refresh_order_projection($order_id, $showing_ids);
  }

  /** Capture parent and projection membership before the item row is removed. */
  public static function before_order_item_deleted(int $item_id): void {
    $item = self::get_order_item($item_id);
    $order_id = is_object($item) && method_exists($item, 'get_order_id') ? (int) $item->get_order_id() : 0;
    $showing_ids = self::showing_ids_for_item($item);
    if (!$showing_ids || ($order_id > 0 && isset(self::$admin_item_save_showings[$order_id]))) return;
    self::$deleted_item_orders[$item_id] = $order_id;
    self::$item_mutation_showings[$item_id] = ['order_id' => $order_id, 'showings' => $showing_ids];
  }

  /** Generic deletion path, after the deleted item is no longer queryable. */
  public static function on_order_item_deleted(int $item_id): void {
    $order_id = self::$deleted_item_orders[$item_id] ?? 0;
    $previous = self::$item_mutation_showings[$item_id]['showings'] ?? [];
    unset(self::$deleted_item_orders[$item_id], self::$item_mutation_showings[$item_id]);
    if ($order_id > 0 && !isset(self::$admin_item_save_showings[$order_id])) {
      self::refresh_order_projection($order_id, $previous);
    }
  }

  /** Refresh the union so removing the last ticket line still clears its showing cache. */
  private static function refresh_order_projection(int $order_id, array $additional_showing_ids = []): void {
    $order = wc_get_order($order_id);
    $markers_saved = self::order_is_reportable($order) ? self::mark_order_showings($order_id) : true;
    $showing_ids = array_values(array_unique(array_map('intval', array_merge(
      self::showing_ids_for_order($order_id), $additional_showing_ids
    ))));
    foreach ($showing_ids as $showing_id) {
      if ($showing_id > 0) self::refresh_showing_stats($showing_id, !$markers_saved);
    }
  }

  private static function order_is_reportable($order): bool {
    if (!is_object($order)) return false;
    $status = method_exists($order, 'get_status') ? (string) $order->get_status() : '';
    if (in_array($status, ['processing', 'completed'], true)) return true;
    return method_exists($order, 'is_paid') && (bool) $order->is_paid();
  }

  private static function clear_order_item_mutation_state(int $order_id): void {
    foreach (self::$item_mutation_showings as $item_id => $state) {
      if ((int) ($state['order_id'] ?? 0) === $order_id) {
        unset(self::$item_mutation_showings[$item_id], self::$deleted_item_orders[$item_id]);
      }
    }
  }

  private static function showing_ids_for_item($item): array {
    if (!is_object($item) || !method_exists($item, 'get_product_id')) return [];
    $product_id = (int) $item->get_product_id();
    $showing_id = $product_id > 0 ? (int) get_post_meta($product_id, ROXY_ST_META_SHOWING_ID, true) : 0;
    return $showing_id > 0 ? [$showing_id] : [];
  }

  private static function get_order_item(int $item_id) {
    if ($item_id <= 0 || !class_exists('\\WC_Order_Factory')
      || !method_exists('\\WC_Order_Factory', 'get_order_item')) return null;
    return \WC_Order_Factory::get_order_item($item_id);
  }

  public static function on_showing_saved(int $showing_id): void {
    self::refresh_showing_stats($showing_id);
  }

  public static function on_order_changed(int $order_id): void {
    $markers_saved = self::mark_order_showings($order_id);
    foreach (self::showing_ids_for_order($order_id) as $showing_id) {
      self::refresh_showing_stats($showing_id, !$markers_saved);
    }
  }

  public static function on_refund_created(int $refund_id, array $args = []): void {
    $order_id = isset($args['order_id']) ? (int) $args['order_id'] : 0;
    if ($order_id > 0) {
      self::on_order_changed($order_id);
    }
  }

  public static function on_refund_deleted(int $refund_id, int $order_id): void {
    if ($order_id > 0) self::on_order_changed($order_id);
  }

  public static function get_showing_stats(int $showing_id): array {
    $showing_id = (int) $showing_id;
    if ($showing_id <= 0) {
      return self::empty_stats();
    }
    if (isset(self::$stats_read_errors[$showing_id])) {
      $cached = get_post_meta($showing_id, self::META_KEY, true);
      if (is_array($cached) && (int) ($cached['cache_version'] ?? 0) === self::CACHE_VERSION) {
        unset($cached['cache_version'], $cached['generated_at']);
        return array_merge(self::empty_stats(), $cached, ['read_error' => true]);
      }
      return array_merge(self::empty_stats(), ['read_error' => true]);
    }
    if (isset(self::$stats_cache[$showing_id])) {
      return self::$stats_cache[$showing_id];
    }

    $cached = get_post_meta($showing_id, self::META_KEY, true);
    if (is_array($cached) && (int) ($cached['cache_version'] ?? 0) === self::CACHE_VERSION) {
      unset($cached['cache_version'], $cached['generated_at']);
      return self::$stats_cache[$showing_id] = array_merge(self::empty_stats(), $cached);
    }

    return self::refresh_showing_stats($showing_id);
  }

  public static function refresh_showing_stats(int $showing_id, bool $force_legacy_scan = false): array {
    $showing_id = (int) $showing_id;
    if ($showing_id <= 0) {
      return self::empty_stats();
    }

    $refresh_lock = self::acquire_stats_refresh_lock($showing_id);
    if ($refresh_lock === false) {
      return self::stats_refresh_error($showing_id, 'Could not acquire the showing totals refresh lock.');
    }

    try {
      $stats = self::calculate_showing_stats($showing_id, $force_legacy_scan);
      // A reconnect drops MySQL named locks. Never persist a snapshot unless
      // this exact connection still owns the per-showing serialization lock.
      if (!self::owns_stats_refresh_lock($refresh_lock)) {
        throw new \RuntimeException('The database connection lost the showing totals refresh lock.');
      }
      $stored = $stats;
      $stored['cache_version'] = self::CACHE_VERSION;
      $stored['generated_at'] = current_time('mysql');
      update_post_meta($showing_id, self::META_KEY, $stored);
      if (!self::owns_stats_refresh_lock($refresh_lock)) {
        // A reconnect during update_post_meta can retry on a new connection
        // without the named lock. Remove only this exact candidate value; a
        // newer concurrent projection will not match and remains untouched.
        delete_post_meta($showing_id, self::META_KEY, $stored);
        throw new \RuntimeException('The database connection lost the showing totals refresh lock while saving.');
      }
      global $wpdb;
      if (is_object($wpdb) && !empty($wpdb->last_error)) {
        throw new \RuntimeException('The showing totals cache write failed.');
      }
      if (get_post_meta($showing_id, self::META_KEY, true) !== $stored) {
        throw new \RuntimeException('The showing totals cache write could not be verified.');
      }
    } catch (\Throwable $e) {
      return self::stats_refresh_error($showing_id, $e->getMessage());
    } finally {
      self::release_stats_refresh_lock($refresh_lock);
    }

    unset(self::$stats_read_errors[$showing_id]);
    self::$stats_cache[$showing_id] = $stats;
    return $stats;
  }

  /** Acquire a connection-owned MySQL lock to serialize projection snapshots. */
  private static function acquire_stats_refresh_lock(int $showing_id) {
    global $wpdb;
    if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) return false;
    $owner = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    if ($owner <= 0) return false;
    $lock = 'roxy_sales_stats_' . md5((string) (function_exists('get_current_blog_id') ? get_current_blog_id() : 1) . ':' . $showing_id);
    $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 5));
    if ((string) $acquired !== '1') return false;
    $lease = ['owner' => $owner, 'name' => $lock];
    if (self::owns_stats_refresh_lock($lease)) return $lease;
    self::release_stats_refresh_lock($lease);
    return false;
  }

  private static function owns_stats_refresh_lock(array $lease): bool {
    global $wpdb;
    if (!is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) return false;
    $owner = (int) ($lease['owner'] ?? 0);
    $name = (string) ($lease['name'] ?? '');
    if ($owner <= 0 || $name === '') return false;
    $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
    $lock_owner = (int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $name));
    return $connection === $owner && $lock_owner === $owner;
  }

  private static function release_stats_refresh_lock(array $lease): void {
    global $wpdb;
    $owner = (int) ($lease['owner'] ?? 0);
    $name = (string) ($lease['name'] ?? '');
    if ($owner <= 0 || $name === '' || !is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) return;
    if ((int) $wpdb->get_var('SELECT CONNECTION_ID()') !== $owner) return;
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $name)) === $owner) {
      $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }
  }

  private static function stats_refresh_error(int $showing_id, string $message): array {
    self::$stats_read_errors[$showing_id] = true;
    if (function_exists('error_log')) {
      error_log('[Roxy Suite Sales] Showing ' . $showing_id . ' totals refresh failed: ' . $message);
    }
    // Retain last-known-good totals and fail closed for capacity decisions.
    $previous = get_post_meta($showing_id, self::META_KEY, true);
    if (is_array($previous) && (int) ($previous['cache_version'] ?? 0) === self::CACHE_VERSION) {
      unset($previous['cache_version'], $previous['generated_at']);
      return array_merge(self::empty_stats(), $previous, ['read_error' => true]);
    }
    return array_merge(self::empty_stats(), ['read_error' => true]);
  }

  public static function clear_showing_cache(int $showing_id): void {
    $showing_id = (int) $showing_id;
    unset(self::$stats_cache[$showing_id]);
    unset(self::$stats_read_errors[$showing_id]);
    if ($showing_id > 0) {
      delete_post_meta($showing_id, self::META_KEY);
    }
  }

  public static function sold_qty_for_showing(int $showing_id): int {
    $stats = self::get_showing_stats($showing_id);
    if (!empty($stats['read_error'])) return PHP_INT_MAX;
    return (int) ($stats['sold_qty'] ?? 0);
  }

  private static function calculate_showing_stats(int $showing_id, bool $force_legacy_scan = false): array {
    $product_map = self::product_map_for_showing($showing_id);
    if (!$product_map) {
      return self::empty_stats();
    }

    $product_ids = array_values(array_unique(array_map('intval', array_values($product_map))));
    if (!$product_ids) {
      return self::empty_stats();
    }

    $ticket_type_by_product = [];
    foreach ($product_map as $type => $pid) {
      $ticket_type_by_product[(int) $pid] = (string) $type;
    }

    $stats = self::empty_stats();
    $stats['ticket_types'] = [];
    $showing_date = self::showing_date($showing_id);

    $order_ids = self::query_showing_orders([
      'limit' => -1,
      'return' => 'ids',
      'status' => array_values(array_unique(array_merge(['processing', 'completed', 'on-hold'], function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : []))),
      'type' => 'shop_order',
      'meta_query' => [[
        'key' => '_roxy_contains_showing_' . $showing_id,
        'value' => '1',
      ]],
    ]);

    self::assert_order_ids_readable($order_ids, 'showing sales');

    if ($force_legacy_scan || !self::legacy_scan_complete($showing_id)) {
      $legacy_order_ids = self::find_and_tag_legacy_orders_for_showing($showing_id, $ticket_type_by_product);
      $order_ids = array_values(array_unique(array_merge($order_ids, $legacy_order_ids)));
    }

    foreach ($order_ids as $oid) {
      $order = wc_get_order($oid);
      if (!$order || !method_exists($order, 'get_items')) {
        throw new \RuntimeException('A showing sales order could not be read completely.');
      }
      $items = $order->get_items();
      if (!is_array($items) || (function_exists('is_wp_error') && is_wp_error($items))) {
        throw new \RuntimeException('A showing sales order returned incomplete line items.');
      }

      $status = method_exists($order, 'get_status') ? strtolower((string) $order->get_status()) : '';
      if (in_array($status, ['cancelled', 'canceled', 'refunded'], true)) continue;
      $paid_status = in_array($status, ['processing', 'completed'], true);
      $is_paid = method_exists($order, 'is_paid') && $order->is_paid();
      if (!$paid_status && !$is_paid) continue;

      $order_date = self::order_date($order);
      $is_presale_order = $showing_date !== '' && $order_date !== '' && $order_date < $showing_date;
      $matched_order = false;
      foreach ($items as $item) {
        if (!is_object($item) || !method_exists($item, 'get_product_id') || !method_exists($item, 'get_quantity')
          || !method_exists($item, 'get_total')) {
          throw new \RuntimeException('A showing sales order returned malformed line items.');
        }
        $pid = (int) $item->get_product_id();
        if (!isset($ticket_type_by_product[$pid])) continue;

        $matched_order = true;
        $qty = max(0, (int) $item->get_quantity());
        $item_id = method_exists($item, 'get_id') ? (int) $item->get_id() : 0;
        $raw_refunded_qty = $item_id > 0 && method_exists($order, 'get_qty_refunded_for_item')
          ? $order->get_qty_refunded_for_item($item_id)
          : 0;
        if ((!is_int($raw_refunded_qty) && !is_float($raw_refunded_qty) && !is_string($raw_refunded_qty))
          || !is_numeric($raw_refunded_qty) || !is_finite((float) $raw_refunded_qty)
          || floor(abs((float) $raw_refunded_qty)) !== abs((float) $raw_refunded_qty)) {
          throw new \RuntimeException('A showing ticket refund quantity could not be read completely.');
        }
        $refunded_qty = (int) min($qty, abs((float) $raw_refunded_qty));
        $qty = max(0, $qty - min($qty, $refunded_qty));
        $type = $ticket_type_by_product[$pid];
        // These are eligible-order line values, not a dated cash ledger. Keep
        // the legacy gross field compatible; never move a later cash refund to
        // the showing/sale date by subtracting it here.
        $line_total = (float) $item->get_total();
        $raw_refunded_total = $item_id > 0 && method_exists($order, 'get_total_refunded_for_item')
          ? $order->get_total_refunded_for_item($item_id)
          : 0;
        if ((!is_int($raw_refunded_total) && !is_float($raw_refunded_total) && !is_string($raw_refunded_total))
          || !is_numeric($raw_refunded_total) || !is_finite((float) $raw_refunded_total)) {
          throw new \RuntimeException('A showing ticket refund amount could not be read completely.');
        }
        $refunded_total = abs((float) $raw_refunded_total);

        $stats['sold_qty'] += $qty;
        $stats['gross_revenue'] += $line_total;
        $stats['refunded_revenue'] += $refunded_total;
        if ($type === 'subscriber') {
          $stats['subscriber_qty'] += $qty;
        } elseif ($is_presale_order) {
          $stats['presale_qty'] += $qty;
        } else {
          $stats['day_of_qty'] += $qty;
        }

        if (!isset($stats['ticket_types'][$type])) {
          $stats['ticket_types'][$type] = [
            'qty' => 0,
            'revenue' => 0.0,
            'label' => self::ticket_type_label($showing_id, $type),
          ];
        }
        $stats['ticket_types'][$type]['qty'] += $qty;
        $stats['ticket_types'][$type]['revenue'] += $line_total;
      }

      if ($matched_order) {
        $stats['order_count']++;
      }
    }

    global $wpdb;
    if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') {
      throw new \RuntimeException('The showing sales query did not complete cleanly.');
    }

    $stats['paid_qty'] = max(0, $stats['sold_qty'] - $stats['subscriber_qty']);
    $stats['gross_revenue'] = round((float) $stats['gross_revenue'], 2);
    $stats['refunded_revenue'] = round((float) $stats['refunded_revenue'], 2);
    $stats['net_revenue'] = round($stats['gross_revenue'] - $stats['refunded_revenue'], 2);
    foreach ($stats['ticket_types'] as $type => $row) {
      $stats['ticket_types'][$type]['revenue'] = round((float) $row['revenue'], 2);
    }

    return $stats;
  }

  /** CPT storage ignores Woo's meta_query argument unless explicitly translated. */
  private static function query_showing_orders(array $args) {
    $meta = $args['meta_query'] ?? [];
    if (!$meta || !function_exists('add_filter') || !function_exists('remove_filter')) return wc_get_orders($args);
    $token = bin2hex(random_bytes(12));
    $args['roxy_sales_query'] = $token;
    $filter = static function (array $query, array $vars) use ($token, $meta): array {
      if (($vars['roxy_sales_query'] ?? '') === $token) {
        $existing = $query['meta_query'] ?? [];
        $query['meta_query'] = $existing ? ['relation' => 'AND', $existing, $meta] : $meta;
      }
      return $query;
    };
    add_filter('woocommerce_order_data_store_cpt_get_orders_query', $filter, PHP_INT_MAX, 2);
    try { return wc_get_orders($args); }
    finally { remove_filter('woocommerce_order_data_store_cpt_get_orders_query', $filter, PHP_INT_MAX); }
  }


  private static function find_and_tag_legacy_orders_for_showing(int $showing_id, array $ticket_type_by_product): array {
    $query_args = [
      'limit' => -1,
      'return' => 'ids',
      'status' => array_values(array_unique(array_merge(['processing', 'completed', 'on-hold'], function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : []))),
      'type' => 'shop_order',
    ];

    $window_start = self::legacy_scan_window_start($showing_id);
    if ($window_start !== '') {
      $query_args['date_created'] = '>=' . $window_start;
    }

    // Discover only canonical ticket-product candidates before constructing
    // Woo orders. Keep the complete scan when extensions change item semantics.
    global $wpdb;
    $extended = false;
    foreach (['woocommerce_order_item_get_product_id', 'woocommerce_order_get_items', 'woocommerce_order_item_class', 'get_order_item_metadata'] as $hook) {
      if (function_exists('has_filter') && has_filter($hook)) $extended = true;
    }
    if (!$extended && isset($wpdb->prefix) && method_exists($wpdb, 'get_col')) {
      $products = array_values(array_filter(array_map('intval', array_keys($ticket_type_by_product)), static fn($id) => $id > 0));
      if (!$products) return [];
      $items = $wpdb->prefix . 'woocommerce_order_items';
      $meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
      if (!preg_match('/^[A-Za-z0-9_]+$/', $items) || !preg_match('/^[A-Za-z0-9_]+$/', $meta)) throw new \RuntimeException('Invalid ticket order table name.');
      $placeholders = implode(',', array_fill(0, count($products), '%d'));
      $candidates = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT i.order_id FROM `{$items}` i INNER JOIN `{$meta}` m ON m.order_item_id=i.order_item_id WHERE i.order_item_type='line_item' AND m.meta_key='_product_id' AND m.meta_value IN ({$placeholders})", ...$products));
      self::assert_order_ids_readable($candidates, 'ticket-product candidates');
      // An empty include list means all orders to WooCommerce, not none.
      $query_args['include'] = $candidates ?: [0];
    }

    $order_ids = wc_get_orders($query_args);
    self::assert_order_ids_readable($order_ids, 'legacy showing sales');

    $matched = [];
    foreach ($order_ids as $order_id) {
      $order = wc_get_order($order_id);
      if (!$order || !method_exists($order, 'get_items')) {
        throw new \RuntimeException('A legacy order could not be read completely.');
      }
      $items = $order->get_items();
      if (!is_array($items) || (function_exists('is_wp_error') && is_wp_error($items))) {
        throw new \RuntimeException('A legacy order returned incomplete line items.');
      }
      foreach ($items as $item) {
        if (!is_object($item) || !method_exists($item, 'get_product_id')) {
          throw new \RuntimeException('A legacy order returned malformed line items.');
        }
        $pid = (int) $item->get_product_id();
        if (isset($ticket_type_by_product[$pid])) {
          self::tag_order_for_showing($order, (int) $order_id, $showing_id);
          $matched[] = (int) $order_id;
          break;
        }
      }
    }

    if (get_post_meta($showing_id, self::LEGACY_SCAN_COMPLETE_KEY, true) !== '1') {
      update_post_meta($showing_id, self::LEGACY_SCAN_COMPLETE_KEY, '1');
    }
    if (get_post_meta($showing_id, self::LEGACY_SCAN_COMPLETE_KEY, true) !== '1') {
      throw new \RuntimeException('The legacy showing sales scan could not be marked complete.');
    }

    return $matched;
  }

  private static function assert_order_ids_readable($order_ids, string $context): void {
    global $wpdb;
    if ((function_exists('is_wp_error') && is_wp_error($order_ids))
      || !is_array($order_ids)
      || (isset($wpdb->last_error) && (string) $wpdb->last_error !== '')) {
      throw new \RuntimeException('Could not read ' . $context . ' order identities.');
    }
    foreach ($order_ids as $order_id) {
      if (!is_numeric($order_id) || (float) $order_id <= 0 || (float) $order_id !== (float) (int) $order_id) {
        throw new \RuntimeException('The ' . $context . ' order query returned an invalid identity.');
      }
    }
  }

  private static function legacy_scan_complete(int $showing_id): bool {
    return get_post_meta($showing_id, self::LEGACY_SCAN_COMPLETE_KEY, true) === '1';
  }

  private static function legacy_scan_window_start(int $showing_id): string {
    $showing_date = self::showing_date($showing_id);
    if ($showing_date !== '') {
      try {
        return (new \DateTimeImmutable($showing_date, wp_timezone()))->modify('-180 days')->format('Y-m-d');
      } catch (\Throwable $e) {
        return $showing_date;
      }
    }

    return wp_date('Y-m-d', strtotime('-180 days'), wp_timezone());
  }

  public static function mark_order_showings($order_id): bool {
    $order = wc_get_order($order_id);
    if (!$order) return true;

    $showing_ids = self::showing_ids_for_order((int) $order_id);
    if (!$showing_ids) return true;

    $all_saved = true;
    foreach ($showing_ids as $showing_id) {
      try {
        self::tag_order_for_showing($order, (int) $order_id, (int) $showing_id);
      } catch (\Throwable $e) {
        $all_saved = false;
        // Permit a future complete scan to rediscover this order even when
        // earlier historical markers were already certified for the showing.
        delete_post_meta((int) $showing_id, self::LEGACY_SCAN_COMPLETE_KEY);
        if (function_exists('error_log')) {
          error_log('[Roxy Suite Sales] Could not save showing marker for order ' . (int) $order_id . ' and showing ' . (int) $showing_id . '.');
        }
      }
    }
    return $all_saved;
  }

  /** Persist the discovery marker through WooCommerce's active order data store. */
  private static function tag_order_for_showing($order, int $order_id, int $showing_id): void {
    if (!is_object($order) || $order_id <= 0 || $showing_id <= 0
      || !method_exists($order, 'get_meta') || !method_exists($order, 'update_meta_data')
      || !method_exists($order, 'save')) {
      throw new \RuntimeException('A showing sales order marker cannot be written through WooCommerce.');
    }
    $key = '_roxy_contains_showing_' . $showing_id;
    if ((string) $order->get_meta($key, true) === '1') return;
    $order->update_meta_data($key, '1');
    $saved_id = $order->save();
    if ((int) $saved_id !== $order_id) {
      throw new \RuntimeException('A showing sales order marker could not be saved.');
    }
    $fresh = wc_get_order($order_id);
    if (!$fresh || !method_exists($fresh, 'get_meta') || (string) $fresh->get_meta($key, true) !== '1') {
      throw new \RuntimeException('A showing sales order marker could not be verified.');
    }
  }

  private static function showing_ids_for_order(int $order_id): array {
    $order = wc_get_order($order_id);
    if (!$order) return [];

    $showing_ids = [];
    // Keep discovery markers as well as current line-item mappings. A generic
    // Woo CRUD edit can change the product before its update hook runs; the
    // marker is the durable record of which projection must also be cleared.
    if (method_exists($order, 'get_meta_data')) {
      foreach ((array) $order->get_meta_data() as $meta) {
        if (!is_object($meta) || !method_exists($meta, 'get_data')) continue;
        $data = $meta->get_data();
        $key = is_array($data) ? (string) ($data['key'] ?? '') : '';
        if (preg_match('/^_roxy_contains_showing_([1-9][0-9]*)$/', $key, $matches)) {
          $showing_ids[(int) $matches[1]] = (int) $matches[1];
        }
      }
    }
    foreach ($order->get_items() as $item) {
      $product_id = (int) $item->get_product_id();
      if ($product_id <= 0) continue;
      $showing_id = (int) get_post_meta($product_id, ROXY_ST_META_SHOWING_ID, true);
      if ($showing_id > 0) {
        $showing_ids[$showing_id] = $showing_id;
      }
    }
    return array_values($showing_ids);
  }

  private static function product_map_for_showing(int $showing_id): array {
    $map = [];
    foreach (['adult','discount','matinee','live1','live2','subscriber'] as $type) {
      $pid = (int) get_post_meta($showing_id, '_roxy_pid_' . $type, true);
      if ($pid > 0) {
        $map[$type] = $pid;
      }
    }

    $legacy_raw = get_post_meta($showing_id, '_roxy_legacy_product_ids', true);
    if (is_array($legacy_raw)) {
      $legacy_raw = implode("\n", array_map('intval', $legacy_raw));
    }
    $legacy_ids = preg_split('/[\r\n,]+/', (string) $legacy_raw);
    $idx = 1;
    foreach ((array) $legacy_ids as $raw_id) {
      $pid = (int) trim((string) $raw_id);
      if ($pid > 0) {
        $map['legacy_' . $idx] = $pid;
        $idx++;
      }
    }

    return $map;
  }

  private static function ticket_type_label(int $showing_id, string $type): string {
    switch ($type) {
      case 'adult':
        return 'General';
      case 'discount':
        return 'Discount';
      case 'matinee':
        return 'Matinee';
      case 'live1':
        return (string) (get_post_meta($showing_id, '_roxy_live_label_1', true) ?: 'Live 1');
      case 'live2':
        return (string) (get_post_meta($showing_id, '_roxy_live_label_2', true) ?: 'Live 2');
      case 'subscriber':
        return 'Subscriber';
      default:
        if (strpos($type, 'legacy_') === 0) {
          return 'Legacy';
        }
        return ucfirst((string) $type);
    }
  }

  private static function showing_date(int $showing_id): string {
    $raw = (string) get_post_meta($showing_id, '_roxy_start', true);
    if ($raw === '') {
      return '';
    }

    try {
      return (new \DateTimeImmutable($raw, wp_timezone()))->format('Y-m-d');
    } catch (\Throwable $e) {
      return substr($raw, 0, 10);
    }
  }

  private static function order_date($order): string {
    if (!is_object($order) || !method_exists($order, 'get_date_created')) {
      return '';
    }

    $created = $order->get_date_created();
    if (!$created || !method_exists($created, 'setTimezone')) {
      return '';
    }

    try {
      return $created->setTimezone(wp_timezone())->date('Y-m-d');
    } catch (\Throwable $e) {
      return '';
    }
  }

  private static function empty_stats(): array {
    return [
      'sold_qty' => 0,
      'paid_qty' => 0,
      'subscriber_qty' => 0,
      'presale_qty' => 0,
      'day_of_qty' => 0,
      'gross_revenue' => 0.0,
      'refunded_revenue' => 0.0,
      'net_revenue' => 0.0,
      'order_count' => 0,
      'ticket_types' => [],
    ];
  }
}
