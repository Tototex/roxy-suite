<?php
if (!defined('ABSPATH')) exit;

function roxy_eb_balance_state_key(int $id): string {
    return 'roxy_eb_balance_' . $id;
}

function roxy_eb_balance_cents($amount): int {
    return (int) round((float) $amount * 100);
}

function roxy_eb_balance_due(array $booking, array $state): int {
    $covered = (int) $state['baseline'];
    $new_adjustments = array_diff(roxy_eb_booking_adjustment_order_ids($booking), $state['initial_adjustments']);
    foreach (array_unique(array_merge($state['orders'], $new_adjustments)) as $id) {
        $order = wc_get_order($id);
        if ($order && ($order->is_paid() || $order->has_status('refunded'))) {
            $covered += max(0, roxy_eb_balance_cents($order->get_total()) - roxy_eb_balance_cents($order->get_total_refunded()));
        }
    }
    return max(0, roxy_eb_balance_cents($booking['total_price']) - $covered);
}

add_filter('woocommerce_order_needs_payment', static function ($needs_payment, $order) {
    $booking_id = (int) $order->get_meta('_roxy_eb_balance_booking');
    if (!$needs_payment || !$booking_id) return $needs_payment;
    $booking = roxy_eb_repo_get_booking($booking_id);
    $state = get_option(roxy_eb_balance_state_key($booking_id), []);
    return $booking && in_array($booking['status'], ['confirmed', 'pending_invoice'], true)
        && (int) ($state['active'] ?? 0) === $order->get_id()
        && strcasecmp($booking['customer_email'], $order->get_billing_email()) === 0
        && roxy_eb_balance_due($booking, $state) === roxy_eb_balance_cents($order->get_total());
}, 10, 2);

function roxy_eb_balance_cancel_email($enabled, $order) {
    return $order instanceof WC_Order && $order->get_meta('_roxy_eb_balance_booking') && !$order->get_date_paid()
        ? false : $enabled;
}
add_filter('woocommerce_email_enabled_cancelled_order', 'roxy_eb_balance_cancel_email', 10, 2);
add_filter('woocommerce_email_enabled_customer_cancelled_order', 'roxy_eb_balance_cancel_email', 10, 2);

function roxy_eb_payable_booking_balance(array $booking): ?WC_Order {
    if (!function_exists('wc_get_order')) return null;
    $state = get_option(roxy_eb_balance_state_key((int) $booking['id']), []);
    $order = !empty($state['active']) ? wc_get_order($state['active']) : false;
    return $order && $order->needs_payment() ? $order : null;
}

function roxy_eb_sync_booking_balance(array $before, array $after) {
    global $wpdb;
    $id = (int) $after['id'];
    $key = roxy_eb_balance_state_key($id);
    if (!function_exists('wc_create_order')) return new WP_Error('balance_woo', 'WooCommerce is unavailable.');
    $lock = 'roxy_eb_balance_' . md5($wpdb->prefix . ':' . $id);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
        return new WP_Error('balance_lock', 'Could not lock the booking balance. Please try again.');
    }
    try {
        $current = roxy_eb_repo_get_booking($id);
        if (!$current || roxy_eb_booking_revision($current) !== roxy_eb_booking_revision($after)
            || !in_array($current['status'], ['confirmed', 'pending_invoice'], true)) {
            return new WP_Error('balance_stale', 'The booking changed before the payment request could be updated.');
        }
        $state = get_option($key, []);
        $previous = roxy_eb_balance_cents($before['total_price']);
        if (!$state && roxy_eb_balance_cents($current['total_price']) <= $previous) return false;
        if (!$state) {
            // Earlier charges may have been paid or invoiced outside WooCommerce.
            $state = ['baseline' => $previous, 'initial_adjustments' => roxy_eb_booking_adjustment_order_ids($before),
                'orders' => [], 'active' => 0, 'notified' => 0];
            add_option($key, $state, '', false);
        }
        $due = roxy_eb_balance_due($current, $state);
        $order = $state['active'] ? wc_get_order($state['active']) : false;
        if ($order && ($order->is_paid() || $order->has_status('refunded'))) $state['notified'] = 0;
        if ($order && !$order->has_status(['pending', 'failed'])) $order = false;
        if (!$due) {
            if ($order) $order->update_status('cancelled', 'Booking no longer has an online balance.');
            $state['active'] = $state['notified'] = 0;
            update_option($key, $state);
            return true;
        }
        if (!is_email($current['customer_email'])) return new WP_Error('balance_email', 'The booking has no valid billing email.');
        if ($order && (roxy_eb_balance_cents($order->get_total()) !== $due
            || strcasecmp($order->get_billing_email(), $current['customer_email']) !== 0)) {
            $order->update_status('cancelled', 'Replaced by the updated booking balance.');
            $order = false;
        }
        if (!$order) {
            $user = get_user_by('email', $current['customer_email']);
            $user_id = $user && roxy_eb_verified_booking_email($user) !== '' ? $user->ID : 0;
            $order = wc_create_order(['status' => 'pending', 'customer_id' => $user_id, 'created_via' => 'roxy_booking_balance']);
            if (is_wp_error($order)) return $order;
            $order->set_billing_email($current['customer_email']);
            $order->set_billing_first_name($current['customer_first_name']);
            $order->set_billing_last_name($current['customer_last_name']);
            $order->add_meta_data('_roxy_eb_balance_booking', $id, true);
            $fee = new WC_Order_Item_Fee();
            $pizza_only = $due === roxy_eb_balance_cents($current['pizza_total']) && !(int) $current['base_price'];
            $fee->set_name($pizza_only
                ? sprintf('%d large pizzas for Roxy booking #%d', $current['pizza_quantity'], $id)
                : sprintf('Additional charges for Roxy booking #%d', $id));
            $fee->set_amount($due / 100);
            $fee->set_total($due / 100);
            $fee->set_tax_status('none');
            $order->add_item($fee);
            $order->calculate_totals(false);
            $state['active'] = $order->get_id();
            $state['orders'][] = $state['active'];
            update_option($key, $state);
        }
        if (!$order->needs_payment()) return new WP_Error('balance_unpayable', 'The booking payment request is not payable.');
        if ($due > $state['notified']) {
            $items = implode(', ', array_map(static fn($item) => $item->get_name(), array_values($order->get_fees())));
            $message = sprintf("Hi %s,\n\nYour Roxy booking #%d has a new balance of %s.\nFor: %s.\n\nPay online: %s\n\nYou can also find this payment under My Account > My Bookings.\n\nThanks,\nNewport Roxy Theater",
                $current['customer_first_name'], $id, wp_strip_all_tags(wc_price($due / 100)), $items, $order->get_checkout_payment_url());
            if (!wp_mail($current['customer_email'], 'New balance for your Roxy booking', html_entity_decode($message, ENT_QUOTES, 'UTF-8'))) {
                return new WP_Error('balance_mail', 'The balance is payable, but the email could not be sent. Save again to retry.');
            }
        }
        $state['notified'] = $due;
        update_option($key, $state);
        return true;
    } catch (Throwable $error) {
        return new WP_Error('balance_error', 'Could not update the online balance: ' . $error->getMessage());
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
