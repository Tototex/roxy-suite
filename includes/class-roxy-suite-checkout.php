<?php
if (!defined('ABSPATH')) exit;

/** Prevent a completed classic no-payment checkout restoring its saved cart. */
final class Roxy_Suite_Checkout {
    private static ?array $completed_cart = null;

    public static function boot(): void {
        add_action('woocommerce_account_orders_endpoint', [__CLASS__, 'sync_guest_history'], 5, 0);
        add_action('woocommerce_account_dashboard', [__CLASS__, 'order_help']);
        add_action('woocommerce_email_after_order_table', [__CLASS__, 'guest_receipt'], 24, 4);
        add_action('woocommerce_before_cart_emptied', [__CLASS__, 'capture'], 10, 1);
        add_filter('woocommerce_checkout_no_payment_needed_redirect', [__CLASS__, 'complete'], 10, 2);
    }

    // Woo links historical purchases at verification. Repeat that lookup before
    // the Orders query to include guest purchases made after verification.
    public static function sync_guest_history(): void {
        $id = get_current_user_id();
        $service = \Automattic\WooCommerce\Internal\CustomerEmailVerification\EmailVerificationService::class;
        if (!$id || !class_exists($service) || !function_exists('wc_get_container')
            || !function_exists('wc_update_new_customer_past_orders')) return;
        try {
            if (wc_get_container()->get($service)->is_verified($id)) {
                wc_update_new_customer_past_orders($id);
            }
        } catch (\Throwable $e) {
            error_log('Roxy: guest order history sync failed for account '.(int)$id);
            wc_print_notice('We could not check for guest purchases. Please refresh or contact The Roxy with your order number.', 'notice');
        }
    }

    public static function order_help(): void {
        echo '<p>Looking for tickets from a guest checkout? Open <a href="'.esc_url(wc_get_account_endpoint_url('orders')).'">Orders</a> with the email you used at checkout. Confirm your email if prompted, then select View for your tickets.</p>';
    }

    public static function guest_receipt($order, $admin, $plain, $email): void {
        if ($admin || !$order || $order->get_customer_id() ||
            !in_array($email->id ?? '', ['customer_processing_order','customer_completed_order'], true)) return;
        $url = wc_get_account_endpoint_url('orders');
        $help = 'Checked out as a guest? Sign in or create an account using your checkout email. Open Orders and confirm your email if prompted to see past purchases.';
        if ($plain) {
            echo "\n".$help."\n".esc_url_raw($url)."\n";
        } else {
            echo '<p>'.esc_html($help).' <a href="'.esc_url($url).'">View orders</a></p>';
        }
    }

    private static function identity(array $cart): array {
        foreach ($cart as &$item) {
            if (!is_array($item)) continue;
            // Saved carts can precede coupon/tax recalculation. Preserve every other field.
            unset($item['line_subtotal'], $item['line_subtotal_tax'], $item['line_total'], $item['line_tax'], $item['line_tax_data']);
        }
        unset($item);
        return $cart;
    }

    public static function capture($clear_persistent): void {
        self::$completed_cart = null;
        if ($clear_persistent || !function_exists('WC') || !class_exists('WC_Cart_Session')) return;
        $user = get_current_user_id();
        $cart = WC()->cart;
        if ($user <= 0 || !$cart || $cart->is_empty()) return;
        $key = '_woocommerce_persistent_cart_' . get_current_blog_id();
        $saved = get_user_meta($user, $key, true);
        $session = new WC_Cart_Session($cart);
        if (!is_array($saved) || empty($saved['cart']) || !is_array($saved['cart']) || self::identity($saved['cart']) !== self::identity($session->get_cart_for_session())) return;
        self::$completed_cart = ['user'=>$user, 'key'=>$key, 'saved'=>$saved, 'hash'=>$cart->get_cart_hash()];
    }

    public static function complete($redirect, $order) {
        $snapshot = self::$completed_cart;
        self::$completed_cart = null;
        if (!$snapshot || !($order instanceof WC_Order) || (float)$order->get_total() !== 0.0 || !$order->is_paid()) return $redirect;
        if (get_current_user_id() !== $snapshot['user'] || (int)$order->get_customer_id() !== $snapshot['user'] || !$order->has_cart_hash($snapshot['hash'])) return $redirect;
        if (!WC()->cart || !WC()->cart->is_empty()) return $redirect;
        // Match inside the DELETE itself. WP's metadata delete selects IDs first,
        // leaving a race where another request can change those IDs before deletion.
        global $wpdb;
        $removed = $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->usermeta}` WHERE user_id=%d AND meta_key=%s AND meta_value=%s", $snapshot['user'], $snapshot['key'], maybe_serialize($snapshot['saved'])));
        wp_cache_delete($snapshot['user'], 'user_meta');
        if ($removed === false) {
            error_log('Roxy Suite: completed zero-dollar saved cart could not be removed.');
        }
        return $redirect;
    }
}
