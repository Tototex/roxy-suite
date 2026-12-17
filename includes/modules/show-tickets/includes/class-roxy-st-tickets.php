<?php
namespace RoxyST;

if (!defined('ABSPATH')) exit;

class Tickets {
  const POST_TYPE = 'roxy_ticket';
  const META_TOKEN = '_roxy_ticket_token';
  const META_STATE = '_roxy_ticket_state';
  const META_ORDER_ID = '_roxy_ticket_order_id';
  const META_SHOWING_ID = '_roxy_ticket_showing_id';
  const META_PRODUCT_ID = '_roxy_ticket_product_id';
  const META_ORDER_ITEM_ID = '_roxy_ticket_order_item_id';
  const META_REFUNDED = '_roxy_ticket_refunded';
  const META_TICKET_TYPE = '_roxy_ticket_type';
  const META_CHECKED_IN = '_roxy_checked_in';
  const META_CHECKED_IN_AT = '_roxy_checked_in_at';
  const META_CHECKED_IN_BY = '_roxy_checked_in_by';
  const META_QR_URL = '_roxy_ticket_qr_url';
  private const QR_RATE_LIMIT_WINDOW = 60;
  private const QR_RATE_LIMIT_MAX = 60;
  private const DOOR_STATS_CACHE_TTL = 5;
  private static ?Issuance $issuance = null;
  private static array $email_qrs = [];
  private static array $admin_item_save_orders = [];
  private static array $deleted_ticket_order_items = [];
  /** Refund creation leases serialize persisted refund allocation with admission. */
  private static array $refund_creation_leases = [];
  private static bool $refund_lease_shutdown_registered = false;

  public static function init(): void {
    add_action('init', [__CLASS__, 'register_post_type']);
    add_action('woocommerce_checkout_order_processed', [__CLASS__, 'on_order_changed'], 30, 1);
    add_action('woocommerce_order_status_changed', [__CLASS__, 'on_order_changed'], 30, 1);
    add_action('woocommerce_create_refund', [__CLASS__, 'on_refund_creating'], 1, 2);
    add_action('woocommerce_refund_created', [__CLASS__, 'on_refund_created'], 30, 2);
    add_action('woocommerce_refund_created', [__CLASS__, 'release_refund_creation_lease'], 40, 2);
    add_action('woocommerce_refund_deleted', [__CLASS__, 'on_refund_deleted'], 30, 2);
    add_action('woocommerce_refund_deleted', [__CLASS__, 'release_deleted_refund_creation_lease'], 40, 2);
    add_action('woocommerce_before_save_order_items', [__CLASS__, 'before_order_items_saved'], 1, 2);
    add_action('woocommerce_saved_order_items', [__CLASS__, 'on_order_items_saved'], 30, 2);
    add_action('woocommerce_before_delete_order_item', [__CLASS__, 'before_order_item_deleted'], 1, 1);
    add_action('woocommerce_delete_order_item', [__CLASS__, 'on_order_item_deleted'], 30, 1);
    add_action('roxy_st_retry_order_tickets', [__CLASS__, 'on_order_changed'], 10, 3);

    add_action('admin_post_roxy_st_check_in_ticket', [__CLASS__, 'handle_check_in']);
    add_action('admin_post_roxy_st_uncheck_in_ticket', [__CLASS__, 'handle_uncheck_in']);
    add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_assets']);
    add_action('wp_ajax_roxy_st_door_validate', [__CLASS__, 'ajax_door_validate']);
    add_action('wp_ajax_roxy_st_door_checkin', [__CLASS__, 'ajax_door_checkin']);
    add_action('wp_ajax_roxy_st_door_stats', [__CLASS__, 'ajax_door_stats']);
    add_action('wp_ajax_roxy_st_member_admit', [__CLASS__, 'ajax_member_admit']);
    add_action('wp_ajax_roxy_st_member_walkup_undo', [__CLASS__, 'ajax_member_walkup_undo']);
    add_action('admin_post_roxy_st_manual_member_admit', [__CLASS__, 'handle_manual_member_admit']);
    add_action('admin_post_roxy_st_undo_member_walkup', [__CLASS__, 'handle_undo_member_walkup']);
    add_action('wp_ajax_roxy_st_qr', [__CLASS__, 'ajax_qr']);
    add_action('wp_ajax_nopriv_roxy_st_qr', [__CLASS__, 'ajax_qr']);

    add_action('woocommerce_thankyou', [__CLASS__, 'render_order_tickets'], 25, 1);
    add_action('woocommerce_view_order', [__CLASS__, 'render_order_tickets'], 25, 1);
    add_action('woocommerce_order_details_after_order_table', [__CLASS__, 'render_order_tickets_from_order'], 25, 1);
    add_action('woocommerce_email_after_order_table', [__CLASS__, 'render_order_tickets_in_email'], 25, 4);
    add_action('phpmailer_init', [__CLASS__, 'embed_ticket_qrs'], 5);
  }

  public static function register_post_type(): void {
    register_post_type(self::POST_TYPE, [
      'label' => 'Roxy Tickets',
      'public' => false,
      'show_ui' => false,
      'exclude_from_search' => true,
      'supports' => ['title'],
      'capability_type' => 'post',
      'map_meta_cap' => true,
    ]);
  }

