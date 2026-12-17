<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/reservations.php';

function roxy_eb_now_mysql() {
    return current_time('mysql');
}

function roxy_eb_datetime_to_mysql($dt) {
    return $dt->format('Y-m-d H:i:s');
}

function roxy_eb_mysql_to_dt($mysql) {
    $tz = wp_timezone();
    return new DateTimeImmutable($mysql, $tz);
}

function roxy_eb_repo_insert_booking($data) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $now = roxy_eb_now_mysql();

    $defaults = [
        'created_at' => $now,
        'updated_at' => $now,
        'status' => 'confirmed',
        'wp_user_id' => null,
        'customer_first_name' => '',
        'customer_last_name' => '',
        'customer_email' => '',
        'customer_phone' => '',
        'customer_type' => 'personal',
        'business_name' => null,
        'payment_method' => 'pay_now',
        'invoice_status' => 'not_needed',
        'guest_count' => 0,
        'tier' => '',
        'staff_shifts_required' => 1,
        'event_format' => 'movie',
        'movie_title' => null,
        'live_description' => null,
        'visibility' => 'private',
        'doors_open_at' => $now,
        'show_start_at' => $now,
        'doors_close_at' => $now,
        'reserved_start_at' => $now,
        'reserved_end_at' => $now,
        'extra_hours' => 0,
        'base_price' => 0,
        'extra_price' => 0,
        'pizza_requested' => 0,
        'pizza_quantity' => 0,
        'pizza_order_details' => null,
        'pizza_total' => 0,
        'pizza_checked_at' => null,
        'pizza_checked_by' => null,
        'bulk_concessions_requested' => 0,
        'bulk_popcorn_qty' => 0,
        'bulk_soda_qty' => 0,
        'bulk_concessions_total' => 0,
        'special_charge_label' => null,
        'special_charge_total' => 0,
        'total_price' => 0,
        'woo_order_id' => null,
        'woo_adjustment_order_ids' => null,
        'sling_shift_ids' => null,
        'sling_status' => null,
        'sling_error' => null,
        'notes_admin' => null,
    ];
    $row = array_merge($defaults, $data);

    return roxy_eb_reservation_run(static function ($guard) use ($wpdb, $table, $row) {
        if (!empty($row['woo_order_id'])) {
            $existing = $guard->row($wpdb->prepare("SELECT id FROM `$table` WHERE woo_order_id=%d LIMIT 1", (int) $row['woo_order_id']));
            if ($existing) return new WP_Error('booking_order_exists', 'This order already has a booking.', (int) $existing['id']);
        }
        $valid = roxy_eb_reservation_validate_window($row);
        if (is_wp_error($valid)) return $valid;
        return $guard->insert($table, $row);
    });
}

function roxy_eb_repo_update_booking($id, $data) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $expected_revision = array_key_exists('_roxy_expected_revision', $data) ? (string) $data['_roxy_expected_revision'] : null;
    unset($data['_roxy_expected_revision']);
    $data['updated_at'] = roxy_eb_now_mysql();
    return roxy_eb_reservation_run(static function ($guard) use ($wpdb, $table, $id, $data, $expected_revision) {
        $before = $guard->row($wpdb->prepare("SELECT * FROM `$table` WHERE id=%d FOR UPDATE", (int) $id));
        if (!$before) return new WP_Error('booking_missing', 'Booking no longer exists.');
        if ($expected_revision !== null && !hash_equals(roxy_eb_booking_revision($before), $expected_revision)) return new WP_Error('booking_stale', 'This booking changed since the form was opened. Please reload and review it.');
        $after = array_merge($before, $data);
        // Metadata-only Sling/pizza updates do not change occupancy.
        if (array_intersect(['status', 'reserved_start_at', 'reserved_end_at'], array_keys($data))) {
            $valid = roxy_eb_reservation_validate_window($after, (int) $id);
            if (is_wp_error($valid)) return $valid;
        }
        $guard->update($table, (int) $id, $data);
        return true;
    });
}

function roxy_eb_repo_get_booking($id) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d", intval($id)), ARRAY_A);
    return $row ?: null;
}

function roxy_eb_repo_get_booking_by_order($order_id) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $wpdb->last_error = '';
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE woo_order_id=%d ORDER BY id DESC LIMIT 1", intval($order_id)), ARRAY_A);
    if ($wpdb->last_error !== '' || (!is_array($row) && $row !== null)) {
        return new WP_Error('booking_order_read_failed', 'Booking lookup failed: ' . ($wpdb->last_error ?: 'database returned an invalid result.'));
    }
    return $row ?: null;
}

function roxy_eb_repo_list_bookings_for_user($wp_user_id, $email) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $wp_user_id = intval($wp_user_id);
    $email = sanitize_email($email);
    $wpdb->last_error = '';
    if ($wp_user_id > 0) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE (wp_user_id=%d) OR (COALESCE(wp_user_id, 0)=0 AND %s<>'' AND customer_email=%s) ORDER BY doors_open_at DESC",
            $wp_user_id, $email, $email
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE customer_email=%s ORDER BY doors_open_at DESC",
            $email
        ), ARRAY_A);
    }
    if ($wpdb->last_error !== '' || !is_array($rows)) {
        return new WP_Error('booking_list_read_failed', 'Your booking history is temporarily unavailable. Please try again shortly.');
    }
    return $rows;
}

function roxy_eb_repo_list_bookings_in_range($start_mysql, $end_mysql) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id,status,reserved_start_at,reserved_end_at,doors_open_at,doors_close_at,visibility,customer_last_name,guest_count
         FROM $table
         WHERE status IN ('confirmed','pending','pending_invoice')
         AND reserved_start_at < %s AND reserved_end_at > %s
         ORDER BY reserved_start_at ASC",
        $end_mysql, $start_mysql
    ), ARRAY_A);
    if ($wpdb->last_error || !is_array($rows)) return new WP_Error('reservation_read', 'Booking availability is temporarily unavailable.');
    return $rows ?: [];
}

/** Full booking rows for the manager list; keep the smaller range reader for availability checks. */
function roxy_eb_repo_list_admin_bookings_in_range($start_mysql, $end_mysql) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $wpdb->last_error = '';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table
         WHERE status IN ('confirmed','pending','pending_invoice')
         AND reserved_start_at < %s AND reserved_end_at > %s
         ORDER BY reserved_start_at ASC",
        $end_mysql, $start_mysql
    ), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($rows)) {
        return new WP_Error('booking_admin_list_read_failed', 'The booking list is temporarily unavailable. Please reload the page.');
    }
    return $rows;
}

function roxy_eb_repo_list_sling_auth_failed_bookings($limit = 25) {
    global $wpdb;
    $table = roxy_eb_table_bookings();
    $limit = max(1, min(100, intval($limit)));
    $wpdb->last_error = '';
    $like = $wpdb->esc_like('Sling authorization failed') . '%';
    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT id
             FROM $table
             WHERE sling_status = 'error'
               AND sling_error LIKE %s
               AND status IN ('confirmed','pending','pending_invoice')
             ORDER BY updated_at DESC
             LIMIT %d",
            $like,
            $limit
        ),
        ARRAY_A
    );
    if ($wpdb->last_error !== '' || !is_array($rows)) {
        return new WP_Error('sling_retry_read_failed', 'Failed to read Sling authorization-retry candidates.');
    }
    return $rows;
}

function roxy_eb_repo_insert_block($data) {
    global $wpdb;
    $table = roxy_eb_table_blocks();
    $now = roxy_eb_now_mysql();
    $defaults = [
        'created_at' => $now,
        'updated_at' => $now,
        'type' => 'manual_event',
        'title' => '',
        'visibility' => 'private',
        'note' => null,
        'start_at' => $now,
        'end_at' => $now,
        'created_by' => get_current_user_id() ?: null,
    ];
    $row = array_merge($defaults, $data);
    return roxy_eb_reservation_run(static function ($guard) use ($table, $row) {
        $valid = roxy_eb_reservation_validate_block($row);
        if (is_wp_error($valid)) return $valid;
        return $guard->insert($table, $row);
    });
}