  public static function enqueue_admin_assets(string $hook): void {
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    $tab  = isset($_GET['tab'])  ? sanitize_key(wp_unslash($_GET['tab']))  : '';
    if ($page === 'roxy-ticket-ops' && $tab === '') {
      $tab = 'door-mode';
    }

    $is_ticket_ops = ($page === 'roxy-ticket-ops');
    $is_door_mode = (($page === 'roxy-show-tickets' || $is_ticket_ops) && $tab === 'door-mode');
    $is_checkin   = (($page === 'roxy-show-tickets' || $is_ticket_ops) && ($tab === 'check-in' || $tab === 'manual-checkin'));

    // Pre-load jsQR on both scanner pages so it is ready before any user gesture fires
    if ($is_door_mode || $is_checkin) {
      wp_enqueue_script('jsqr', 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js', [], '1.4.0', true);
    }

    if (!$is_door_mode) {
      return;
    }

    $door_mode_css_ver = (string) @filemtime(ROXY_ST_PATH . 'assets/css/door-mode.css');
    $door_mode_js_ver  = (string) @filemtime(ROXY_ST_PATH . 'assets/js/door-mode.js');
    if ($door_mode_css_ver === '' || $door_mode_css_ver === '0') {
      $door_mode_css_ver = ROXY_ST_VER;
    }
    if ($door_mode_js_ver === '' || $door_mode_js_ver === '0') {
      $door_mode_js_ver = ROXY_ST_VER;
    }

    wp_enqueue_style('roxy-st-door-mode', ROXY_ST_URL . 'assets/css/door-mode.css', [], $door_mode_css_ver);
    wp_enqueue_script('roxy-st-door-mode', ROXY_ST_URL . 'assets/js/door-mode.js', ['jsqr'], $door_mode_js_ver, true);
    wp_localize_script('roxy-st-door-mode', 'RoxyDoorMode', [
      'ajaxUrl' => admin_url('admin-ajax.php'),
      'nonce' => wp_create_nonce('roxy_st_door_mode'),
      'checkInNonce' => wp_create_nonce('roxy_st_door_checkin'),
      'manualPage' => admin_url('admin.php?page=roxy-ticket-ops&tab=manual-checkin'),
      'doorPage'   => admin_url('admin.php?page=roxy-ticket-ops&tab=door-mode'),
      'allEventsLabel' => 'All Events',
      'noEventSelectedText' => 'Showing all events. Select a specific event to enable wrong-ticket protection and live attendance.',
      'nfcUnsupportedText' => 'NFC scanning is not supported on this device or browser. Use QR or manual lookup.',
    ]);
  }

  public static function on_order_changed(int $order_id, int $attempt = 0, array $removed_item_ids = []): void {
    self::sync_order_tickets($order_id, $attempt, $removed_item_ids);
  }

  /** Capture Woo's batched order-item editor so ticket reconciliation runs after all edits. */
  public static function before_order_items_saved(int $order_id, array $items = []): void {
    if ($order_id > 0) self::$admin_item_save_orders[$order_id] = true;
  }

  public static function on_order_items_saved(int $order_id, array $items = []): void {
    if ($order_id <= 0) return;
    $removed = [];
    foreach (self::$deleted_ticket_order_items as $item_id => $parent_order_id) {
      if ($parent_order_id === $order_id) {
        $removed[] = (int) $item_id;
        unset(self::$deleted_ticket_order_items[$item_id]);
      }
    }
    unset(self::$admin_item_save_orders[$order_id]);
    self::sync_order_tickets($order_id, 0, $removed);
  }

  /** Preserve the parent identity before Woo removes an order line. */
  public static function before_order_item_deleted(int $item_id): void {
    $item = self::get_order_item_for_ticket_sync($item_id);
    if (!$item || !method_exists($item, 'get_order_id')) return;
    $order_id = (int) $item->get_order_id();
    if ($order_id <= 0) return;
    $product_id = (int) $item->get_product_id();
    if ((int) get_post_meta($product_id, ROXY_ST_META_SHOWING_ID, true) <= 0
      && !self::normalize_ticket_ids($item->get_meta('_roxy_ticket_ids', true))) return;
    self::$deleted_ticket_order_items[$item_id] = $order_id;
  }

  public static function on_order_item_deleted(int $item_id): void {
    $order_id = (int) (self::$deleted_ticket_order_items[$item_id] ?? 0);
    if ($order_id <= 0 || isset(self::$admin_item_save_orders[$order_id])) return;
    unset(self::$deleted_ticket_order_items[$item_id]);
    self::sync_order_tickets($order_id, 0, [$item_id]);
  }

  private static function get_order_item_for_ticket_sync(int $item_id) {
    if ($item_id <= 0 || !class_exists('WC_Order_Factory')) return null;
    try { return \WC_Order_Factory::get_order_item($item_id); }
    catch (\Throwable $error) { return null; }
  }

  public static function on_refund_created(int $refund_id, array $args = []): void {
    $order_id = isset($args['order_id']) ? (int) $args['order_id'] : 0;
    if ($order_id <= 0) return;

    // Reconcile cumulative persisted refunds, not just this callback's delta.
    self::sync_order_tickets($order_id);
  }

  /** Acquire the same per-order lock as check-in before Woo persists a refund. */
  public static function on_refund_creating($refund, array $args = []): void {
    $order_id = isset($args['order_id']) ? (int) $args['order_id'] : 0;
    if ($order_id <= 0 || !is_object($refund)) throw new \RuntimeException('Refund order identity could not be verified');

    $lease = new Issuance($order_id);
    $lease->acquire_lease();
    self::$refund_creation_leases[$order_id][] = $lease;
    if (!self::$refund_lease_shutdown_registered) {
      self::$refund_lease_shutdown_registered = true;
      register_shutdown_function([__CLASS__, 'release_all_refund_creation_leases']);
    }
  }

  /** Release after the persisted refund has been reconciled by on_refund_created. */
  public static function release_refund_creation_lease(int $refund_id, array $args = []): void {
    $order_id = isset($args['order_id']) ? (int) $args['order_id'] : 0;
    self::release_one_refund_creation_lease($order_id);
  }

  /** Woo may delete a saved refund after a failed gateway attempt or exception. */
  public static function release_deleted_refund_creation_lease(int $refund_id, int $order_id): void {
    self::release_one_refund_creation_lease($order_id);
  }

  public static function release_all_refund_creation_leases(): void {
    foreach (array_keys(self::$refund_creation_leases) as $order_id) {
      while (!empty(self::$refund_creation_leases[$order_id])) self::release_one_refund_creation_lease((int) $order_id);
    }
  }

  private static function release_one_refund_creation_lease(int $order_id): void {
    if ($order_id <= 0 || empty(self::$refund_creation_leases[$order_id])) return;
    $lease = array_pop(self::$refund_creation_leases[$order_id]);
    if (!self::$refund_creation_leases[$order_id]) unset(self::$refund_creation_leases[$order_id]);
    if ($lease instanceof Issuance) $lease->release_lease();
  }

  public static function on_refund_deleted(int $refund_id, int $order_id): void {
    if ($order_id > 0) self::sync_order_tickets($order_id);
  }

  public static function sync_order_tickets(int $order_id, int $attempt = 0, array $removed_item_ids = []): bool {
    if ($order_id <= 0) return false;
    if (self::$issuance !== null) return false;
    $attempt = max(0, $attempt);
    try {
      $operation = new Issuance($order_id);
      $removed_item_ids = array_values(array_unique(array_filter(array_map('intval', $removed_item_ids), static fn(int $id): bool => $id > 0)));
      $operation->run(static function (Issuance $operation) use ($order_id, $removed_item_ids): void {
        self::$issuance = $operation;
        try {
          clean_post_cache($order_id);
          wp_cache_delete('order-items-'.$order_id, 'orders');
          self::sync_order_tickets_locked($order_id, $removed_item_ids);
        } finally { self::$issuance = null; }
      });
      self::invalidate_door_stats_cache_for_order($order_id);
      return true;
    } catch (\Throwable $e) {
      // Payment may already be complete: never retry charging, expose SQL/PII, or claim tickets saved.
      Log::error('Ticket issuance incomplete; reconciliation required', ['order_id'=>$order_id,'attempt'=>$attempt]);
      if ($attempt < 3) {
        $retry_args = [$order_id, $attempt + 1];
        if (!empty($removed_item_ids)) $retry_args[] = $removed_item_ids;
        if (!wp_next_scheduled('roxy_st_retry_order_tickets', $retry_args)) wp_schedule_single_event(time() + [60,300,900][$attempt], 'roxy_st_retry_order_tickets', $retry_args);
      }
      return false;
    }
  }

  private static function sync_order_tickets_locked(int $order_id, array $removed_item_ids = []): void {
    $order = wc_get_order($order_id);
    if (!$order) throw new \RuntimeException('WooCommerce order could not be loaded for ticket reconciliation');

    $order_status = (string) $order->get_status();
    $state_for_order = self::state_for_order_status($order_status);
    if((int)$order->get_meta('_roxy_seat_review',true)===1)$state_for_order='pending';

    foreach ($order->get_items() as $item_id => $item) {
      $product_id = (int) $item->get_product_id();
      if ($product_id <= 0) continue;

      $showing_id = (int) get_post_meta($product_id, ROXY_ST_META_SHOWING_ID, true);
      if ($showing_id <= 0) continue;

      $ticket_type = (string) get_post_meta($product_id, ROXY_ST_META_TICKET_TYPE, true);
      $qty = max(0, (int) $item->get_quantity());
      $item->read_meta_data(true);
      $existing = self::normalize_ticket_ids($item->get_meta('_roxy_ticket_ids', true));
      $owned = self::$issuance->tickets_for_item($order_id, (int)$item_id);
      foreach ($existing as $ticket_id) {
        wp_cache_delete($ticket_id, 'post_meta');
        if (self::is_ticket_record($ticket_id) && ((int)self::read_ticket_meta($ticket_id,self::META_ORDER_ID) !== $order_id || (int)self::read_ticket_meta($ticket_id,self::META_ORDER_ITEM_ID) !== (int)$item_id)) throw new \RuntimeException('Ticket issuance identity mismatch');
      }

      $keep = [];
      for ($i = 0; $i < $qty; $i++) {
        $ticket_id = isset($existing[$i]) ? (int) $existing[$i] : 0;
        $canonical = self::$issuance->ticket_for_sequence($order_id, (int)$item_id, $i + 1);
        if ($canonical > 0) $ticket_id = $canonical;
        if ($ticket_id > 0 && self::is_ticket_record($ticket_id)) {
          wp_cache_delete($ticket_id, 'post_meta');
          if ((int)self::read_ticket_meta($ticket_id,self::META_ORDER_ID) !== $order_id || (int)self::read_ticket_meta($ticket_id,self::META_ORDER_ITEM_ID) !== (int)$item_id) throw new \RuntimeException('Ticket issuance identity mismatch');
          self::update_ticket_record($ticket_id, $order, $item, $showing_id, $ticket_type, $state_for_order);
        } else {
          // Do not replace an unlinked legacy ticket when its sequence cannot be proven.
          foreach (array_diff($owned, $existing) as $unlinked) {
            if (self::read_ticket_meta($unlinked, '_roxy_ticket_sequence') === '') throw new \RuntimeException('Legacy ticket references require review');
          }
          $ticket_id = self::create_ticket_record($order, $item, $showing_id, $ticket_type, $state_for_order, $i + 1);
        }
        if ($ticket_id > 0) {
          self::write_ticket_meta($ticket_id, '_roxy_ticket_sequence', $i + 1);
          $keep[] = $ticket_id;
        }
      }

      foreach (array_diff($owned, $keep) as $extra_id) {
        self::set_ticket_state((int) $extra_id, self::invalid_state_for_order($order_status));
      }
      self::sync_item_refund_allocation($order, (int) $item_id, $keep, $state_for_order);

      if ($existing !== $keep) {
        self::$issuance->item_ids((int)$item_id, $keep);
        $item->update_meta_data('_roxy_ticket_ids', $keep);
      }
    }

    // A deleted line is no longer returned by the order CRUD reader, so its
    // issued tickets need an explicit, auditable invalidation by the captured
    // pre-delete item identity.
    foreach ($removed_item_ids as $removed_item_id) {
      foreach (self::$issuance->tickets_for_item($order_id, (int) $removed_item_id) as $ticket_id) {
        self::set_ticket_state((int) $ticket_id, self::invalid_state_for_order($order_status));
      }
    }
  }

  private static function write_ticket_meta(int $id, string $key, $value): void {
    if (self::$issuance !== null) self::$issuance->post_meta($id, $key, $value);
    else update_post_meta($id, $key, $value);
  }
  private static function read_ticket_meta(int $id, string $key) {
    return self::$issuance !== null ? self::$issuance->post_meta_value($id, $key) : get_post_meta($id, $key, true);
  }
  private static function is_ticket_record(int $id): bool {
    return self::$issuance !== null ? self::$issuance->is_ticket($id) : get_post_type($id) === self::POST_TYPE;
  }
  private static function remove_ticket_meta(int $id, string $key): void {
    if (self::$issuance !== null) self::$issuance->post_meta($id, $key, null, true);
    else delete_post_meta($id, $key);
  }
  private static function order_meta_value($order, string $key) {
    if (is_object($order) && method_exists($order, 'get_meta')) return $order->get_meta($key, true);
    return is_object($order) && method_exists($order, 'get_id') ? get_post_meta((int)$order->get_id(), $key, true) : '';
  }

  private static function create_ticket_record($order, $item, int $showing_id, string $ticket_type, string $state, int $sequence): int {
    $order_id = (int) $order->get_id();
    $product_id = (int) $item->get_product_id();
    $showing_title = get_the_title($showing_id);
    $ticket_label = self::ticket_label($showing_id, $ticket_type);
    $title = trim(sprintf('%s — %s — Order #%d — Ticket %d', $showing_title, $ticket_label, $order_id, $sequence));

    $ticket_id = self::$issuance->create($title);
    self::write_ticket_meta($ticket_id, self::META_TOKEN, self::generate_token());
    self::write_ticket_meta($ticket_id, self::META_QR_URL, self::qr_image_url((string) self::read_ticket_meta($ticket_id, self::META_TOKEN)));
    self::update_ticket_record((int) $ticket_id, $order, $item, $showing_id, $ticket_type, $state);
    return (int) $ticket_id;
  }

  private static function update_ticket_record(int $ticket_id, $order, $item, int $showing_id, string $ticket_type, string $state): void {
    $order_id = (int) $order->get_id();
    $product_id = (int) $item->get_product_id();
    $ticket_label = self::ticket_label($showing_id, $ticket_type);
    $token = (string) self::read_ticket_meta($ticket_id, self::META_TOKEN);
    if ($token === '') {
      $token = self::generate_token();
      self::write_ticket_meta($ticket_id, self::META_TOKEN, $token);
    }
    self::write_ticket_meta($ticket_id, self::META_QR_URL, self::qr_image_url($token));

    self::write_ticket_meta($ticket_id, self::META_ORDER_ID, $order_id);
    self::write_ticket_meta($ticket_id, self::META_SHOWING_ID, $showing_id);
    self::write_ticket_meta($ticket_id, self::META_PRODUCT_ID, $product_id);
    self::write_ticket_meta($ticket_id, self::META_ORDER_ITEM_ID, (int) $item->get_id());
    self::write_ticket_meta($ticket_id, self::META_TICKET_TYPE, $ticket_type);
    self::write_ticket_meta($ticket_id, '_roxy_ticket_order_number', $order->get_order_number());
    self::write_ticket_meta($ticket_id, '_roxy_ticket_ticket_label', $ticket_label);
    self::write_ticket_meta($ticket_id, '_roxy_ticket_showing_title', get_the_title($showing_id));
    self::write_ticket_meta($ticket_id, '_roxy_ticket_customer_name', trim($order->get_formatted_billing_full_name()));
    self::write_ticket_meta($ticket_id, '_roxy_ticket_customer_email', (string) $order->get_billing_email());

    $current_state = (string) self::read_ticket_meta($ticket_id, self::META_STATE);
    if ($current_state !== 'checked_in') {
      self::write_ticket_meta($ticket_id, self::META_STATE, $state);
    }
  }

  private static function sync_item_refund_allocation($order, int $item_id, array $ticket_ids, string $order_state): void {
    $allocated = self::refunded_ticket_ids($order, $item_id, $ticket_ids);
    foreach ($ticket_ids as $ticket_id) {
      if (isset($allocated[$ticket_id])) {
        self::write_ticket_meta($ticket_id, self::META_REFUNDED, '1');
        self::set_ticket_state($ticket_id, 'refunded');
      } else {
        self::remove_ticket_meta($ticket_id, self::META_REFUNDED);
        self::set_ticket_state($ticket_id, (int) self::read_ticket_meta($ticket_id, self::META_CHECKED_IN) === 1 ? 'checked_in' : $order_state);
      }
    }
  }

  private static function refunded_ticket_ids($order, int $item_id, array $ticket_ids): array {
    $raw_refund_qty = $order->get_qty_refunded_for_item($item_id);
    if ((!is_int($raw_refund_qty) && !is_float($raw_refund_qty) && !is_string($raw_refund_qty))
      || !is_numeric($raw_refund_qty) || !is_finite((float) $raw_refund_qty)) {
      throw new \RuntimeException('Ticket refund quantity could not be verified');
    }
    $refund_qty_value = abs((float) $raw_refund_qty);
    if (floor($refund_qty_value) !== $refund_qty_value) {
      throw new \RuntimeException('Ticket refund quantity must be a whole number');
    }
    $refund_qty = min(count($ticket_ids), (int) $refund_qty_value);
    $allocated = [];
    // Preserve previously allocated identities while the cumulative refund still exists.
    foreach ($ticket_ids as $ticket_id) {
      if ((int) self::read_ticket_meta($ticket_id, self::META_REFUNDED) === 1 && count($allocated) < $refund_qty) $allocated[$ticket_id] = true;
    }
    // Prefer unused tickets, but a refund of an already-used ticket must survive undo too.
    foreach ([false, true] as $checked) {
      foreach (array_reverse($ticket_ids) as $ticket_id) {
        if (count($allocated) >= $refund_qty) break;
        if (isset($allocated[$ticket_id])) continue;
        if (((int) self::read_ticket_meta($ticket_id, self::META_CHECKED_IN) === 1) !== $checked) continue;
        $allocated[$ticket_id] = true;
      }
    }
    return $allocated;
  }

  private static function tickets_for_order_item(int $order_id, int $item_id): array {
    $q = new \WP_Query([
      'post_type' => self::POST_TYPE,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'fields' => 'ids',
      'meta_query' => [
        ['key' => self::META_ORDER_ID, 'value' => $order_id],
        ['key' => self::META_ORDER_ITEM_ID, 'value' => $item_id],
      ],
      'orderby' => 'ID',
      'order' => 'ASC',
      'no_found_rows' => true,
    ]);
    return array_map('intval', $q->posts ?: []);
  }

  public static function count_checked_in_for_showing(int $showing_id): int {
    global $wpdb;
    $postmeta = $wpdb->postmeta;
    $posts = $wpdb->posts;
    return (int) $wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(1)
       FROM {$posts} p
       INNER JOIN {$postmeta} pm_showing
         ON pm_showing.post_id = p.ID
        AND pm_showing.meta_key = %s
        AND pm_showing.meta_value = %d
       INNER JOIN {$postmeta} pm_checked
         ON pm_checked.post_id = p.ID
        AND pm_checked.meta_key = %s
        AND pm_checked.meta_value = '1'
       WHERE p.post_type = %s
         AND p.post_status = 'publish'",
      self::META_SHOWING_ID,
      $showing_id,
      self::META_CHECKED_IN,
      self::POST_TYPE
    ));
  }

  public static function get_door_mode_showings(): array {
    $posts = get_posts([
      'post_type' => CPT::POST_TYPE,
      'post_status' => 'publish',
      'numberposts' => 40,
      'meta_key' => '_roxy_start',
      'meta_query' => [['key' => '_roxy_start', 'value' => wp_date('Y-m-d', time() - DAY_IN_SECONDS), 'compare' => '>=']],
      'orderby' => 'meta_value',
      'order' => 'ASC',
      'no_found_rows' => true,
    ]);

    $out = [];
    foreach ($posts as $post) {
      $showing_id = (int) $post->ID;
      if (get_post_meta($showing_id, '_roxy_pricing_profile', true) === 'free_event') continue;
      $start_timestamp = Eligibility::showing_start_timestamp($showing_id);
      $label = get_the_title($showing_id);
      if ($start_timestamp !== null) {
        $label .= ' — ' . wp_date('M j, Y g:ia', $start_timestamp);
      }
      $out[] = [
        'id' => $showing_id,
        'label' => $label,
      ];
    }
    return $out;
  }

  public static function get_default_door_mode_showing_id(): int {
    $posts = get_posts([
      'post_type' => CPT::POST_TYPE,
      'post_status' => 'publish',
      'numberposts' => 20,
      'meta_key' => '_roxy_start',
      'orderby' => 'meta_value',
      'order' => 'ASC',
      'meta_query' => [[
        'key' => '_roxy_start',
        'value' => wp_date('Y-m-d', time() - DAY_IN_SECONDS),
        'compare' => '>=',
      ]],
      'no_found_rows' => true,
    ]);

    if (!$posts) {
      return 0;
    }

    $now = current_time('timestamp', true);
    $best_id = 0;
    $best_distance = null;

    foreach ($posts as $post) {
      $showing_id = (int) $post->ID;
      if (get_post_meta($showing_id, '_roxy_pricing_profile', true) === 'free_event') continue;
      $start_raw = (string) get_post_meta($showing_id, '_roxy_start', true);
      if ($start_raw === '') {
        continue;
      }
      $start_ts = Eligibility::showing_start_timestamp($showing_id);
      if ($start_ts === null) continue;

      $delta = $start_ts - $now;
      if ($delta < -3600 || $delta > 4 * HOUR_IN_SECONDS) {
        continue;
      }

      $distance = abs($delta);
      if ($best_id === 0 || $best_distance === null || $distance < $best_distance) {
        $best_id = $showing_id;
        $best_distance = $distance;
      }
    }

    return $best_id;
  }

  private static function door_stats_payload(int $showing_id): array {
    $cache_key = self::door_stats_cache_key($showing_id);
    $cached = get_transient($cache_key);
    if (is_array($cached)) {
      return $cached;
    }

    $capacity = Capacity::capacity_limit_for_showing($showing_id);
    $sold = Sales::sold_qty_for_showing($showing_id);
    $member_walkups = self::member_walkup_count_for_showing($showing_id);
    $ticket_checked_in = self::count_checked_in_for_showing($showing_id);
    $checked_in = $ticket_checked_in + $member_walkups;
    $remaining = Capacity::remaining_seats_for_showing($showing_id);

    $payload = [
      'showing_id' => $showing_id,
      'showing_title' => get_the_title($showing_id),
      'capacity' => is_null($capacity) ? null : (int) $capacity,
      'sold' => (int) $sold,
      'checked_in' => (int) $checked_in,
      'remaining' => is_null($remaining) ? null : (int) $remaining,
      'not_checked_in' => max(0, (int) $sold - (int) $ticket_checked_in),
      'member_walkups' => (int) $member_walkups,
    ];
    set_transient($cache_key, $payload, self::DOOR_STATS_CACHE_TTL);
    return $payload;
  }

  public static function get_order_ticket_ids(int $order_id): array {
    $q = new \WP_Query([
      'post_type' => self::POST_TYPE,
      'post_status' => 'publish',
      'posts_per_page' => -1,
      'fields' => 'ids',
      'meta_key' => self::META_ORDER_ID,
      'meta_value' => $order_id,
      'orderby' => 'ID',
      'order' => 'ASC',
      'no_found_rows' => true,
    ]);
    return array_map('intval', $q->posts ?: []);
  }

  public static function get_checked_in_ticket_ids_for_order_item(int $order_id, int $item_id): array {
    $ticket_ids = self::tickets_for_order_item($order_id, $item_id);
    if (!$ticket_ids) {
      return [];
    }

    $out = [];
    foreach ($ticket_ids as $ticket_id) {
      if ((int) get_post_meta($ticket_id, self::META_CHECKED_IN, true) === 1) {
        $out[] = (int) $ticket_id;
      }
    }
    return $out;
  }

  private static function ticket_operation(int $ticket_id, callable $callback): bool {
    if ($ticket_id <= 0 || get_post_type($ticket_id) !== self::POST_TYPE || self::$issuance !== null) return false;
    $order_id = (int)get_post_meta($ticket_id, self::META_ORDER_ID, true);
    if ($order_id <= 0) return false;
    try {
      $result = (new Issuance($order_id))->run(static function (Issuance $operation) use ($ticket_id,$order_id,$callback): bool {
        self::$issuance = $operation;
        try {
          clean_post_cache($order_id);
          wp_cache_delete('order-items-'.$order_id, 'orders');
          if (!self::is_ticket_record($ticket_id) || (int)self::read_ticket_meta($ticket_id,self::META_ORDER_ID) !== $order_id) return false;
          return (bool)$callback();
        } finally { self::$issuance = null; }
      });
      if ($result) self::invalidate_door_stats_cache_for_ticket($ticket_id);
      return (bool)$result;
    } catch (\Throwable $e) {
      Log::error('Ticket admission change was not saved; staff must refresh and retry', ['ticket_id'=>$ticket_id,'order_id'=>$order_id]);
      // Never replay an admission later without a staff member present.
      return false;
    }
  }

  public static function check_in_ticket(int $ticket_id, int $user_id = 0, string $source = 'ticket'): bool {
    // Member source must use the coupled reservation/visit path, never a bare ticket write.
    if (!in_array($source,['ticket','will_call'],true)) return false;
    return self::ticket_operation($ticket_id, static function () use ($ticket_id,$user_id,$source): bool {
      return self::apply_admission($ticket_id,$user_id,$source);
    });
  }

  private static function apply_admission(int $ticket_id, int $user_id, string $source): bool {
      if (!self::$issuance || !self::can_check_in($ticket_id)) return false;
      self::write_ticket_meta($ticket_id, self::META_CHECKED_IN, '1');
      self::write_ticket_meta($ticket_id, self::META_CHECKED_IN_AT, current_time('mysql'));
      self::write_ticket_meta($ticket_id, self::META_CHECKED_IN_BY, $user_id > 0 ? $user_id : get_current_user_id());
      self::write_ticket_meta($ticket_id, '_roxy_checked_in_source', $source);
      self::write_ticket_meta($ticket_id, self::META_STATE, 'checked_in');
      return true;
  }

  public static function undo_check_in_ticket(int $ticket_id, string $expected_source = ''): bool {
    return self::ticket_operation($ticket_id, static function () use ($ticket_id,$expected_source): bool {
      return self::apply_undo($ticket_id,$expected_source);
    });
  }

  private static function apply_undo(int $ticket_id, string $expected_source): bool {
      if (!self::$issuance || (int)self::read_ticket_meta($ticket_id,self::META_CHECKED_IN) !== 1) return false;
      $order_id=(int)self::read_ticket_meta($ticket_id,self::META_ORDER_ID);
      $order=wc_get_order($order_id);
      if(!$order || (method_exists($order,'get_id') && (int)$order->get_id()!==$order_id))return false;
      if ($expected_source !== '' && self::read_ticket_meta($ticket_id,'_roxy_checked_in_source') !== $expected_source) return false;
      if(self::read_ticket_meta($ticket_id,'_roxy_checked_in_source')==='member') {
        $visit_id=(int)self::read_ticket_meta($ticket_id,'_roxy_member_visit_id');
        $sub_id=(int)self::read_ticket_meta($ticket_id,'_roxy_member_visit_subscription_id');
        // No guessing by name/time: historical unlinked arrivals require review.
        if($visit_id<=0 || $sub_id<=0 || self::read_ticket_meta($ticket_id,self::META_TICKET_TYPE)!=='subscriber')return false;
        $user_id=(int)$order->get_customer_id();
        $audit=self::$issuance->undo_member_visit($visit_id,$sub_id,(int)self::read_ticket_meta($ticket_id,self::META_SHOWING_ID),$user_id);
        $history=self::read_ticket_meta($ticket_id,'_roxy_member_visit_undo_history');
        if($history!=='' && !is_array($history))throw new \RuntimeException('Member undo history requires review');
        $history=is_array($history)?$history:[];$history[]=$audit;
        self::write_ticket_meta($ticket_id,'_roxy_member_visit_undo_history',$history);
        self::remove_ticket_meta($ticket_id,'_roxy_member_visit_id');
        self::remove_ticket_meta($ticket_id,'_roxy_member_visit_subscription_id');
      }
      foreach ([self::META_CHECKED_IN,self::META_CHECKED_IN_AT,self::META_CHECKED_IN_BY,'_roxy_checked_in_source'] as $key) self::remove_ticket_meta($ticket_id,$key);
      if ($order) {
        $item_id=(int)self::read_ticket_meta($ticket_id,self::META_ORDER_ITEM_ID);
        $ticket_ids=self::$issuance->tickets_for_item($order_id,$item_id);
        $allocated=self::refunded_ticket_ids($order,$item_id,$ticket_ids);
        if (isset($allocated[$ticket_id])) self::write_ticket_meta($ticket_id,self::META_REFUNDED,'1');
        else self::remove_ticket_meta($ticket_id,self::META_REFUNDED);
      }
      self::write_ticket_meta($ticket_id,self::META_STATE,(int)self::read_ticket_meta($ticket_id,self::META_REFUNDED) === 1 ? 'refunded' : ($order ? self::state_for_order_status((string)$order->get_status()) : 'cancelled'));
      return true;
  }

  /** Will Call group, optionally with its summary: commit every change or none. */
  public static function apply_will_call_group(array $ticket_ids, int $quantity, bool $allow_undo = false, ?array $summary = null, ?callable $validate = null, int $user_id = 0): array {
    if (self::$issuance !== null || $quantity<0) throw new \RuntimeException('Invalid group admission request.');
    $identities=[];
    foreach (array_unique(array_map('intval',$ticket_ids)) as $id) {
      $order_id=(int)get_post_meta($id,self::META_ORDER_ID,true);
      if ($id<=0 || get_post_type($id)!==self::POST_TYPE || $order_id<=0) throw new \RuntimeException('Ticket identity changed. Refresh the list.');
      $identities[$id]=$order_id;
    }
    $scope=$summary ? 'will_call:'.(int)$summary['context_id'].':'.hash('sha256',(string)$summary['customer_key']) : '';
    if (!$identities && !$summary) {
      if ($quantity===0) return [];
      throw new \RuntimeException('No eligible tickets.');
    }
    try {
      $checked=(new Issuance(array_values($identities),$scope))->run(static function(Issuance $operation)use($identities,$quantity,$allow_undo,$summary,$validate,$user_id):array {
        self::$issuance=$operation;
        try {
          foreach(array_unique($identities) as $order_id){clean_post_cache($order_id);wp_cache_delete('order-items-'.$order_id,'orders');}
          $checked=[];$available=[];
          foreach($identities as $id=>$order_id) {
            if (!self::is_ticket_record($id) || (int)self::read_ticket_meta($id,self::META_ORDER_ID)!==$order_id) throw new \RuntimeException('Ticket identity changed. Refresh the list.');
            if (!self::ticket_is_eligible($id)) continue;
            if ((int)self::read_ticket_meta($id,self::META_CHECKED_IN)===1) $checked[]=$id;
            else $available[]=$id;
          }
          if ($summary) {
            $stored=$operation->will_call_quantity((int)$summary['context_id'],(string)$summary['customer_key']);
            $current=$identities ? count($checked) : $stored;
            if ($identities && $stored > $current) throw new \RuntimeException('Saved historical attendance exceeds the current ticket records. Manager review is required; no attendance was changed.');
            if ($current!==(int)$summary['baseline_used']) throw new \RuntimeException('Another admission changed this customer. Refresh before retrying.');
            if (!$identities && $quantity<$stored && !$allow_undo) throw new \RuntimeException('Reducing admission requires explicit Undo confirmation.');
          }
          if ($validate) $validate(); // Read-only paid/customer validation, under the same locks.
          if ($identities && $quantity>count($checked)+count($available)) throw new \RuntimeException('Quantity exceeds eligible paid, unrefunded tickets. Refresh the list.');
          if ($quantity<count($checked)) {
            if (!$allow_undo) throw new \RuntimeException('Reducing admission requires explicit Undo confirmation.');
            $undoable=array_values(array_filter(array_reverse($checked),static fn($id)=>self::read_ticket_meta($id,'_roxy_checked_in_source')==='will_call'));
            $needed=count($checked)-$quantity;
            if (count($undoable)<$needed) throw new \RuntimeException('A QR or manual admission cannot be undone here. Use the ticket Undo Check-In control.');
            foreach(array_slice($undoable,0,$needed) as $id) {
              if(!self::apply_undo($id,'will_call')) throw new \RuntimeException('Admission could not be undone. Refresh the list.');
              $checked=array_values(array_diff($checked,[$id]));
            }
          } else {
            foreach($available as $id){if(count($checked)>=$quantity)break;if(!self::apply_admission($id,$user_id>0?$user_id:get_current_user_id(),'will_call'))throw new \RuntimeException('Ticket eligibility changed. Refresh the list.');$checked[]=$id;}
          }
          if ($summary) $operation->will_call_summary((int)$summary['context_id'],(string)$summary['customer_key'],$quantity);
          return $checked;
        } finally {self::$issuance=null;}
      });
      foreach(array_keys($identities) as $id)self::invalidate_door_stats_cache_for_ticket($id);
      return $checked;
    } catch (\Throwable $e) {
      Log::error('Group admission was not saved; staff must refresh and retry', ['ticket_count'=>count($identities)]);
      throw new \RuntimeException('Group admission was not saved. '.$e->getMessage(),0,$e);
    }
  }

  public static function set_order_item_check_in_qty(int $order_id, int $item_id, int $target_qty, int $user_id = 0): array {
    $target_qty = max(0, $target_qty);
    $ticket_ids = self::tickets_for_order_item($order_id, $item_id);
    if (!$ticket_ids) {
      return ['changed' => 0, 'checked_in' => 0, 'undone' => 0, 'current' => 0];
    }
    $before = array_values(array_filter($ticket_ids, static fn($id) => (int)get_post_meta($id,self::META_CHECKED_IN,true)===1));
    try {
      $after = self::apply_will_call_group($ticket_ids,$target_qty,true,null,null,$user_id);
    } catch (\Throwable $e) {
      $current = count(array_filter($ticket_ids, static fn($id) => (int)get_post_meta($id,self::META_CHECKED_IN,true)===1));
      return ['changed'=>0,'checked_in'=>0,'undone'=>0,'current'=>$current,'error'=>$e->getMessage()];
    }
    $checked = array_values(array_diff($after,$before));
    $undone = array_values(array_diff($before,$after));
    return ['changed'=>count($checked)+count($undone),'checked_in'=>count($checked),'undone'=>count($undone),'current'=>count($after)];
  }

  public static function render_order_tickets(int $order_id): void {
    if ($order_id <= 0) return;
    $order = wc_get_order($order_id);
    if (!$order) return;
    self::render_order_tickets_html($order);
  }

  public static function render_order_tickets_from_order($order): void {
    if (!$order || !is_a($order, 'WC_Order')) return;
    self::render_order_tickets_html($order);
  }

  public static function render_order_tickets_in_email($order, bool $sent_to_admin = false, bool $plain_text = false, $email = null): void {
    if ($sent_to_admin || $plain_text || !$order || !is_a($order, 'WC_Order')) return;
    self::render_order_tickets_html($order, true);
  }

  private static function render_order_tickets_html($order, bool $is_email = false): void {
    if (!$order) return;
    static $rendered = [];
    $order_id = (int) $order->get_id();
    $context = ($is_email ? 'email:' : 'page:') . $order_id;
    if (isset($rendered[$context])) return;
    $rendered[$context] = true;
    if((int)self::order_meta_value($order,'_roxy_seat_review')===1) {
      echo '<section class="woocommerce-order-details roxy-st-tickets"><h2>Your Tickets</h2><p>Your order requires a seat availability review. Please contact the theater. Payment records are preserved; no automatic refund was made. Tickets are not valid for admission until this is resolved.</p></section>';
      return;
    }

    $ticket_ids = self::get_order_ticket_ids($order_id);
    if (!$ticket_ids) {
      foreach ($order->get_items() as $item) {
        if ((int)get_post_meta((int)$item->get_product_id(), ROXY_ST_META_SHOWING_ID, true) <= 0) continue;
        $message = in_array($order->get_status(), ['processing','completed'], true)
          ? 'Your tickets are being prepared. Please check My Account → My Orders → View Order again shortly. Contact the theater if they do not appear.'
          : 'Your tickets will appear here once your order is confirmed.';
        echo '<section class="woocommerce-order-details roxy-st-tickets"><h2>Your Tickets</h2><p>'.esc_html($message).'</p></section>';
        break;
      }
      return;
    }

    echo '<section class="woocommerce-order-details roxy-st-tickets" style="margin-top:24px">';
    echo '<h2 class="woocommerce-order-details__title">Your Tickets</h2>';
    echo '<p style="margin:0 0 14px;opacity:.85">You can access these QR tickets again anytime in <strong>My Account → My Orders → View Order</strong>' . ($is_email ? ', and in this email.' : ', and in your email.') . '</p>';
    echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px">';
    foreach ($ticket_ids as $ticket_id) {
      $token = (string) get_post_meta($ticket_id, self::META_TOKEN, true);
      $showing_title = (string) get_post_meta($ticket_id, '_roxy_ticket_showing_title', true);
      $showing_id = (int) get_post_meta($ticket_id, self::META_SHOWING_ID, true);
      $showing_start = $showing_id > 0 ? (string) get_post_meta($showing_id, '_roxy_start', true) : '';
      $showing_when = self::ticket_showing_when_label($showing_start);
      $ticket_label = (string) get_post_meta($ticket_id, '_roxy_ticket_ticket_label', true);
      $customer_name = (string) get_post_meta($ticket_id, '_roxy_ticket_customer_name', true);
      if ($customer_name === '') {
        $customer_name = trim((string) $order->get_formatted_billing_full_name());
      }
      $state = (string) get_post_meta($ticket_id, self::META_STATE, true);
      $checked_in = (int) get_post_meta($ticket_id, self::META_CHECKED_IN, true) === 1;
      $qr_url = self::qr_image_url($token);
      $src = esc_url($qr_url);
      if ($is_email) {
        self::$email_qrs[$qr_url] = $token;
      } else {
        $png = self::ticket_png($token);
        if ($png !== '') $src = 'data:image/png;base64,' . base64_encode($png);
      }

      echo '<div style="border:1px solid #ddd;border-radius:12px;padding:16px;text-align:center">';
      echo '<div style="font-weight:800;font-size:18px;line-height:1.25;margin-bottom:4px">' . esc_html($showing_title) . '</div>';
      if ($showing_when !== '') {
        echo '<div style="font-weight:700;opacity:.9;margin-bottom:6px">' . esc_html($showing_when) . '</div>';
      }
      echo '<div style="opacity:.8;margin-bottom:12px">' . esc_html($ticket_label) . '</div>';
      echo '<img src="' . $src . '" alt="Ticket QR" style="width:200px;height:200px;max-width:100%;margin:0 auto 10px;display:block" />';
      echo '<div style="font-size:16px;font-weight:800;margin-bottom:4px">' . esc_html($customer_name !== '' ? $customer_name : 'Guest') . '</div>';
      echo '<div style="font-size:13px;opacity:.85;margin-bottom:8px">Order #' . esc_html((string) $order_id) . '</div>';
      echo '<div style="font-size:12px;word-break:break-all;opacity:.8;margin-bottom:8px">' . esc_html($token) . '</div>';
      echo '<div style="font-weight:700;color:' . esc_attr(self::state_color($state, $checked_in)) . '">' . esc_html(self::state_label($state, $checked_in)) . '</div>';
      echo '</div>';
    }
    echo '</div></section>';
  }

  private static function ticket_showing_when_label(string $start): string {
    $timestamp = Eligibility::local_datetime_timestamp(trim($start));
    if ($timestamp === null) return '';
    return wp_date('l, F j, Y \\a\\t g:i A', $timestamp);
  }

  public static function render_door_mode_page(bool $wrap = true): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_die('You do not have permission to access this page.');
    }

    $manual_token = isset($_GET['ticket_token']) ? sanitize_text_field(wp_unslash($_GET['ticket_token'])) : '';
    $selected_showing_id = isset($_GET['door_showing_id']) ? max(0, (int) $_GET['door_showing_id']) : self::get_default_door_mode_showing_id();
    $ticket = $manual_token !== '' ? self::get_ticket_by_token($manual_token) : null;
    $door_showings = self::get_door_mode_showings();

    if ($wrap) echo '<div class="wrap roxy-door-wrap">';
    echo '<div class="roxy-door-shell">';
    echo '<div class="roxy-door-header">';
    echo '<div>';
    echo '<h1>Roxy Door Mode</h1>';
    echo '<p>Camera-first scanning for phones and tablets. Scan a ticket, review the result, then tap Admit.</p>';
    echo '</div>';
    echo '<div class="roxy-door-links">';
    echo '<a href="' . esc_url(admin_url('admin.php?page=roxy-ticket-ops&tab=manual-checkin')) . '" class="button">Manual Check-In</a>';
    echo '<a href="' . esc_url(admin_url('admin.php?page=roxy-ticket-ops&tab=door-mode')) . '" class="button">Reset</a>';
    echo '</div>';
    echo '</div>';

    echo '<div class="roxy-door-grid">';
    echo '<section class="roxy-door-camera-card">';
    echo '<div class="roxy-door-camera-head">';
    echo '<h2>Scan Ticket</h2>';
    echo '<div class="roxy-door-camera-actions">';
    echo '<button type="button" class="button button-primary" id="roxy-door-start">Start Camera</button>';
    echo '<button type="button" class="button" id="roxy-door-torch" hidden aria-pressed="false">🔦 Light</button>';
    echo '</div>';
    echo '</div>';
    echo '<div class="roxy-door-video-wrap">';
    echo '<video id="roxy-door-video" playsinline muted></video>';
    echo '<div class="roxy-door-scan-box" aria-hidden="true"></div>';
    echo '<div class="roxy-door-overlay-text" id="roxy-door-overlay-text">Present ticket QR code</div>';
    echo '</div>';
    echo '<div class="roxy-door-camera-note" id="roxy-door-camera-note">Tap Start Camera, allow camera access, and aim at the customer&#8217;s QR ticket.</div>';
    echo '<div class="roxy-door-controls-row">';
    echo '<label class="roxy-door-toggle"><input type="checkbox" id="roxy-door-auto-resume" checked> <span>Auto Admit</span></label>';
    echo '<label class="roxy-door-lock"><span>Event Lock</span><select id="roxy-door-showing-lock">';
    echo '<option value="0"' . selected($selected_showing_id, 0, false) . '>All Events</option>';
    foreach ($door_showings as $door_showing) {
      echo '<option value="' . esc_attr((string) $door_showing['id']) . '"' . selected($selected_showing_id, (int) $door_showing['id'], false) . '>' . esc_html((string) $door_showing['label']) . '</option>';
    }
    echo '</select></label>';
    echo '</div>';
    echo '<div class="roxy-door-attendance-card" id="roxy-door-attendance"><div class="roxy-door-attendance-empty">Select an event lock to show live attendance here.</div></div>';
    echo '</section>';

    echo '<aside class="roxy-door-recent-card">';
    echo '<div class="roxy-door-camera-head">';
    echo '<h2>Recent Scans</h2>';
    echo '<div class="roxy-door-recent-help">Last 8 on this device</div>';
    echo '</div>';
    echo '<div class="roxy-door-recent-list" id="roxy-door-recent-list">';
    echo '<div class="roxy-door-recent-empty">No scans yet. Recent admissions and scan issues will appear here.</div>';
    echo '</div>';
    echo '</aside>';

    echo '<div class="roxy-door-flash" id="roxy-door-flash" aria-hidden="true"></div>';
    echo '<div class="roxy-door-modal" id="roxy-door-modal" aria-hidden="true">';
    echo '<div class="roxy-door-modal-backdrop roxy-door-rescan"></div>';
    echo '<div class="roxy-door-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="roxy-door-modal-title">';
    echo '<div id="roxy-door-result" data-manual-token="' . esc_attr($manual_token) . '">';
    if ($manual_token !== '') {
      if ($ticket instanceof \WP_Post) {
        self::render_door_mode_result_markup(self::door_ticket_payload($ticket));
      } else {
        self::render_door_mode_not_found_markup($manual_token);
      }
    } else {
      echo '<div class="roxy-door-state roxy-door-state-idle">';
      echo '<div class="roxy-door-kicker">Ready</div>';
      echo '<div class="roxy-door-title" id="roxy-door-modal-title">Waiting for next ticket</div>';
      echo '<p>Use the camera for normal flow. Manual lookup and Roxy Check-In stay available for edge cases.</p>';
      echo '</div>';
    }
    echo '</div>';
    echo '</div>';
    echo '</div>';
    echo '</div>';
    echo '</div>';
  }

  private static function render_door_mode_result(\WP_Post $ticket): void {
    self::render_door_mode_result_markup(self::door_ticket_payload($ticket));
  }

  private static function render_door_mode_not_found(string $token = ''): void {
    self::render_door_mode_not_found_markup($token);
  }

  private static function door_ticket_payload(\WP_Post $ticket): array {
    $ticket_id = (int) $ticket->ID;
    $token = (string) get_post_meta($ticket_id, self::META_TOKEN, true);
    $showing_title = (string) get_post_meta($ticket_id, '_roxy_ticket_showing_title', true);
    $ticket_label = (string) get_post_meta($ticket_id, '_roxy_ticket_ticket_label', true);
    $customer_name = (string) get_post_meta($ticket_id, '_roxy_ticket_customer_name', true);
    $customer_email = (string) get_post_meta($ticket_id, '_roxy_ticket_customer_email', true);
    $order_number = (string) get_post_meta($ticket_id, '_roxy_ticket_order_number', true);
    $state = (string) get_post_meta($ticket_id, self::META_STATE, true);
    $checked_in = (int) get_post_meta($ticket_id, self::META_CHECKED_IN, true) === 1;
    $checked_in_at = (string) get_post_meta($ticket_id, self::META_CHECKED_IN_AT, true);

    $status = 'valid';
    $headline = 'Valid Ticket';
    $subline = 'Review details, then tap Admit, or enable auto admit for the fastest entry flow.';
    if ($checked_in || $state === 'checked_in') {
      $status = 'used';
      $headline = 'Already Checked In';
      $subline = 'This ticket was already admitted.';
    } elseif (!self::can_check_in($ticket_id)) {
      $status = 'invalid';
      $headline = 'Invalid Ticket';
      $subline = 'This ticket cannot be admitted from Door Mode.';
    }

    return [
      'found' => true,
      'status' => $status,
      'showing_id' => (int) get_post_meta($ticket_id, self::META_SHOWING_ID, true),
      'headline' => $headline,
      'subline' => $subline,
      'ticket_id' => $ticket_id,
      'token' => $token,
      'showing_title' => $showing_title,
      'ticket_label' => $ticket_label,
      'customer_name' => $customer_name ?: 'Unknown',
      'customer_email' => $customer_email,
      'order_number' => $order_number !== '' ? $order_number : (string) get_post_meta($ticket_id, self::META_ORDER_ID, true),
      'checked_in' => $checked_in,
      'checked_in_at' => $checked_in_at,
      'can_check_in' => self::can_check_in($ticket_id),
      'can_undo' => $checked_in,
    ];
  }

  private static function render_door_mode_result_markup(array $payload): void {
    $status = isset($payload['status']) ? (string) $payload['status'] : 'idle';
    echo '<div class="roxy-door-state roxy-door-state-' . esc_attr($status) . '">';
    echo '<div class="roxy-door-kicker">' . esc_html($status === 'valid' ? 'Ready to Admit' : ($status === 'used' ? 'Already Used' : 'Review')) . '</div>';
    echo '<div class="roxy-door-title" id="roxy-door-modal-title">' . esc_html((string) ($payload['headline'] ?? 'Ticket')) . '</div>';
    echo '<p>' . esc_html((string) ($payload['subline'] ?? '')) . '</p>';
    echo '<dl class="roxy-door-details">';
    echo '<div><dt>Guest</dt><dd>' . esc_html((string) ($payload['customer_name'] ?? 'Unknown')) . '</dd></div>';
    echo '<div><dt>Event</dt><dd>' . esc_html((string) ($payload['showing_title'] ?? '')) . '</dd></div>';
    echo '<div><dt>Ticket</dt><dd>' . esc_html((string) ($payload['ticket_label'] ?? '')) . '</dd></div>';
    echo '<div><dt>Order</dt><dd>#' . esc_html((string) ($payload['order_number'] ?? '')) . '</dd></div>';
    echo '</dl>';
    if (!empty($payload['customer_email'])) {
      echo '<div class="roxy-door-meta"><strong>Email:</strong> ' . esc_html((string) $payload['customer_email']) . '</div>';
    }
    if (!empty($payload['checked_in_at'])) {
      echo '<div class="roxy-door-meta"><strong>Checked in:</strong> ' . esc_html(date_i18n('M j, Y g:ia', strtotime((string) $payload['checked_in_at']))) . '</div>';
    }
    if (!empty($payload['token'])) {
      echo '<div class="roxy-door-token">' . esc_html((string) $payload['token']) . '</div>';
    }
    echo '<div class="roxy-door-result-actions">';
    if (!empty($payload['can_check_in'])) {
      echo '<button type="button" class="button button-primary roxy-door-admit" data-ticket-id="' . esc_attr((string) $payload['ticket_id']) . '">Admit / Check In</button>';
    } elseif (!empty($payload['can_undo'])) {
      echo '<button type="button" class="button roxy-door-undo" data-ticket-id="' . esc_attr((string) $payload['ticket_id']) . '" data-undo="1">Undo Check-In</button>';
    }
    echo '<button type="button" class="button roxy-door-rescan">Rescan</button>';
    echo '<a href="' . esc_url(add_query_arg(['page' => 'roxy-ticket-ops', 'tab' => 'manual-checkin', 's' => (string) ($payload['token'] ?? '')], admin_url('admin.php'))) . '" class="button">Manual Check-In</a>';
    echo '</div>';
    echo '</div>';
  }

  private static function render_door_mode_not_found_markup(string $token = ''): void {
    echo '<div class="roxy-door-state roxy-door-state-invalid">';
    echo '<div class="roxy-door-kicker">Not Found</div>';
    echo '<div class="roxy-door-title">Invalid Ticket</div>';
    echo '<p>That code was not found. Try again or open Roxy Check-In for manual lookup.</p>';
    if ($token !== '') {
      echo '<div class="roxy-door-token">' . esc_html($token) . '</div>';
    }
    echo '<div class="roxy-door-result-actions">';
    echo '<button type="button" class="button button-primary roxy-door-rescan">Try Again</button>';
    echo '<a href="' . esc_url(add_query_arg(['page' => 'roxy-ticket-ops', 'tab' => 'manual-checkin', 's' => $token], admin_url('admin.php'))) . '" class="button">Open in Roxy Check-In</a>';
    echo '</div>';
    echo '</div>';
  }

  public static function render_checkin_page(bool $wrap = true): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_die('You do not have permission to access this page.');
    }

    $token = isset($_GET['ticket_token']) ? sanitize_text_field(wp_unslash($_GET['ticket_token'])) : '';
    $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    $member_search = isset($_GET['member_s']) ? sanitize_text_field(wp_unslash($_GET['member_s'])) : '';
    $selected_showing_id = isset($_GET['door_showing_id']) ? max(0, (int) $_GET['door_showing_id']) : self::get_default_door_mode_showing_id();
    $results = [];
    if ($token !== '') {
      $ticket = self::get_ticket_by_token($token);
      if ($ticket) $results[] = $ticket;
    } elseif ($search !== '') {
      $results = self::search_tickets($search);
    }
    $member_results = [];
    $member_search_failed = false;
    if (class_exists('\Roxy_Sub_Check') && method_exists('\Roxy_Sub_Check', 'search_members') && $member_search !== '') {
      try {
        $member_results = \Roxy_Sub_Check::search_members($member_search);
      } catch (\Throwable $error) {
        $member_search_failed = true;
        error_log('[Roxy Member Search] Subscription lookup failed (' . get_class($error) . ').');
      }
    }
    $door_showings = self::get_door_mode_showings();

    if ($wrap) echo '<div class="wrap"><h1>Roxy Check-In</h1>';
    echo '<p>Scan or paste a ticket token, or search by order #, name, or email.</p>';
    echo '<div style="max-width:900px;background:#111;color:#fff;border-radius:14px;padding:16px;margin:16px 0">';
    echo '<form id="roxy-ticket-search-form" method="get" action="" style="display:grid;gap:12px;grid-template-columns:1fr auto;align-items:end">';
    echo '<input type="hidden" name="page" value="roxy-ticket-ops">';
    echo '<input type="hidden" name="tab" value="manual-checkin">';
    echo '<label for="roxy-ticket-search" style="font-weight:700">Ticket Search</label>';
    echo '<input id="roxy-ticket-search" type="text" name="s" value="' . esc_attr($search ?: $token) . '" placeholder="Token, order #, name, or email" style="width:100%;max-width:520px;padding:12px;border-radius:10px;border:1px solid #444;background:#222;color:#fff">';
    echo '<button type="submit" class="button button-primary" style="height:46px">Search</button>';
    echo '</form>';
    echo '<div id="roxy-st-scanner-wrap" style="margin-top:14px">';
    echo '<button type="button" id="roxy-st-start-scan" class="button button-primary">Start Camera Scan</button> ';
    echo '<span id="roxy-st-scan-status" style="margin-left:8px;opacity:.85">Manual search always works if camera scan is unavailable.</span>';
    echo '<video id="roxy-st-scan-video" autoplay playsinline muted style="display:none;width:100%;max-width:520px;margin-top:12px;border-radius:12px;background:#000"></video>';
    echo '</div></div>';

    if (isset($_GET['member_notice'])) {
      if ($_GET['member_notice'] === 'admitted') {
        echo '<div class="notice notice-success"><p>Subscriber admitted and logged.</p></div>';
        $visit_id = isset($_GET['walkup_visit_id']) ? absint($_GET['walkup_visit_id']) : 0;
        $sub_id = isset($_GET['walkup_subscription_id']) ? absint($_GET['walkup_subscription_id']) : 0;
        $showing_id = isset($_GET['door_showing_id']) ? absint($_GET['door_showing_id']) : 0;
        if ($visit_id && $sub_id && $showing_id) self::render_walkup_undo_form($visit_id,$sub_id,$showing_id);
      } elseif ($_GET['member_notice'] === 'undo') {
        echo '<div class="notice notice-success"><p>One walk-up arrival was undone.</p></div>';
        $visit_id = isset($_GET['walkup_visit_id']) ? absint($_GET['walkup_visit_id']) : 0;
        $sub_id = isset($_GET['walkup_subscription_id']) ? absint($_GET['walkup_subscription_id']) : 0;
        $showing_id = isset($_GET['door_showing_id']) ? absint($_GET['door_showing_id']) : 0;
        if ($visit_id && $sub_id && $showing_id) self::render_walkup_undo_form($visit_id,$sub_id,$showing_id);
      } elseif ($_GET['member_notice'] === 'error') {
        $message = isset($_GET['member_error']) ? sanitize_text_field(wp_unslash($_GET['member_error'])) : 'Unable to admit subscriber.';
        echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
      }
    }

    echo '<div style="max-width:900px;background:#fff;border:1px solid #dcdcde;border-radius:14px;padding:16px;margin:16px 0">';
    echo '<h2 style="margin-top:0">Manual Member Admit</h2>';
    echo '<p>Choose the total number arrived for this member and showing, not an additional quantity. Repeating the same total does not admit anyone again; increase it when more people arrive.</p>';
    echo '<p>Use this when an NFC card is missing or the scanner is not cooperating. Manual admit requires a selected showing.</p>';
    echo '<form method="get" action="" style="display:grid;gap:12px;grid-template-columns:1fr 1fr auto;align-items:end">';
    echo '<input type="hidden" name="page" value="roxy-ticket-ops">';
    echo '<input type="hidden" name="tab" value="manual-checkin">';
    echo '<label><strong>Showing</strong><br><select name="door_showing_id" style="width:100%">';
    echo '<option value="0"' . selected($selected_showing_id, 0, false) . '>Select a showing</option>';
    foreach ($door_showings as $door_showing) {
      echo '<option value="' . esc_attr((string) $door_showing['id']) . '"' . selected($selected_showing_id, (int) $door_showing['id'], false) . '>' . esc_html((string) $door_showing['label']) . '</option>';
    }
    echo '</select></label>';
    echo '<label><strong>Member search</strong><br><input type="text" name="member_s" value="' . esc_attr($member_search) . '" placeholder="Name, email, or subscription #" style="width:100%"></label>';
    echo '<button type="submit" class="button button-primary" style="height:32px">Search Members</button>';
    echo '</form>';

    if ($member_search !== '') {
      if ($member_search_failed) {
        echo '<div class="notice notice-error"><p>Member search is temporarily unavailable. Check the subscription directly before admitting anyone.</p></div>';
      } elseif (!$member_results) {
        echo '<p style="margin-bottom:0">No active subscribers found.</p>';
      } else {
        echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-top:14px">';
        foreach ($member_results as $member) {
          $sub_id = (int) ($member['subscription_id'] ?? 0);
          $max_qty = max(1, (int) ($member['membership_qty'] ?? 1));
          echo '<div style="border:1px solid #dcdcde;border-radius:12px;padding:12px;background:#f6f7f7">';
          echo '<div style="display:flex;gap:12px;align-items:center">';
          if (!empty($member['photo_url'])) {
            echo '<img src="' . esc_url((string) $member['photo_url']) . '" alt="" style="width:56px;height:56px;border-radius:10px;object-fit:cover">';
          } else {
            echo '<div style="width:56px;height:56px;border-radius:10px;border:1px dashed #999;display:flex;align-items:center;justify-content:center;font-size:11px;color:#666">No photo</div>';
          }
          echo '<div><strong>' . esc_html((string) ($member['member_name'] ?? 'Subscriber')) . '</strong><br>';
          echo '<span style="color:#646970">' . esc_html((string) ($member['customer_email'] ?? '')) . '</span><br>';
          echo '<span style="color:#646970">Sub #' . esc_html((string) $sub_id) . ' | Qty ' . esc_html((string) $max_qty) . '</span></div>';
          echo '</div>';
          echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:flex;gap:8px;align-items:end;margin-top:12px">';
          echo '<input type="hidden" name="action" value="roxy_st_manual_member_admit">';
          echo '<input type="hidden" name="subscription_id" value="' . esc_attr((string) $sub_id) . '">';
          echo '<input type="hidden" name="showing_id" value="' . esc_attr((string) $selected_showing_id) . '">';
          echo '<input type="hidden" name="member_s" value="' . esc_attr($member_search) . '">';
          wp_nonce_field('roxy_st_manual_member_admit_' . $sub_id);
          echo '<label><strong>Qty</strong><br><input type="number" name="quantity" min="1" max="' . esc_attr((string) $max_qty) . '" value="1" style="width:70px"></label>';
          echo '<button type="submit" class="button button-primary"' . disabled($selected_showing_id <= 0, true, false) . '>Admit</button>';
          echo '</form>';
          if ($selected_showing_id <= 0) {
            echo '<p style="color:#b32d2e;margin-bottom:0">Select a showing before admitting.</p>';
          }
          echo '</div>';
        }
        echo '</div>';
      }
    }
    echo '</div>';

    if ($results) {
      echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px">';
      foreach ($results as $ticket) {
        self::render_ticket_result_card($ticket);
      }
      echo '</div>';
    } elseif ($token !== '' || $search !== '') {
      echo '<div class="notice notice-warning"><p>No matching tickets found.</p></div>';
    }

    if ($wrap) echo '</div>';
    ?>
<script>
(function(){
  const startBtn = document.getElementById('roxy-st-start-scan');
  const statusEl = document.getElementById('roxy-st-scan-status');
  const video = document.getElementById('roxy-st-scan-video');
  let stream = null, detector = null, jsQRLib = null, timer = null;
  const canvas = document.createElement('canvas');
  const ctx = canvas.getContext('2d', {willReadFrequently: true});

  function stopScan() {
    if (timer) { clearInterval(timer); timer = null; }
    if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; }
    video.style.display = 'none';
    startBtn.textContent = 'Start Camera Scan';
  }

  function loadJsQR() {
    if (typeof jsQR !== 'undefined') { jsQRLib = jsQR; return Promise.resolve(true); }
    return new Promise((resolve) => {
      const script = document.createElement('script');
      script.src = 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js';
      script.onload = () => { jsQRLib = window.jsQR || null; resolve(!!jsQRLib); };
      script.onerror = () => resolve(false);
      document.head.appendChild(script);
    });
  }

  async function tick() {
    if (!video || video.readyState < 2 || !video.videoWidth) return;
    try {
      let rawValue = null;
      if (detector) {
        const codes = await detector.detect(video);
        if (codes && codes.length) rawValue = codes[0].rawValue || '';
      } else if (jsQRLib) {
        const scale = Math.min(1, 640 / video.videoWidth);
        const sw = Math.round(video.videoWidth * scale);
        const sh = Math.round(video.videoHeight * scale);
        canvas.width = sw; canvas.height = sh;
        ctx.drawImage(video, 0, 0, sw, sh);
        const imageData = ctx.getImageData(0, 0, sw, sh);
        const code = jsQRLib(imageData.data, imageData.width, imageData.height, {inversionAttempts: 'attemptBoth'});
        if (code && code.data) rawValue = code.data;
      }
      if (rawValue && rawValue.trim()) {
        stopScan();
        statusEl.textContent = 'Ticket detected. Loading result…';
        const url = new URL(window.location.href);
        url.searchParams.delete('s');
        url.searchParams.set('ticket_token', rawValue.trim());
        window.location.href = url.toString();
      }
    } catch(e) {}
  }

  startBtn?.addEventListener('click', async function(){
    if (stream) { stopScan(); statusEl.textContent = 'Camera stopped.'; return; }
    if (!('mediaDevices' in navigator) || !navigator.mediaDevices.getUserMedia) {
      statusEl.textContent = 'Camera scanning is not supported on this device. Use manual search.';
      return;
    }
    // Request camera FIRST — any await before getUserMedia silently breaks iOS Safari's user gesture chain
    statusEl.textContent = 'Requesting camera access…';
    try {
      try {
        stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: 'environment'}}, audio: false});
      } catch(e) {
        stream = await navigator.mediaDevices.getUserMedia({video: true, audio: false});
      }
    } catch(e) {
      statusEl.textContent = 'Camera permission denied. Use manual search.';
      return;
    }
    // Attach stream to video IMMEDIATELY — iOS releases orphaned streams within ~2 seconds
    video.srcObject = stream;
    video.muted = true; // Set programmatically — iOS ignores the HTML attribute in some contexts
    // Fire play() IMMEDIATELY — iOS autoplay window closes ~1 second after user gesture
    // Do NOT await anything between getUserMedia and play()
    const playPromise = video.play();
    // Attach rejection handler SYNCHRONOUSLY — before any await — so it fires right away on failure.
    // Do NOT stop the stream on rejection; retry on canplay/loadedmetadata instead.
    // If no frames ever appear the 8 s timeout below is the only kill switch.
    if (playPromise && typeof playPromise.catch === 'function') {
      playPromise.catch(() => {
        const retryPlay = () => video.play().catch(() => {});
        video.addEventListener('canplay',        retryPlay, {once: true});
        video.addEventListener('loadedmetadata', retryPlay, {once: true});
      });
    }
    // Set up QR detector — jsQR is pre-loaded by WordPress so loadJsQR() resolves instantly (no CDN wait)
    if ('BarcodeDetector' in window) {
      detector = new BarcodeDetector({formats: ['qr_code']});
    } else {
      statusEl.textContent = 'Loading QR scanner…';
      const loaded = await loadJsQR();
      if (!loaded) {
        stream.getTracks().forEach(t => t.stop()); stream = null;
        video.srcObject = null;
        statusEl.textContent = 'QR scanning is not available on this browser. Use manual search.';
        return;
      }
    }
    // Wait for first real frame — 'playing' event with videoWidth polling as fallback
    try {
      await new Promise((resolve, reject) => {
        let poll;
        const timeout = setTimeout(() => { clearInterval(poll); reject(new Error('Camera timed out.')); }, 8000);
        const done = () => { clearTimeout(timeout); clearInterval(poll); resolve(); };
        poll = setInterval(() => { if (video.videoWidth > 0 && video.readyState >= 2) done(); }, 200);
        video.addEventListener('playing', done, {once: true});
      });
    } catch(e) {
      stream.getTracks().forEach(t => t.stop()); stream = null;
      statusEl.textContent = e.message || 'Camera failed to start. Try again.';
      return;
    }
    video.style.display = 'block';
    startBtn.textContent = 'Stop Camera Scan';
    statusEl.textContent = 'Point the camera at a ticket QR code.';
    timer = setInterval(tick, 600);
  });
})();
</script>
<?php
  }

  private static function render_ticket_result_card(\WP_Post $ticket): void {
    $ticket_id = (int) $ticket->ID;
    $token = (string) get_post_meta($ticket_id, self::META_TOKEN, true);
    $showing_title = (string) get_post_meta($ticket_id, '_roxy_ticket_showing_title', true);
    $ticket_label = (string) get_post_meta($ticket_id, '_roxy_ticket_ticket_label', true);
    $customer_name = (string) get_post_meta($ticket_id, '_roxy_ticket_customer_name', true);
    $customer_email = (string) get_post_meta($ticket_id, '_roxy_ticket_customer_email', true);
    $order_id = (int) get_post_meta($ticket_id, self::META_ORDER_ID, true);
    $state = (string) get_post_meta($ticket_id, self::META_STATE, true);
    $checked_in = (int) get_post_meta($ticket_id, self::META_CHECKED_IN, true) === 1;
    $checked_in_at = (string) get_post_meta($ticket_id, self::META_CHECKED_IN_AT, true);
    $action = $checked_in ? 'roxy_st_uncheck_in_ticket' : 'roxy_st_check_in_ticket';
    $action_label = $checked_in ? 'Undo Check-In' : 'Check In';
    $current_token = isset($_GET['ticket_token']) && $_GET['ticket_token'] !== '' ? sanitize_text_field(wp_unslash($_GET['ticket_token'])) : '';
    $action_url = self::ticket_action_url($action, $ticket_id, 'roxy-ticket-ops', $current_token, 'manual-checkin');

    echo '<div style="border:1px solid #ddd;border-radius:14px;padding:16px;background:#fff">';
    echo '<div style="font-size:22px;font-weight:800;color:' . esc_attr(self::state_color($state, $checked_in)) . ';margin-bottom:8px">' . esc_html(self::state_label($state, $checked_in)) . '</div>';
    if($checked_in && get_post_meta($ticket_id,'_roxy_checked_in_source',true)==='member' && !(int)get_post_meta($ticket_id,'_roxy_member_visit_id',true))echo '<p class="notice notice-warning">This historical member arrival has no exact visit link. Undo is blocked until a manager reconciles its visit record.</p>';
    $undo_history=get_post_meta($ticket_id,'_roxy_member_visit_undo_history',true);
    if(is_array($undo_history) && $undo_history) {
      $last=end($undo_history);
      if(is_array($last))echo '<p>Member visit Undo recorded '.esc_html((string)($last['undone_at']??'')).'; visit quantity '.esc_html((string)(int)($last['visit_before']['quantity']??0)).' → '.esc_html((string)(int)($last['quantity_after']??0)).'.</p>';
    }
    echo '<div style="font-weight:700;margin-bottom:4px">' . esc_html($showing_title) . '</div>';
    echo '<div style="opacity:.8;margin-bottom:8px">' . esc_html($ticket_label) . '</div>';
    echo '<div style="font-size:14px;margin-bottom:4px"><strong>Order:</strong> #' . esc_html((string) $order_id) . '</div>';
    echo '<div style="font-size:14px;margin-bottom:4px"><strong>Name:</strong> ' . esc_html($customer_name) . '</div>';
    echo '<div style="font-size:14px;margin-bottom:4px"><strong>Email:</strong> ' . esc_html($customer_email) . '</div>';
    echo '<div style="font-size:12px;word-break:break-all;opacity:.75;margin:8px 0 12px">' . esc_html($token) . '</div>';
    if ($checked_in_at !== '') {
      echo '<div style="font-size:13px;opacity:.75;margin-bottom:12px"><strong>Checked in:</strong> ' . esc_html(date_i18n('M j, Y g:ia', strtotime($checked_in_at))) . '</div>';
    }
    if (self::can_check_in($ticket_id)) {
      echo '<a href="' . esc_url($action_url) . '" class="button button-primary" style="min-width:160px;text-align:center">' . esc_html($action_label) . '</a>';
    } elseif ($checked_in) {
      echo '<a href="' . esc_url($action_url) . '" class="button" style="min-width:160px;text-align:center">' . esc_html($action_label) . '</a>';
    }
    echo '</div>';
  }

  private static function ticket_action_url(string $action, int $ticket_id, string $page, string $token = '', string $tab = ''): string {
    $query = [
      'action'    => $action,
      'ticket_id' => $ticket_id,
      'page'      => $page,
    ];
    if ($tab !== '') {
      $query['tab'] = $tab;
    }
    if (isset($_GET['s']) && $_GET['s'] !== '') {
      $query['s'] = sanitize_text_field(wp_unslash($_GET['s']));
    }
    if ($token !== '') {
      $query['ticket_token'] = $token;
    } elseif (isset($_GET['ticket_token']) && $_GET['ticket_token'] !== '') {
      $query['ticket_token'] = sanitize_text_field(wp_unslash($_GET['ticket_token']));
    }
    return wp_nonce_url(add_query_arg($query, admin_url('admin-post.php')), $action . '_' . $ticket_id);
  }

  public static function handle_check_in(): void {
    self::handle_checkin_action(true);
  }

  public static function handle_uncheck_in(): void {
    self::handle_checkin_action(false);
  }

  private static function handle_checkin_action(bool $check_in): void {
    $ticket_id = isset($_GET['ticket_id']) ? (int) $_GET['ticket_id'] : 0;
    $action = $check_in ? 'roxy_st_check_in_ticket' : 'roxy_st_uncheck_in_ticket';
    if ($ticket_id <= 0 || !roxy_suite_user_can_access_admin() || !check_admin_referer($action . '_' . $ticket_id)) {
      wp_die('Invalid request.');
    }

    $changed = $check_in ? self::check_in_ticket($ticket_id, get_current_user_id()) : self::undo_check_in_ticket($ticket_id);
    if (!$changed) wp_die('This admission change was not saved. It may have already changed, become ineligible, or failed to save. Refresh the ticket and try again.', 'Admission not changed', ['response'=>409]);

    $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'check-in';
    if (!in_array($tab, ['check-in', 'manual-checkin', 'door-mode'], true)) {
      $tab = 'manual-checkin';
    }

    if ($tab === 'check-in') {
      $tab = 'manual-checkin';
    }

    $redirect_args = ['page' => 'roxy-ticket-ops', 'tab' => $tab];
    if (isset($_GET['s']) && $_GET['s'] !== '') {
      $redirect_args['s'] = sanitize_text_field(wp_unslash($_GET['s']));
    } elseif (isset($_GET['ticket_token']) && $_GET['ticket_token'] !== '') {
      $redirect_args['ticket_token'] = sanitize_text_field(wp_unslash($_GET['ticket_token']));
    } else {
      $redirect_args['ticket_token'] = (string) get_post_meta($ticket_id, self::META_TOKEN, true);
    }
    $redirect = add_query_arg($redirect_args, admin_url('admin.php'));
    wp_safe_redirect($redirect);
    exit;
  }

  private static function extract_member_subscription_id(string $value): int {
    $value = trim($value);
    if ($value === '') return 0;

    if (preg_match('/^\d+$/', $value)) {
      return absint($value);
    }

    $query = wp_parse_url($value, PHP_URL_QUERY);
    if (is_string($query) && $query !== '') {
      parse_str($query, $params);
      if (!empty($params['sub'])) {
        return absint($params['sub']);
      }
    }

    if (preg_match('/[?&]sub=(\d+)/i', $value, $m)) {
      return absint($m[1]);
    }
    return 0;
  }

  private static function member_payload_from_value(string $value): ?array {
    $sub_id = self::extract_member_subscription_id($value);
    if ($sub_id <= 0) return null;
    if (!class_exists('\Roxy_Sub_Check') || !method_exists('\Roxy_Sub_Check', 'get_member_payload')) {
      return [
        'credential_type' => 'member',
        'found' => false,
        'status' => 'invalid',
        'headline' => 'Membership Plugin Missing',
        'subline' => 'Roxy Subscription Check is not active.',
        'subscription_id' => $sub_id,
        'token' => $value,
      ];
    }
    $payload = \Roxy_Sub_Check::get_member_payload($sub_id, false);
    $payload['token'] = $value;
    return $payload;
  }

  private static function member_walkup_count_for_showing(int $showing_id): int {
    if ($showing_id <= 0 || !class_exists('\Roxy_Sub_Check') || !method_exists('\Roxy_Sub_Check', 'showing_admit_rows')) {
      return 0;
    }
    return \Roxy_Sub_Check::walkup_quantity_for_showing($showing_id);
  }

  private static function find_reserved_subscriber_tickets(int $showing_id, array $member_payload): array {
    if ($showing_id <= 0) return [];
    $email = strtolower(trim((string) ($member_payload['customer_email'] ?? '')));
    $name = strtolower(trim((string) ($member_payload['member_name'] ?? $member_payload['customer_name'] ?? '')));
    if ($email === '' && $name === '') return [];

    $ticket_ids = get_posts([
      'post_type' => self::POST_TYPE,
      'post_status' => 'publish',
      'numberposts' => -1,
      'fields' => 'ids',
      'meta_query' => [
        ['key' => self::META_SHOWING_ID, 'value' => $showing_id],
        ['key' => self::META_TICKET_TYPE, 'value' => 'subscriber'],
      ],
      'orderby' => 'ID',
      'order' => 'ASC',
      'no_found_rows' => true,
    ]);

    $matches = [];
    foreach ((array) $ticket_ids as $ticket_id) {
      $ticket_email = strtolower(trim((string) get_post_meta((int) $ticket_id, '_roxy_ticket_customer_email', true)));
      $ticket_name = strtolower(trim((string) get_post_meta((int) $ticket_id, '_roxy_ticket_customer_name', true)));
      if (($email !== '' && $ticket_email === $email) || ($email === '' && $name !== '' && $ticket_name === $name)) {
        $matches[] = (int) $ticket_id;
      }
    }
    return $matches;
  }

  /** Reserved admission and its visit log share all QR/Will Call order locks. */
  private static function admit_member_reservation(int $sub_id, int $showing_id, int $quantity, string $source, array $ticket_ids): array {
    if (self::$issuance !== null || !\Roxy_Sub_Check::prepare_admission_log()) throw new \RuntimeException('Membership log is unavailable.');
    $identities=[];
    foreach($ticket_ids as $id) {
      $order_id=(int)get_post_meta($id,self::META_ORDER_ID,true);
      if($order_id<=0) throw new \RuntimeException('Reservation identity changed. Refresh and retry.');
      $identities[(int)$id]=$order_id;
    }
    $result=(new Issuance(array_values($identities),['member:'.$sub_id.':'.$showing_id,'walkup:'.$showing_id]))->run(static function(Issuance $operation)use($identities,$sub_id,$showing_id,$quantity,$source):array {
      self::$issuance=$operation;
      try {
        clean_post_cache($sub_id);
        foreach(array_unique($identities) as $order_id){clean_post_cache($order_id);wp_cache_delete('order-items-'.$order_id,'orders');}
        foreach(array_keys($identities) as $id) clean_post_cache($id);
        $member=\Roxy_Sub_Check::get_member_payload($sub_id,false);
        if(empty($member['found']) || ($member['status']??'')!=='valid') throw new \RuntimeException('Membership is not active.');
        $fresh=self::find_reserved_subscriber_tickets($showing_id,$member);
        $expected=array_keys($identities);sort($fresh);sort($expected);
        if($fresh!==$expected) throw new \RuntimeException('Reservation changed. Refresh and retry.');
        $walkups=$operation->member_walkup_quantity($showing_id,$sub_id);
        $target=min($quantity,count($identities)+$walkups,max(1,(int)($member['membership_qty']??1)));
        $checked=$walkups;$available=[];
        foreach($identities as $id=>$order_id) {
          if(!self::is_ticket_record($id) || (int)self::read_ticket_meta($id,self::META_ORDER_ID)!==$order_id || (int)self::read_ticket_meta($id,self::META_SHOWING_ID)!==$showing_id || self::read_ticket_meta($id,self::META_TICKET_TYPE)!=='subscriber') throw new \RuntimeException('Reservation identity changed. Refresh and retry.');
          if(!self::ticket_is_eligible($id,true)) continue;
          if((int)self::read_ticket_meta($id,self::META_CHECKED_IN)===1) $checked++;
          else $available[]=$id;
        }
        $changed=0;$changed_ids=[];
        foreach($available as $id) {
          if($checked+$changed >= $target) break;
          if(!self::apply_admission($id,get_current_user_id(),'member')) throw new \RuntimeException('Reservation admission failed.');
          $changed++;
          $changed_ids[]=$id;
        }
        $visit=null;
        if($changed>0) {
          $visit=\Roxy_Sub_Check::log_member_visit($sub_id,$showing_id,$changed,$source,static fn(array $row):bool=>$operation->member_visit($row));
          if(empty($visit['ok'])) throw new \RuntimeException('Membership visit was not saved. Refresh and retry.');
          $visit_id=$operation->member_visit_id();
          if($visit_id<=0)throw new \RuntimeException('Membership visit identity missing');
          foreach($changed_ids as $id) {
            self::write_ticket_meta($id,'_roxy_member_visit_id',$visit_id);
            self::write_ticket_meta($id,'_roxy_member_visit_subscription_id',$sub_id);
          }
        }
        return ['changed'=>$changed,'already'=>$checked,'target'=>$target,'visit'=>$visit];
      } finally {self::$issuance=null;}
    });
    if($result['changed']>0) self::invalidate_door_stats_cache($showing_id);
    return $result;
  }

  private static function admit_member_walkup(int $sub_id, int $showing_id, int $quantity, string $source): array {
    if(self::$issuance!==null || !\Roxy_Sub_Check::prepare_admission_log()) throw new \RuntimeException('Membership log is unavailable.');
    return (new Issuance([],'walkup:'.$showing_id))->run(static function(Issuance $operation)use($sub_id,$showing_id,$quantity,$source):array {
      clean_post_cache($sub_id);clean_post_cache($showing_id);
      $member=\Roxy_Sub_Check::get_member_payload($sub_id,false);
      if(empty($member['found']) || ($member['status']??'')!=='valid') throw new \RuntimeException('Membership is not active.');
      if(self::find_reserved_subscriber_tickets($showing_id,$member)) throw new \RuntimeException('A reservation is now available. Refresh and use its tickets.');
      $max=max(1,(int)($member['membership_qty']??1));
      $used=$operation->member_walkup_quantity($showing_id,$sub_id);
      $target=min($quantity,$max);
      if($used >= $target) return ['ok'=>false,'message'=>'This subscriber is already admitted for this showing.','payload'=>$member+['already_admitted'=>true,'admit_quantity'=>$used]];
      $quantity=$target-$used;
      $raw=$operation->post_meta_value($showing_id,'_roxy_capacity');
      if($raw!=='' && $raw!==null) {
        $remaining=max(0,(int)$raw)-$operation->reserved_seats($showing_id)-$operation->member_walkup_quantity($showing_id);
        if($quantity>$remaining) return ['ok'=>false,'message'=>'Not enough seats remain for this member group. Refresh and choose a smaller quantity if appropriate.','payload'=>$member];
      }
      $visit=\Roxy_Sub_Check::log_member_visit($sub_id,$showing_id,$quantity,$source,static fn(array $row):bool=>$operation->member_visit($row));
      if(empty($visit['ok'])) throw new \RuntimeException('Membership visit was not saved.');
      $visit['walkup_visit_id']=$operation->member_visit_id();
      return $visit;
    });
  }

  private static function member_admission_payload(int $sub_id, int $showing_id, int $quantity, string $source_prefix): array {
    if (!class_exists('\Roxy_Sub_Check') || !method_exists('\Roxy_Sub_Check', 'get_member_payload')) {
      return ['ok' => false, 'message' => 'Membership tools are unavailable.'];
    }
    if ($showing_id <= 0 || get_post_type($showing_id) !== CPT::POST_TYPE) {
      return ['ok' => false, 'message' => 'Select a showing before admitting a member.'];
    }

    $member_payload = \Roxy_Sub_Check::get_member_payload($sub_id, false);
    if (empty($member_payload['found']) || ($member_payload['status'] ?? '') !== 'valid') {
      return ['ok' => false, 'message' => (string) ($member_payload['error'] ?? 'Membership is not active.'), 'payload' => $member_payload];
    }

    $max_qty = max(1, (int) ($member_payload['membership_qty'] ?? 1));
    $quantity = max(1, min($quantity, $max_qty));
    $reserved_tickets = self::find_reserved_subscriber_tickets($showing_id, $member_payload);
    $source = $source_prefix . '_walkup';
    $reserved_changed = 0;
    $reserved_count = count($reserved_tickets);
    $visit = null;

    if ($reserved_tickets) {
      $source = $source_prefix . '_reserved';
      try {
        $reservation=self::admit_member_reservation($sub_id,$showing_id,$quantity,$source,$reserved_tickets);
      } catch (\Throwable $e) {
        Log::error('Member reservation admission was not saved; staff must refresh and retry',['subscription_id'=>$sub_id,'showing_id'=>$showing_id]);
        $member_payload['admitted']=false;
        $member_payload['admit_quantity']=0;
        return ['ok'=>false,'message'=>'Member admission was not saved. Refresh and retry before admitting the guest.','payload'=>$member_payload];
      }
      $target=$reservation['target'];
      $already_checked=$reservation['already'];
      $reserved_changed=$reservation['changed'];
      $visit=$reservation['visit'];
      if ($reserved_changed <= 0 && $already_checked >= $target) {
        $member_payload['admitted'] = false;
        $member_payload['already_admitted'] = true;
        $member_payload['admit_quantity'] = $already_checked;
        $member_payload['admit_source'] = $source;
        $member_payload['admit_reserved_count'] = $reserved_count;
        $member_payload['admit_reserved_changed'] = 0;
        $member_payload['admit_showing_id'] = $showing_id;
        $member_payload['showing_title'] = get_the_title($showing_id);
        $member_payload['attendance'] = self::door_stats_payload($showing_id);
        return ['ok' => false, 'message' => 'This subscriber reservation is already marked arrived.', 'payload' => $member_payload];
      }
      if ($reserved_changed <= 0) {
        $member_payload['admitted']=false;
        $member_payload['admit_quantity']=0;
        return ['ok'=>false,'message'=>'No eligible subscriber reservation could be admitted. Review its order and refund status.','payload'=>$member_payload];
      }
      // Record only the tickets this request actually changed, never the requested count.
      $quantity=$reserved_changed;
    } else {
      try {
        $visit=self::admit_member_walkup($sub_id,$showing_id,$quantity,$source);
      } catch (\Throwable $e) {
        Log::error('Member walk-up admission was not saved; staff must refresh and retry',['subscription_id'=>$sub_id,'showing_id'=>$showing_id]);
        $visit=['ok'=>false,'message'=>'Member admission was not saved. Refresh and retry before admitting the guest.','payload'=>$member_payload];
      }
    }

    if ($visit === null) $visit = \Roxy_Sub_Check::log_member_visit($sub_id, $showing_id, $quantity, $source);
    $payload = is_array($visit['payload'] ?? null) ? $visit['payload'] : $member_payload;
    self::invalidate_door_stats_cache($showing_id);
    $payload['admitted'] = !empty($visit['ok']);
    $payload['admit_quantity'] = !empty($visit['ok']) ? (int) ($payload['admit_quantity'] ?? $quantity) : 0;
    $payload['admit_source'] = $source;
    $payload['admit_reserved_count'] = $reserved_count;
    $payload['admit_reserved_changed'] = $reserved_changed;
    $payload['admit_showing_id'] = $showing_id;
    if (!empty($visit['walkup_visit_id']) && strpos($source, '_walkup') !== false) $payload['walkup_visit_id'] = (int) $visit['walkup_visit_id'];
    $payload['showing_title'] = get_the_title($showing_id);
    $payload['attendance'] = self::door_stats_payload($showing_id);

    return [
      'ok' => !empty($visit['ok']),
      'message' => !empty($visit['ok']) ? ($reserved_count ? 'Member reservation marked arrived.' : 'Member admitted as walk-up subscriber.') : (string) ($visit['message'] ?? 'Unable to admit member.'),
      'payload' => $payload,
    ];
  }

  public static function ajax_door_validate(): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_send_json_error(['message' => 'Permission denied.'], 403);
    }
    check_ajax_referer('roxy_st_door_mode', 'nonce');

    $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
    $lock_showing_id = isset($_POST['lock_showing_id']) ? max(0, (int) $_POST['lock_showing_id']) : 0;
    $auto_admit = isset($_POST['auto_admit']) && (string) $_POST['auto_admit'] === '1';
    if ($token === '') {
      wp_send_json_error(['message' => 'Missing ticket token.'], 400);
    }

    $member_payload = self::member_payload_from_value($token);
    if (is_array($member_payload)) {
      if ($auto_admit && $lock_showing_id > 0 && !empty($member_payload['subscription_id']) && ($member_payload['status'] ?? '') === 'valid') {
        $admit = self::member_admission_payload((int) $member_payload['subscription_id'], $lock_showing_id, 1, 'nfc_admit');
        if (!empty($admit['ok'])) {
          wp_send_json_success($admit['payload']);
        }
        if (is_array($admit['payload'] ?? null)) {
          $member_payload = $admit['payload'];
        }
        $member_payload['admit_error'] = (string) ($admit['message'] ?? 'Unable to admit member.');
      }
      if ($lock_showing_id > 0) {
        $member_payload['attendance'] = self::door_stats_payload($lock_showing_id);
      }
      wp_send_json_success($member_payload);
    }

    $ticket = self::get_ticket_by_token($token);
    if (!$ticket) {
      wp_send_json_success(['found' => false, 'status' => 'invalid', 'token' => $token]);
    }

    $payload = self::door_ticket_payload($ticket);
    if ($lock_showing_id > 0 && (int) ($payload['showing_id'] ?? 0) !== $lock_showing_id) {
      $payload['status'] = 'wrong_event';
      $payload['headline'] = 'Wrong Event';
      $payload['subline'] = 'This ticket belongs to a different event than the one locked in Door Mode.';
      $payload['can_check_in'] = false;
      $payload['can_undo'] = false;
      $payload['locked_showing_id'] = $lock_showing_id;
      $payload['locked_showing_title'] = get_the_title($lock_showing_id);
    }

    if ($lock_showing_id > 0) {
      $payload['attendance'] = self::door_stats_payload($lock_showing_id);
    }

    wp_send_json_success($payload);
  }

  public static function ajax_door_checkin(): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_send_json_error(['message' => 'Permission denied.'], 403);
    }
    check_ajax_referer('roxy_st_door_checkin', 'nonce');

    $ticket_id = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;
    $undo = !empty($_POST['undo']);
    $lock_showing_id = isset($_POST['lock_showing_id']) ? max(0, (int) $_POST['lock_showing_id']) : 0;
    if ($ticket_id <= 0 || get_post_type($ticket_id) !== self::POST_TYPE) {
      wp_send_json_error(['message' => 'Invalid ticket.'], 400);
    }

    $ticket_showing_id = (int) get_post_meta($ticket_id, self::META_SHOWING_ID, true);
    if (!$undo && $lock_showing_id > 0 && $ticket_showing_id !== $lock_showing_id) {
      wp_send_json_error(['message' => 'That ticket belongs to a different event than Door Mode is locked to.'], 400);
    }

    if ($undo) {
      if (!self::undo_check_in_ticket($ticket_id)) wp_send_json_error(['message'=>'Admission was not undone. Refresh the ticket before trying again.'],409);
    } else {
      if (!self::check_in_ticket($ticket_id, get_current_user_id())) {
        wp_send_json_error(['message' => 'Ticket is not eligible for check-in.'], 400);
      }
    }

    $ticket = get_post($ticket_id);
    $payload = self::door_ticket_payload($ticket);
    if ($lock_showing_id > 0) {
      $payload['attendance'] = self::door_stats_payload($lock_showing_id);
    }
    wp_send_json_success($payload);
  }

  public static function ajax_member_admit(): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_send_json_error(['message' => 'Permission denied.'], 403);
    }
    check_ajax_referer('roxy_st_door_checkin', 'nonce');

    $sub_id = isset($_POST['subscription_id']) ? max(0, (int) $_POST['subscription_id']) : 0;
    $showing_id = isset($_POST['showing_id']) ? max(0, (int) $_POST['showing_id']) : 0;
    $quantity = isset($_POST['quantity']) ? max(1, (int) $_POST['quantity']) : 1;
    if ($sub_id <= 0) {
      wp_send_json_error(['message' => 'Missing subscription.'], 400);
    }

    $admit = self::member_admission_payload($sub_id, $showing_id, $quantity, 'manual_admit');
    if (empty($admit['ok'])) {
      wp_send_json_error(['message' => (string) ($admit['message'] ?? 'Unable to admit member.'), 'payload' => $admit['payload'] ?? null], 400);
    }
    wp_send_json_success($admit['payload']);
  }

  public static function undo_member_walkup(int $visit_id,int $sub_id,int $showing_id): array {
    if($visit_id<=0 || $sub_id<=0 || $showing_id<=0 || get_post_type($showing_id)!==CPT::POST_TYPE)throw new \RuntimeException('Invalid member walk-up identity.');
    if(!\Roxy_Sub_Check::prepare_admission_log())throw new \RuntimeException('Membership log is unavailable.');
    $result=(new Issuance([],'walkup:'.$showing_id))->run(static function(Issuance $operation)use($visit_id,$sub_id,$showing_id):array {
      $audit=$operation->undo_member_walkup($visit_id,$sub_id,$showing_id);
      return $audit;
    });
    self::invalidate_door_stats_cache($showing_id);
    return $result;
  }

  public static function ajax_member_walkup_undo(): void {
    if(!roxy_suite_user_can_access_admin())wp_send_json_error(['message'=>'Permission denied.'],403);
    check_ajax_referer('roxy_st_door_checkin','nonce');
    $showing_id=isset($_POST['showing_id'])?absint($_POST['showing_id']):0;
    try {
      $audit=self::undo_member_walkup(isset($_POST['visit_id'])?absint($_POST['visit_id']):0,isset($_POST['subscription_id'])?absint($_POST['subscription_id']):0,$showing_id);
    } catch(\Throwable $error) {
      wp_send_json_error(['message'=>'Member walk-up was not undone. Refresh and review the admission list.'],409);
      return;
    }
    wp_send_json_success(['audit'=>$audit,'attendance'=>self::door_stats_payload($showing_id)]);
  }

  public static function handle_manual_member_admit(): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_die('Invalid request.');
    }

    $sub_id = isset($_POST['subscription_id']) ? max(0, (int) $_POST['subscription_id']) : 0;
    if ($sub_id <= 0 || !check_admin_referer('roxy_st_manual_member_admit_' . $sub_id)) {
      wp_die('Invalid request.');
    }

    $showing_id = isset($_POST['showing_id']) ? max(0, (int) $_POST['showing_id']) : 0;
    $quantity = isset($_POST['quantity']) ? max(1, (int) $_POST['quantity']) : 1;
    $search = isset($_POST['member_s']) ? sanitize_text_field(wp_unslash($_POST['member_s'])) : '';
    $admit = self::member_admission_payload($sub_id, $showing_id, $quantity, 'manual_admit');
    $args = [
      'page' => 'roxy-ticket-ops',
      'tab' => 'manual-checkin',
      'member_s' => $search,
      'door_showing_id' => $showing_id,
      'member_notice' => !empty($admit['ok']) ? 'admitted' : 'error',
    ];
    if (empty($admit['ok'])) {
      $args['member_error'] = rawurlencode((string) ($admit['message'] ?? 'Unable to admit member.'));
    } elseif (!empty($admit['payload']['walkup_visit_id'])) {
      $args['walkup_visit_id'] = (int) $admit['payload']['walkup_visit_id'];
      $args['walkup_subscription_id'] = $sub_id;
    }
    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
    exit;
  }

  private static function render_walkup_undo_form(int $visit_id,int $sub_id,int $showing_id): void {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0">';
    echo '<input type="hidden" name="action" value="roxy_st_undo_member_walkup">';
    echo '<input type="hidden" name="visit_id" value="' . esc_attr((string)$visit_id) . '">';
    echo '<input type="hidden" name="subscription_id" value="' . esc_attr((string)$sub_id) . '">';
    echo '<input type="hidden" name="showing_id" value="' . esc_attr((string)$showing_id) . '">';
    wp_nonce_field('roxy_st_undo_member_walkup_' . $visit_id);
    echo '<button type="submit" class="button">Undo one walk-up arrival</button></form>';
  }

  public static function handle_undo_member_walkup(): void {
    if(!roxy_suite_user_can_access_admin())wp_die('Permission denied.');
    $visit_id=isset($_POST['visit_id'])?absint($_POST['visit_id']):0;
    $sub_id=isset($_POST['subscription_id'])?absint($_POST['subscription_id']):0;
    $showing_id=isset($_POST['showing_id'])?absint($_POST['showing_id']):0;
    if(!$visit_id || !check_admin_referer('roxy_st_undo_member_walkup_' . $visit_id))wp_die('Invalid request.');
    $args=['page'=>'roxy-ticket-ops','tab'=>'manual-checkin','door_showing_id'=>$showing_id,'member_notice'=>'admitted'];
    try {
      $audit=self::undo_member_walkup($visit_id,$sub_id,$showing_id);
      $args['member_notice']='undo';
      if(!empty($audit['replacement_visit_id'])){$args['walkup_visit_id']=$audit['replacement_visit_id'];$args['walkup_subscription_id']=$sub_id;}
    } catch(\Throwable $error) {
      $args['member_notice']='error';
      $args['member_error']='Member walk-up was not undone. Refresh and review the admission list.';
    }
    wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));exit;
  }

  public static function ajax_door_stats(): void {
    if (!roxy_suite_user_can_access_admin()) {
      wp_send_json_error(['message' => 'Permission denied.'], 403);
    }
    check_ajax_referer('roxy_st_door_mode', 'nonce');

    $showing_id = isset($_POST['showing_id']) ? max(0, (int) $_POST['showing_id']) : 0;
    if ($showing_id <= 0 || get_post_type($showing_id) !== CPT::POST_TYPE) {
      wp_send_json_error(['message' => 'Invalid showing.'], 400);
    }

    wp_send_json_success(self::door_stats_payload($showing_id));
  }

  private static function door_stats_cache_key(int $showing_id): string {
    return 'roxy_st_door_stats_' . $showing_id;
  }

  private static function invalidate_door_stats_cache(int $showing_id): void {
    if ($showing_id > 0) {
      delete_transient(self::door_stats_cache_key($showing_id));
    }
  }

  private static function invalidate_door_stats_cache_for_ticket(int $ticket_id): void {
    $showing_id = (int) get_post_meta($ticket_id, self::META_SHOWING_ID, true);
    self::invalidate_door_stats_cache($showing_id);
  }

  private static function invalidate_door_stats_cache_for_order(int $order_id): void {
    $ticket_ids = self::get_order_ticket_ids($order_id);
    if (!$ticket_ids) {
      return;
    }

    $showing_ids = [];
    foreach ($ticket_ids as $ticket_id) {
      $showing_id = (int) get_post_meta($ticket_id, self::META_SHOWING_ID, true);
      if ($showing_id > 0) {
        $showing_ids[$showing_id] = $showing_id;
      }
    }

    foreach ($showing_ids as $showing_id) {
      self::invalidate_door_stats_cache($showing_id);
    }
  }

  private static function ticket_png(string $token): string {
    if ($token === '' || !class_exists('\QRCode') || !function_exists('imagepng')) return '';
    ob_start();
    try {
      $qr = new \QRCode($token, ['w'=>320, 'h'=>320, 'wq'=>4, 'p'=>0, 'md'=>1]);
      if (!imagepng($qr->render_image())) return '';
      $data = (string) ob_get_contents();
      return str_starts_with($data, "\x89PNG\r\n\x1a\n") ? $data : '';
    } catch (\Throwable $e) {
      return '';
    } finally {
      ob_end_clean();
    }
  }

  // WooCommerce can re-encode URL entities. Match only ticket URLs rendered
  // for this request and present in this message; never fetch external images.
  public static function embed_ticket_qrs($mailer): void {
    if (!self::$email_qrs || empty($mailer->Body) || !method_exists($mailer, 'addStringEmbeddedImage')) return;
    $body = preg_replace_callback('~(<img\b[^>]*?\ssrc=["\x27])([^"\x27]+)(["\x27])~i', static function ($m) use ($mailer) {
      $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if (!isset(self::$email_qrs[$url])) return $m[0];
      $png = self::ticket_png(self::$email_qrs[$url]);
      if ($png === '') return $m[0];
      $cid = 'ticket-' . hash('sha256', $url) . '@newportroxy.com';
      try {
        if ($mailer->addStringEmbeddedImage($png, $cid, 'Ticket-'.substr($cid,7,10).'.png', 'base64', 'image/png')) {
          return $m[1] . 'cid:' . $cid . $m[3];
        }
      } catch (\Throwable $e) {
        // Keep the signed URL if this mail transport cannot embed images.
      }
      return $m[0];
    }, $mailer->Body);
    if (is_string($body)) $mailer->Body = $body;
  }

  public static function ajax_qr(): void {
    if (!class_exists('\QRCode') || !function_exists('imagepng')) {
      wp_die('QR generation is unavailable on this server.', '', ['response' => 500]);
    }

    $data = isset($_REQUEST['data']) ? wp_unslash((string) $_REQUEST['data']) : '';
    $data = preg_replace('/[\x00-\x1F\x7F]/u', '', $data);
    $data = trim(is_string($data) ? $data : '');
    if ($data === '' || strlen($data) > 1000) {
      wp_die('Invalid QR payload.', '', ['response' => 400]);
    }

    $size = isset($_REQUEST['size']) ? (int) $_REQUEST['size'] : 220;
    $size = max(120, min(512, $size));
    $signature = isset($_REQUEST['sig']) ? sanitize_text_field(wp_unslash((string) $_REQUEST['sig'])) : '';
    if (!hash_equals(self::qr_signature($data, $size), $signature)) {
      wp_die('Invalid QR request.', '', ['response' => 403]);
    }
    if (!self::allow_qr_request()) {
      wp_die('Too many QR requests. Please slow down.', '', ['response' => 429]);
    }

    nocache_headers();
    $generator = new \QRCode($data, [
      'w' => $size,
      'h' => $size,
      'p' => 0,
      'wq' => 2,
      'md' => 1,
      'bc' => 'FFFFFF',
      'fc' => '000000',
    ]);
    $generator->output_image();
    exit;
  }

  public static function get_ticket_by_token(string $token): ?\WP_Post {
    $posts = get_posts([
      'post_type' => self::POST_TYPE,
      'post_status' => 'publish',
      'numberposts' => 1,
      'meta_key' => self::META_TOKEN,
      'meta_value' => sanitize_text_field($token),
    ]);
    return !empty($posts[0]) ? $posts[0] : null;
  }

  private static function search_tickets(string $search): array {
    $search = trim($search);
    if ($search === '') return [];

    $results = [];
    $token_match = self::get_ticket_by_token($search);
    if ($token_match) {
      $results[$token_match->ID] = $token_match;
    }

    if (preg_match('/^\d+$/', $search)) {
      $by_order = get_posts([
        'post_type' => self::POST_TYPE,
        'post_status' => 'publish',
        'numberposts' => 20,
        'meta_key' => self::META_ORDER_ID,
        'meta_value' => (int) $search,
      ]);
      foreach ($by_order as $post) {
        $results[$post->ID] = $post;
      }
    }

    foreach (['_roxy_ticket_customer_name', '_roxy_ticket_customer_email'] as $meta_key) {
      $posts = get_posts([
        'post_type' => self::POST_TYPE,
        'post_status' => 'publish',
        'numberposts' => 20,
        'meta_query' => [[
          'key' => $meta_key,
          'value' => $search,
          'compare' => 'LIKE',
        ]],
      ]);
      foreach ($posts as $post) {
        $results[$post->ID] = $post;
      }
    }

    return array_values($results);
  }

  private static function can_check_in(int $ticket_id): bool {
    return self::ticket_is_eligible($ticket_id, false);
  }

  public static function ticket_is_eligible(int $ticket_id, bool $include_checked_in = true): bool {
    if ($ticket_id <= 0 || !self::is_ticket_record($ticket_id)) return false;
    $state = (string) self::read_ticket_meta($ticket_id, self::META_STATE);
    $checked_in = (int) self::read_ticket_meta($ticket_id, self::META_CHECKED_IN) === 1;
    if ((!$include_checked_in && $checked_in) || !in_array($state, $include_checked_in ? ['valid','checked_in'] : ['valid'], true) || (int) self::read_ticket_meta($ticket_id, self::META_REFUNDED) === 1) return false;
    // Do not trust stale ticket metadata after payment/order state changes.
    $order = wc_get_order((int) self::read_ticket_meta($ticket_id, self::META_ORDER_ID));
    if (!$order || self::state_for_order_status((string) $order->get_status()) !== 'valid') return false;
    if((int)self::order_meta_value($order,'_roxy_seat_review')===1)return false;
    $item_id = (int) self::read_ticket_meta($ticket_id, self::META_ORDER_ITEM_ID);
    $item = $order->get_item($item_id);
    if (!$item) return false;
    if (self::$issuance !== null && method_exists($item,'read_meta_data')) $item->read_meta_data(true);
    $ticket_ids = self::normalize_ticket_ids($item->get_meta('_roxy_ticket_ids', true));
    if (!in_array($ticket_id, $ticket_ids, true)) return false;
    // Protect historical partial refunds too, before their next resynchronization.
    return !isset(self::refunded_ticket_ids($order, $item_id, $ticket_ids)[$ticket_id]);
  }

  private static function normalize_ticket_ids($raw): array {
    if (is_array($raw)) {
      return array_values(array_filter(array_map('intval', $raw)));
    }
    if (is_string($raw) && $raw !== '') {
      return array_values(array_filter(array_map('intval', preg_split('/[,\s]+/', $raw))));
    }
    return [];
  }

  private static function ticket_label(int $showing_id, string $ticket_type): string {
    switch ($ticket_type) {
      case 'adult': return 'General';
      case 'discount': return 'Discount';
      case 'matinee': return 'Matinee';
      case 'live1': return (string) (get_post_meta($showing_id, '_roxy_live_label_1', true) ?: 'Live 1');
      case 'live2': return (string) (get_post_meta($showing_id, '_roxy_live_label_2', true) ?: 'Live 2');
      case 'subscriber': return 'Subscriber';
    }
    return ucfirst($ticket_type);
  }

  private static function generate_token(): string {
    return wp_generate_password(28, false, false);
  }

  public static function qr_image_url(string $data, int $size = 220): string {
    $size = max(120, min(512, $size));
    return add_query_arg([
      'action' => 'roxy_st_qr',
      'data' => $data,
      'size' => $size,
      'sig' => self::qr_signature($data, $size),
    ], admin_url('admin-ajax.php'));
  }

  private static function qr_signature(string $data, int $size): string {
    $secret = (defined('AUTH_SALT') ? AUTH_SALT : 'roxy-st') . '|' . (defined('SECURE_AUTH_SALT') ? SECURE_AUTH_SALT : 'roxy-st');
    return hash_hmac('sha256', $data . '|' . $size, $secret);
  }

  private static function allow_qr_request(): bool {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
    $key = 'roxy_st_qr_' . md5($ip !== '' ? $ip : 'unknown');
    $bucket = get_transient($key);
    if (!is_array($bucket)) {
      $bucket = ['count' => 0, 'started_at' => time()];
    }
    $elapsed = time() - (int) ($bucket['started_at'] ?? 0);
    if ($elapsed >= self::QR_RATE_LIMIT_WINDOW) {
      $bucket = ['count' => 0, 'started_at' => time()];
    }
    $bucket['count'] = (int) ($bucket['count'] ?? 0) + 1;
    set_transient($key, $bucket, self::QR_RATE_LIMIT_WINDOW);
    return $bucket['count'] <= self::QR_RATE_LIMIT_MAX;
  }

  private static function state_for_order_status(string $status): string {
    // Zero-total subscriber/complimentary checkout still becomes processing/completed.
    // Pending, on-hold and draft orders have not been confirmed for admission.
    return in_array($status, ['processing', 'completed'], true) ? 'valid' : self::invalid_state_for_order($status);
  }

  private static function invalid_state_for_order(string $status): string {
    if ($status === 'refunded') return 'refunded';
    if (in_array($status, ['cancelled', 'failed'], true)) return 'cancelled';
    return 'pending';
  }

  private static function set_ticket_state(int $ticket_id, string $state): void {
    if ($ticket_id <= 0 || !self::is_ticket_record($ticket_id)) return;
    self::write_ticket_meta($ticket_id, self::META_STATE, $state);
  }

  private static function state_label(string $state, bool $checked_in): string {
    if ($checked_in || $state === 'checked_in') return 'Checked In';
    if ($state === 'valid') return 'Valid Ticket';
    if ($state === 'refunded') return 'Refunded';
    if ($state === 'cancelled') return 'Cancelled';
    return 'Not Yet Valid';
  }

  private static function state_color(string $state, bool $checked_in): string {
    if ($checked_in || $state === 'checked_in') return '#2e7d32';
    if ($state === 'valid') return '#1565c0';
    if ($state === 'refunded' || $state === 'cancelled') return '#c62828';
    return '#6b7280';
  }
}