function roxy_eb_repo_update_block($id, $data) {
    global $wpdb;
    $table = roxy_eb_table_blocks();
    $data['updated_at'] = roxy_eb_now_mysql();
    return roxy_eb_reservation_run(static function ($guard) use ($wpdb, $table, $id, $data) {
        $before = $guard->row($wpdb->prepare("SELECT * FROM `$table` WHERE id=%d FOR UPDATE", (int) $id));
        if (!$before) return new WP_Error('block_missing', 'Blocked event no longer exists.');
        $valid = roxy_eb_reservation_validate_block(array_merge($before, $data));
        if (is_wp_error($valid)) return $valid;
        $guard->update($table, (int) $id, $data);
        return true;
    });
}

function roxy_eb_repo_delete_block($id) {
    global $wpdb;
    $table = roxy_eb_table_blocks();
    return roxy_eb_reservation_run(static function ($guard) use ($table, $id) { $guard->delete($table, (int) $id); return true; });
}

function roxy_eb_repo_list_blocks_in_range($start_mysql, $end_mysql) {
    global $wpdb;
    $table = roxy_eb_table_blocks();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table
         WHERE start_at < %s AND end_at > %s
         ORDER BY start_at ASC",
        $end_mysql, $start_mysql
    ), ARRAY_A);
    if ($wpdb->last_error || !is_array($rows)) return new WP_Error('reservation_read', 'Blocked-event availability is temporarily unavailable.');
    return $rows ?: [];
}

function roxy_eb_repo_insert_sling_log($data) {
    global $wpdb;
    $table = roxy_eb_table_sling_logs();
    $now = roxy_eb_now_mysql();

    $row = [
        'created_at' => $now,
        'booking_id' => isset($data['booking_id']) ? intval($data['booking_id']) : null,
        'action' => sanitize_text_field($data['action'] ?? ''),
        'endpoint' => sanitize_text_field($data['endpoint'] ?? ''),
        'http_code' => isset($data['http_code']) ? intval($data['http_code']) : null,
        'message' => isset($data['message']) ? wp_strip_all_tags((string)$data['message']) : null,
        'request_json' => isset($data['request_json']) ? (string)$data['request_json'] : null,
        'response_body' => isset($data['response_body']) ? (string)$data['response_body'] : null,
    ];

    foreach (['request_json','response_body'] as $k) {
        if (!empty($row[$k])) {
            $row[$k] = preg_replace('/Authorization\s*[:=]\s*[^"\s]+/i', 'Authorization: [REDACTED]', $row[$k]);
            $row[$k] = substr((string) $row[$k], 0, 65535);
        }
    }

    $ok = $wpdb->insert($table, $row);
    if (!$ok) return new WP_Error('db_insert_failed', $wpdb->last_error);
    return intval($wpdb->insert_id);
}

function roxy_eb_repo_list_sling_logs($limit = 200, $booking_id = 0) {
    global $wpdb;
    $table = roxy_eb_table_sling_logs();
    $limit = max(1, min(500, intval($limit)));
    $booking_id = intval($booking_id);
    $wpdb->last_error = '';

    if ($booking_id > 0) {
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM $table WHERE booking_id=%d ORDER BY id DESC LIMIT %d", $booking_id, $limit),
            ARRAY_A
        );
    } else {
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM $table ORDER BY id DESC LIMIT %d", $limit),
            ARRAY_A
        );
    }

    if ($wpdb->last_error !== '' || !is_array($rows)) {
        return new WP_Error('sling_logs_read_failed', 'Sling Logs are temporarily unavailable because the database read failed.');
    }
    return $rows;
}

function roxy_eb_repo_prune_old_sling_logs($days = null) {
    global $wpdb;
    $table = roxy_eb_table_sling_logs();
    $days = $days === null ? (defined('ROXY_EB_SLING_LOG_RETENTION_DAYS') ? ROXY_EB_SLING_LOG_RETENTION_DAYS : 180) : max(1, (int) $days);
    $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

    return $wpdb->query(
        $wpdb->prepare("DELETE FROM $table WHERE created_at < %s", $cutoff)
    );
}
