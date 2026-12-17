<?php
namespace RoxySuite;

if (!defined('ABSPATH')) exit;

/**
 * Roxy Suite Health Check
 *
 * run_structural() — lightweight checks run on page load (tables, CPTs, options, plugin deps)
 * run_full()       — full suite including live data queries and Sling HTTP ping; called via AJAX
 *
 * Each module card includes an enable/disable toggle (except Core).
 * Disabled modules show a grey badge and skip all health checks.
 */
class Health {

    const PASS = 'pass';
    const WARN = 'warn';
    const FAIL = 'fail';

    // ── AJAX handler ────────────────────────────────────────────────────────────

    public static function ajax_run_tests(): void {
        check_ajax_referer('roxy_suite_run_tests', 'nonce');
        if (!roxy_suite_user_can_access_admin()) {
            wp_send_json_error('Insufficient permissions', 403);
        }

        $start   = microtime(true);
        $modules = self::run_full();
        $elapsed = round((microtime(true) - $start) * 1000);

        wp_send_json_success([
            'modules'    => $modules,
            'elapsed_ms' => $elapsed,
        ]);
    }

    // ── Public entry points ─────────────────────────────────────────────────────

    /** Structural checks only — fast, safe for page load. */
    public static function run_structural(): array {
        return [
            self::module_core_structural(),
            self::module_show_tickets_structural(),
            self::module_requested_showings_structural(),
            self::module_will_call_structural(),
            self::module_member_check_structural(),
            self::module_event_booking_structural(),
            self::module_arcade_structural(),
            self::module_grosses_structural(),
            self::module_inventory_structural(),
            self::module_social_structural(),
            self::module_advertising_structural(),
        ];
    }

    private static function module_advertising_structural(): array {
        $link = admin_url('admin.php?page=roxy-advertising');
        if (!self::module_enabled('advertising')) return self::module('Advertising', $link, [], 'advertising');
        return self::module('Advertising', $link, [
            self::item('WooCommerce billing', class_exists('WooCommerce') ? 'Available' : 'Unavailable', class_exists('WooCommerce') ? self::PASS : self::WARN),
            self::item('Advertiser records', post_type_exists('roxy_advertiser') ? 'Registered' : 'Missing', post_type_exists('roxy_advertiser') ? self::PASS : self::FAIL),
            self::item('Daily advertising check', wp_next_scheduled('roxy_advertising_daily') ? 'Scheduled' : 'Missing', wp_next_scheduled('roxy_advertising_daily') ? self::PASS : self::WARN),
        ], 'advertising');
    }

    /** Full suite — structural + live data/network checks. Run on demand only. */
    public static function run_full(): array {
        $modules = self::run_structural();

        // Merge functional items into each module by key (name), skip disabled modules
        $functional = [
            'Core / Environment' => self::functional_core(),
            'Show Tickets'       => self::functional_show_tickets(),
            'Requested Showings' => self::functional_requested_showings(),
            'Event Booking'      => self::functional_event_booking(),
            'Will Call'          => self::functional_will_call(),
            'Arcade'             => self::functional_arcade(),
            'Grosses'            => self::functional_grosses(),
            'Inventory'          => self::functional_inventory(),
            'Social Publisher'   => self::functional_social(),
        ];

        foreach ($modules as &$mod) {
            // Skip functional checks for disabled modules
            if (!($mod['enabled'] ?? true)) continue;

            $extra = $functional[$mod['name']] ?? [];
            if ($extra) {
                $mod['items'] = array_merge($mod['items'], $extra);
                // Recompute overall
                $mod['overall'] = self::PASS;
                foreach ($mod['items'] as $item) {
                    if ($item['status'] === self::FAIL) { $mod['overall'] = self::FAIL; break; }
                    if ($item['status'] === self::WARN)   $mod['overall'] = self::WARN;
                }
            }
        }
        unset($mod);

        return $modules;
    }

    // ── Structural module checks ────────────────────────────────────────────────

    private static function module_core_structural(): array {
        $php_ok = version_compare(PHP_VERSION, '8.0', '>=');
        $wp_ok  = version_compare(get_bloginfo('version'), '6.0', '>=');
        $wc_ok  = class_exists('WooCommerce');
        $as_ok  = class_exists('ActionScheduler') || function_exists('as_enqueue_async_action');
        $storage = Compatibility::order_storage_status();

        // Core has no toggle key — it is always enabled
        return self::module('Core / Environment', null, [
            self::item('PHP version', PHP_VERSION,
                $php_ok ? self::PASS : self::FAIL, $php_ok ? '' : 'Requires PHP 8.0+'),
            self::item('WordPress version', get_bloginfo('version'),
                $wp_ok ? self::PASS : self::WARN, $wp_ok ? '' : 'Recommend WP 6.0+'),
            self::item('WooCommerce', $wc_ok ? 'Active' : 'Not found',
                $wc_ok ? self::PASS : self::FAIL, $wc_ok ? '' : 'WooCommerce is required'),
            self::item('Action Scheduler', $as_ok ? 'Available' : 'Not found',
                $as_ok ? self::PASS : self::WARN, $as_ok ? '' : 'Required by Event Booking'),
            self::item('WooCommerce order storage', $storage['value'], $storage['status'], $storage['message']),
        ]);
    }

    private static function module_show_tickets_structural(): array {
        if (!self::module_enabled('show_tickets')) {
            return self::module('Show Tickets', admin_url('admin.php?page=roxy-show-tickets'), [], 'show_tickets');
        }

        $cpt_showing  = post_type_exists('roxy_showing');
        $cpt_ticket   = post_type_exists('roxy_ticket');
        $has_settings = get_option('roxy_st_settings') !== false;

        return self::module('Show Tickets', admin_url('admin.php?page=roxy-show-tickets'), [
            self::item('roxy_showing CPT', $cpt_showing ? 'Registered' : 'Missing',
                $cpt_showing ? self::PASS : self::FAIL),
            self::item('roxy_ticket CPT', $cpt_ticket ? 'Registered' : 'Missing',
                $cpt_ticket ? self::PASS : self::FAIL),
            self::item('Settings', $has_settings ? 'Saved' : 'Using defaults', self::PASS),
        ], 'show_tickets');
    }

    private static function module_will_call_structural(): array {
        if (!self::module_enabled('will_call')) {
            return self::module('Will Call', admin_url('admin.php?page=roxy-will-call'), [], 'will_call');
        }

        global $wpdb;
        $table  = $wpdb->prefix . 'roxy_will_call_checkins';
        return self::module('Will Call', admin_url('admin.php?page=roxy-will-call'), [
            self::table_item($table, $table, 'Reactivate plugin to rebuild'),
        ], 'will_call');
    }

    private static function module_requested_showings_structural(): array {
        if (!self::module_enabled('requested_showings')) {
            return self::module('Requested Showings', admin_url('admin.php?page=roxy-requested-showings'), [], 'requested_showings');
        }

        global $wpdb;
        $table = $wpdb->prefix . 'roxy_requested_showing_backings';
        $cpt = post_type_exists('roxy_req_showing');
        $cron = (bool) wp_next_scheduled('roxy_rs_daily_review');

        return self::module('Requested Showings', admin_url('admin.php?page=roxy-requested-showings'), [
            self::item('roxy_req_showing CPT', $cpt ? 'Registered' : 'Missing', $cpt ? self::PASS : self::FAIL),
            self::table_item($table, $table),
            self::item('Daily review cron', $cron ? 'Scheduled' : 'Missing', $cron ? self::PASS : self::WARN),
        ], 'requested_showings');
    }

    private static function module_member_check_structural(): array {
        if (!self::module_enabled('sub_check')) {
            return self::module('Member Check', admin_url('admin.php?page=roxy-scan-log'), [], 'sub_check');
        }

        global $wpdb;
        $table  = $wpdb->prefix . 'roxy_member_scans';

        // /member-check/ is a custom rewrite rule, not a real WP page
        $rules   = get_option('rewrite_rules', []);
        $rule_ok = is_array($rules) && isset($rules['^member-check/?$']);

        $wcs = class_exists('WC_Subscriptions') || class_exists('WC_Subscriptions_Manager');

        return self::module('Member Check', admin_url('admin.php?page=roxy-scan-log'), [
            self::table_item($table, $table),
            self::item('/member-check/ rewrite rule', $rule_ok ? 'Active' : 'Missing',
                $rule_ok ? self::PASS : self::FAIL,
                $rule_ok ? '' : 'Go to Settings → Permalinks and click Save Changes to flush rewrite rules'),
            self::item('WooCommerce Subscriptions', $wcs ? 'Active' : 'Not found',
                $wcs ? self::PASS : self::WARN,
                $wcs ? '' : 'Required for subscription lookups'),
        ], 'sub_check');
    }

    private static function module_event_booking_structural(): array {
        if (!self::module_enabled('event_booking')) {
            return self::module('Event Booking', admin_url('admin.php?page=roxy-event-booking'), [], 'event_booking');
        }

        global $wpdb;
        $t_b  = $wpdb->prefix . 'roxy_event_bookings';
        $t_bl = $wpdb->prefix . 'roxy_event_blocks';
        $t_l  = $wpdb->prefix . 'roxy_event_sling_logs';
        $health_cron = defined('ROXY_EB_HEALTH_CHECK_HOOK') ? wp_next_scheduled(ROXY_EB_HEALTH_CHECK_HOOK) : false;

        $settings    = function_exists('roxy_eb_get_settings') ? roxy_eb_get_settings() : [];
        $sling_mode  = $settings['sling_mode'] ?? 'disabled';
        $product_id  = (int) ($settings['booking_product_id'] ?? 0);
        $product_ok  = $product_id > 0 && get_post($product_id) instanceof \WP_Post;

        return self::module('Event Booking', admin_url('admin.php?page=roxy-event-booking'), [
            self::table_item($t_b, $t_b),
            self::table_item($t_bl, $t_bl),
            self::table_item($t_l, $t_l),
            self::item('Sling mode', ucfirst($sling_mode),
                $sling_mode === 'disabled' ? self::WARN : self::PASS,
                $sling_mode === 'disabled' ? 'Sling scheduling is off' : ''),
            self::item('Booking product', $product_ok ? "ID $product_id" : ($product_id > 0 ? "ID $product_id (not found)" : 'Not set'),
                $product_ok ? self::PASS : self::WARN,
                $product_ok ? '' : 'Set a booking product ID in EB Settings'),
            self::item('Daily booking health check', $health_cron ? 'Scheduled' : 'Missing', $health_cron ? self::PASS : self::WARN,
                $health_cron ? '' : 'Reactivate the plugin to schedule the daily check'),
            self::event_booking_monitor_result(),
        ], 'event_booking');
    }

    /** Surface the saved daily monitor outcome only; never execute the monitor here. */
    private static function event_booking_monitor_result(): array {
        $result = get_option('roxy_eb_health_last_result', null);
        if (!is_array($result) || !isset($result['checked_at']) || !is_string($result['checked_at']) || $result['checked_at'] === '') {
            return self::item('Last daily booking monitor', 'No valid result recorded', self::WARN,
                'The scheduled monitor has not recorded a completed check.');
        }

        $timezone = wp_timezone();
        $checked = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $result['checked_at'], $timezone);
        $parse = \DateTimeImmutable::getLastErrors();
        if (!$checked || ($parse !== false && ($parse['warning_count'] > 0 || $parse['error_count'] > 0))
            || $checked->format('Y-m-d H:i:s') !== $result['checked_at']) {
            return self::item('Last daily booking monitor', 'Invalid check timestamp', self::WARN,
                'The stored monitor result needs review; no check was rerun.');
        }

        $now = new \DateTimeImmutable('now', $timezone);
        $age = $now->getTimestamp() - $checked->getTimestamp();
        if ($age < 0) {
            return self::item('Last daily booking monitor', $result['checked_at'] . ' (future timestamp)', self::WARN,
                'The stored check time is ahead of the site clock.');
        }
        if ($age > 36 * HOUR_IN_SECONDS) {
            return self::item('Last daily booking monitor', $result['checked_at'] . ' (stale)', self::WARN,
                'No daily monitor result was recorded in the last 36 hours.');
        }
        if (!array_key_exists('ok', $result) || !is_bool($result['ok']) || !is_array($result['errors'] ?? null)) {
            return self::item('Last daily booking monitor', $result['checked_at'] . ' (invalid result)', self::WARN,
                'The stored monitor outcome is incomplete.');
        }
        if (!$result['ok'] || $result['errors']) {
            $error_count = count($result['errors']);
            return self::item('Last daily booking monitor', sprintf('Failed at %s (%d recorded error(s))', $result['checked_at'], $error_count), self::FAIL,
                'The saved monitor reported a problem. Review Event Booking configuration and the monitor result.');
        }

        return self::item('Last daily booking monitor', $result['checked_at'] . ' — passed', self::PASS);
    }

    private static function module_arcade_structural(): array {
        if (!self::module_enabled('arcade')) {
            return self::module('Arcade', admin_url('admin.php?page=roxy-arcade-settings'), [], 'arcade');
        }

        global $wpdb;
        $table           = $wpdb->prefix . 'roxy_arcade_scores';
        $rewards_enabled = (bool) get_option('roxy_arcade_rewards_enabled', 0);
        $cron            = (bool) wp_next_scheduled('roxy_arcade_monthly_award');

        return self::module('Arcade', admin_url('admin.php?page=roxy-arcade-settings'), [
            self::table_item($table, $table),
            self::item('Monthly award cron',
                $cron ? 'Scheduled' : ($rewards_enabled ? 'Not scheduled' : 'Not needed (rewards off)'),
                (!$cron && $rewards_enabled) ? self::WARN : self::PASS,
                (!$cron && $rewards_enabled) ? 'Reactivate plugin to reschedule' : ''),
        ], 'arcade');
    }

    private static function module_grosses_structural(): array {
        if (!self::module_enabled('grosses')) {
            return self::module('Grosses', admin_url('admin.php?page=roxy-grosses'), [], 'grosses');
        }

        global $wpdb;
        $t_reports = $wpdb->prefix . 'roxy_grosses_reports';
        $t_logs = $wpdb->prefix . 'roxy_grosses_logs';

        $settings       = get_option('roxy_grosses_settings', []);
        $has_token      = !empty($settings['square_access_token']);
        $sched_enabled  = ($settings['schedule_enabled'] ?? '0') === '1';
        $advertiser_enabled = ($settings['advertiser_schedule_enabled'] ?? '0') === '1';
        $report_hook = class_exists('\\RoxyGrosses\\Scheduler') ? \RoxyGrosses\Scheduler::report_hook() : 'roxy_grosses_scheduled_send';
        $advertiser_hook = class_exists('\\RoxyGrosses\\Scheduler') ? \RoxyGrosses\Scheduler::advertiser_hook() : 'roxy_grosses_monthly_advertiser_send';
        $report_cron = class_exists('\\RoxyGrosses\\Scheduler')
            ? (bool) \RoxyGrosses\Scheduler::scheduled_time_local($report_hook)
            : wp_next_scheduled($report_hook);
        $advertiser_cron = wp_next_scheduled($advertiser_hook);
        $closed_day = class_exists('\\RoxyGrosses\\Scheduler')
            ? \RoxyGrosses\Scheduler::closed_day_refresh_health()
            : ['status' => 'idle', 'date' => '', 'attempt' => 0];
        $closed_day_status = (string) ($closed_day['status'] ?? 'idle');
        $closed_day_label = $closed_day_status === 'idle' ? 'No refresh pending' : ucfirst($closed_day_status) . ' — ' . (string) ($closed_day['date'] ?? 'unknown date');
        $closed_day_health = self::item(
            'Closed-day refresh',
            $closed_day_label,
            $closed_day_status === 'failed' ? self::WARN : ($closed_day_status === 'unscheduled' ? self::FAIL : self::PASS),
            $closed_day_status === 'failed' ? (string) ($closed_day['message'] ?? 'Bounded retries exhausted; manager attention is required.') : ($closed_day_status === 'unscheduled' ? 'A durable refresh is pending but no dated cron event is registered.' : '')
        );

        return self::module('Grosses', admin_url('admin.php?page=roxy-grosses'), [
            self::table_item($t_reports, $t_reports, 'Reactivate plugin to create table'),
            self::table_item($t_logs, $t_logs, 'Reactivate plugin to create table'),
            self::item('Square access token', $has_token ? 'Configured' : 'Not set',
                $has_token ? self::PASS : self::WARN,
                $has_token ? '' : 'Add a Square token in Grosses → Settings'),
            self::item('Auto-send schedule', $sched_enabled ? 'Enabled (daily at configured time)' : 'Disabled',
                $sched_enabled ? self::PASS : self::WARN,
                $sched_enabled ? '' : 'Auto-send is off — configure in Grosses → Settings'),
            self::item('Daily grosses cron', $report_cron ? 'Scheduled' : ($sched_enabled ? 'Missing' : 'Not needed'),
                $report_cron ? self::PASS : ($sched_enabled ? self::FAIL : self::PASS),
                $report_cron ? '' : ($sched_enabled ? 'Automatic grosses are enabled, but the cron hook is not registered.' : '')),
            self::item('Monthly advertiser cron', $advertiser_cron ? 'Scheduled' : ($advertiser_enabled ? 'Missing' : 'Not needed'),
                $advertiser_cron ? self::PASS : ($advertiser_enabled ? self::FAIL : self::PASS),
                $advertiser_cron ? '' : ($advertiser_enabled ? 'Monthly advertiser sends are enabled, but the cron hook is not registered.' : '')),
            $closed_day_health,
            self::advertiser_monthly_freshness($settings, get_option('roxy_grosses_last_advertiser_month', ''), null),
        ], 'grosses');
    }

    /** Check the saved advertiser completion marker without running the job. */
    private static function advertiser_monthly_freshness(array $settings, $completed_month, ?\DateTimeImmutable $now = null): array {
        if (($settings['advertiser_schedule_enabled'] ?? '0') !== '1') {
            return self::item('Monthly advertiser completion', 'Not needed (disabled)', self::PASS);
        }

        try {
            $timezone_name = class_exists('\\RoxyGrosses\\Settings')
                ? \RoxyGrosses\Settings::get_report_timezone()
                : (function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC');
            $timezone = new \DateTimeZone($timezone_name);
            $now = ($now ?? new \DateTimeImmutable('now', $timezone))->setTimezone($timezone);
            $day = max(1, min(31, (int) ($settings['advertiser_schedule_day'] ?? 1)));
            $time = (string) ($settings['advertiser_schedule_time'] ?? '09:00');
            if (!preg_match('/^(\d{2}):(\d{2})$/', $time, $matches) || (int) $matches[1] > 23 || (int) $matches[2] > 59) {
                throw new \RuntimeException('Invalid advertiser schedule time.');
            }

            $due_day = min($day, (int) $now->format('t'));
            $due = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), $due_day)
                ->setTime((int) $matches[1], (int) $matches[2], 0);
            $due_passed = $now >= $due;
            $expected = $due_passed
                ? $now->modify('first day of last month')->format('Y-m')
                : $now->modify('first day of -2 months')->format('Y-m');

            if (!is_string($completed_month) || $completed_month === '') {
                return self::item('Monthly advertiser completion', 'Never', $due_passed ? self::WARN : self::PASS,
                    $due_passed ? "No completion is recorded; expected {$expected}." : 'The first scheduled completion is still pending.');
            }
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $completed_month)
                || $completed_month > $now->format('Y-m') || $completed_month > $expected) {
                return self::item('Monthly advertiser completion', $completed_month, self::WARN, 'The saved month is malformed or later than the expected cycle.');
            }
            if ($completed_month !== $expected) {
                return self::item('Monthly advertiser completion', $completed_month, self::WARN, "Expected completed month {$expected}.");
            }
            return self::item('Monthly advertiser completion', $completed_month, self::PASS, 'A marker exists for the expected month; delivery is not independently verified.');
        } catch (\Throwable $error) {
            return self::item('Monthly advertiser completion', 'Unavailable', self::WARN, 'Could not validate the monthly schedule or completion marker.');
        }
    }

    // ── Functional checks (on-demand only) ─────────────────────────────────────

    private static function module_inventory_structural(): array {
        $link = admin_url('admin.php?page=roxy-inventory');
        if (!self::module_enabled('inventory')) return self::module('Inventory', $link, [], 'inventory');
        global $wpdb;
        $items = [];
        foreach (['products', 'vendors', 'orders', 'runs'] as $suffix) {
            $table = $wpdb->prefix . 'roxy_inventory_' . $suffix;
            $items[] = self::table_item($table, $table);
        }
        $enabled = (get_option('roxy_inventory_settings', [])['schedule_enabled'] ?? '1') === '1';
        $scheduled = wp_next_scheduled('roxy_inventory_nightly_pull');
        $items[] = self::item('Nightly pull cron', $scheduled ? 'Scheduled' : ($enabled ? 'Missing' : 'Disabled'),
            !$enabled || $scheduled ? self::PASS : self::FAIL);
        return self::module('Inventory', $link, $items, 'inventory');
    }

    private static function module_social_structural(): array {
        $link = admin_url('admin.php?page=roxy-social-posts');
        if (!self::module_enabled('social_publisher')) return self::module('Social Publisher', $link, [], 'social_publisher');
        global $wpdb;
        $table = $wpdb->prefix . 'roxy_social_posts';
        $items = [self::table_item($table, $table)];
        foreach (['roxy_social_publish_due', 'roxy_social_cleanup'] as $hook) {
            $scheduled = wp_next_scheduled($hook);
            $items[] = self::item($hook, $scheduled ? 'Scheduled' : 'Missing', $scheduled ? self::PASS : self::WARN);
        }
        return self::module('Social Publisher', $link, $items, 'social_publisher');
    }

    private static function functional_inventory(): array {
        if (!self::module_enabled('inventory')) return [];
        global $wpdb;
        $table = $wpdb->prefix . 'roxy_inventory_runs';
        try {
            $table_exists = self::table_exists($table);
            if ($wpdb->last_error !== '') throw new \RuntimeException('Inventory run table could not be checked.');
            if (!$table_exists) return [];
            if (!class_exists('\\RoxyInventory\\Store')) throw new \RuntimeException('Inventory run reader is unavailable.');
            $latest = \RoxyInventory\Store::latest_run('pull');
            $success = $wpdb->get_var("SELECT created_at FROM $table WHERE run_type='pull' AND status='success' ORDER BY id DESC LIMIT 1");
            if ($wpdb->last_error !== '') throw new \RuntimeException('Inventory success history could not be read.');
            $valid_stamp = static function ($value): bool {
                if (!is_string($value)) return false;
                $stamp = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, wp_timezone());
                $errors = \DateTimeImmutable::getLastErrors();
                return $stamp && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))
                    && $stamp->format('Y-m-d H:i:s') === $value && $stamp->getTimestamp() <= time();
            };
            if ($success !== null && !$valid_stamp($success)) throw new \RuntimeException('Inventory success timestamp is invalid.');
            if ($latest !== null && (!is_array($latest) || !$valid_stamp($latest['created_at'] ?? null) || !is_string($latest['status'] ?? null))) throw new \RuntimeException('Inventory run record is invalid.');
        } catch (\Throwable $error) {
            return [
                self::item('Last inventory pull', 'Run history unavailable', self::WARN, 'Run history could not be verified; no empty-history conclusion was made.'),
                self::item('Last successful inventory pull', 'Unavailable', self::WARN, 'Check inventory run-history storage before relying on freshness status.'),
            ];
        }
        $enabled = (get_option('roxy_inventory_settings', [])['schedule_enabled'] ?? '1') === '1';
        $stale = false;
        if ($success) {
            try { $stale = time() - (new \DateTimeImmutable($success, wp_timezone()))->getTimestamp() > 36 * HOUR_IN_SECONDS; }
            catch (\Exception $e) { $stale = true; }
        }
        return [
            self::item('Last inventory pull', $latest ? $latest['created_at'] . ' — ' . $latest['status'] : 'No runs recorded',
                $latest && $latest['status'] === 'success' ? self::PASS : self::WARN),
            self::item('Last successful inventory pull', $success ?: 'None recorded',
                $enabled && (!$success || $stale) ? self::WARN : self::PASS,
                $enabled && (!$success || $stale) ? 'Automatic pulls are enabled, but no success was recorded in the last 36 hours. No email is sent by this diagnostic.' : ''),
        ];
    }

    private static function functional_social(): array {
        if (!self::module_enabled('social_publisher')) return [];
        global $wpdb;
        $table = $wpdb->prefix . 'roxy_social_posts';
        try {
            $wpdb->last_error = '';
            $table_exists = self::table_exists($table);
            if ($wpdb->last_error !== '') {
                return [self::item('Social job checks', 'Unavailable', self::WARN, 'Could not verify the Social Publisher table because the database read failed.')];
            }
            // Structural health reports a missing table as an error; do not duplicate it here.
            if (!$table_exists) return [];

            $read_count = static function (string $sql) use ($wpdb): ?int {
                $wpdb->last_error = '';
                $value = $wpdb->get_var($sql);
                if ($wpdb->last_error !== '') return null;
                if (is_int($value)) return $value >= 0 ? $value : null;
                if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)) return null;
                $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                return $count === false ? null : $count;
            };

            $failed = $read_count("SELECT COUNT(*) FROM $table WHERE status='failed'");
            if ($failed === null) throw new \RuntimeException('Failed-job count was not readable.');
            $overdue = $read_count($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status IN ('approved','publishing') AND scheduled_for < %s", wp_date('Y-m-d H:i:s', time() - HOUR_IN_SECONDS)));
            if ($overdue === null) throw new \RuntimeException('Overdue-job count was not readable.');
        } catch (\Throwable $error) {
            return [
                self::item('Failed social jobs', 'Unavailable', self::WARN, 'The Social Publisher count could not be verified because a database read failed or returned an invalid count.'),
                self::item('Social jobs overdue by over an hour', 'Unavailable', self::WARN, 'The Social Publisher count could not be verified because a database read failed or returned an invalid count.'),
            ];
        }
        return [
            self::item('Failed social jobs', (string) $failed, $failed ? self::WARN : self::PASS, $failed ? 'Review failed drafts; do not blindly republish an ambiguous provider result.' : ''),
            self::item('Social jobs overdue by over an hour', (string) $overdue, $overdue ? self::WARN : self::PASS),
        ];
    }

    private static function functional_core(): array {
        $items = [];

        if (class_exists('WooCommerce') && WC()->payment_gateways()) {
            $gateways = WC()->payment_gateways()->payment_gateways();
            $enabled  = array_filter($gateways, fn($g) => $g->enabled === 'yes');
            $count    = count($enabled);
            $names    = implode(', ', array_map(fn($g) => $g->get_title(), $enabled));
            $items[]  = self::item(
                'WC payment gateways',
                $count > 0 ? "$count enabled ($names)" : '0 enabled',
                $count > 0 ? self::PASS : self::FAIL,
                $count > 0 ? '' : 'No payment gateways active — ticket purchases will fail'
            );

            $checkout_id = wc_get_page_id('checkout');
            $items[] = self::item(
                'WC checkout page',
                $checkout_id > 0 ? "ID $checkout_id" : 'Not set',
                $checkout_id > 0 ? self::PASS : self::WARN,
                $checkout_id > 0 ? '' : 'WooCommerce checkout page is not configured'
            );
        }

        return $items;
    }

    private static function functional_show_tickets(): array {
        if (!self::module_enabled('show_tickets')) return [];

        global $wpdb;
        $items = [];

        try {
            $wpdb->last_error = '';
            $now  = wp_date('Y-m-d\TH:i', null, wp_timezone());
            $upcoming = get_posts([
                'post_type'      => 'roxy_showing',
                'post_status'    => 'publish',
                'posts_per_page' => 10,
                'meta_key'       => '_roxy_start',
                'meta_value'     => $now,
                'meta_compare'   => '>=',
                'orderby'        => 'meta_value',
                'order'          => 'ASC',
            ]);
            if ($wpdb->last_error !== '' || !is_array($upcoming)) {
                throw new \RuntimeException('Upcoming show query could not be verified.');
            }
        } catch (\Throwable $error) {
            return [self::item('Upcoming shows', 'Unavailable', self::WARN,
                'The published-show query could not be verified; this is not an empty schedule.')];
        }

        $count   = count($upcoming);
        $items[] = self::item(
            'Upcoming shows',
            $count > 0 ? "$count published" : 'None found',
            $count > 0 ? self::PASS : self::WARN,
            $count > 0 ? '' : 'No upcoming shows are published'
        );

        if ($count > 0) {
            $next_id      = (int) $upcoming[0]->ID;
            $next_title   = get_the_title($next_id);
            $has_product  = (bool) get_post_meta($next_id, '_roxy_pid_adult', true);

            $items[] = self::item(
                'Next show has ticket products',
                $has_product ? "Yes ($next_title)" : "No — $next_title",
                $has_product ? self::PASS : self::FAIL,
                $has_product ? '' : 'Save the showing to auto-generate ticket products'
            );

            if ($has_product && class_exists('\RoxyST\Sales')) {
                try {
                    $sold = \RoxyST\Sales::sold_qty_for_showing($next_id);
                    if (!is_int($sold) || $sold < 0 || $sold === PHP_INT_MAX) {
                        throw new \RuntimeException('Ticket sales count could not be verified.');
                    }
                } catch (\Throwable $error) {
                    $items[] = self::item('Tickets sold (next show)', 'Unavailable', self::WARN,
                        'The ticket sales query could not be verified; this is not a ticket count.');
                    return $items;
                }
                $items[] = self::item(
                    'Tickets sold (next show)',
                    "$sold sold — $next_title",
                    self::PASS
                );
            }
        }

        return $items;
    }

    private static function functional_event_booking(): array {
        if (!self::module_enabled('event_booking')) return [];

        global $wpdb;
        $items = [];

        if (!function_exists('roxy_eb_table_bookings')) return $items;

        $table = roxy_eb_table_bookings();
        try {
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $raw_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE status IN ('confirmed','pending','pending_invoice') AND doors_open_at >= %s",
                current_time('mysql')
            ));
            if ($wpdb->last_error !== '' || !(is_int($raw_count) || is_string($raw_count))
                || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $raw_count)) {
                throw new \RuntimeException('Upcoming booking count could not be verified.');
            }
            $count = filter_var($raw_count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($count === false) throw new \RuntimeException('Upcoming booking count is outside the supported range.');
        } catch (\Throwable $error) {
            return [self::item('Upcoming confirmed bookings', 'Unavailable', self::WARN,
                'The booking count could not be verified; this is not a zero-booking result.')];
        }

        $items[] = self::item(
            'Upcoming confirmed bookings',
            $count > 0 ? "$count booking(s)" : 'None',
            $count > 0 ? self::PASS : self::WARN,
            $count > 0 ? '' : 'No upcoming bookings found (may be off-season)'
        );

        // Live Sling ping — only for direct API mode
        if (function_exists('roxy_eb_get_settings') && function_exists('roxy_eb_sling_admin_test_and_resolve')) {
            $settings   = roxy_eb_get_settings();
            $sling_mode = $settings['sling_mode'] ?? 'disabled';

            if ($sling_mode === 'direct') {
                $result  = roxy_eb_sling_admin_test_and_resolve($settings);
                $ok      = !is_wp_error($result);
                $detail  = $ok ? ($result['message'] ?? 'Connected') : $result->get_error_message();
                $items[] = self::item(
                    'Sling API live ping',
                    $detail,
                    $ok ? self::PASS : self::FAIL,
                    $ok ? '' : 'Check Sling token in Event Booking → Settings'
                );
            } elseif ($sling_mode === 'webhook') {
                $items[] = self::item('Sling API', 'Webhook mode — no live ping needed', self::PASS);
            } else {
                $items[] = self::item('Sling API', 'Disabled', self::WARN, 'Sling scheduling is off');
            }
        }

        return $items;
    }

    private static function functional_requested_showings(): array {
        if (!self::module_enabled('requested_showings')) return [];

        $items = [];
        global $wpdb;
        $wpdb->last_error = '';
        $active = get_posts([
            'post_type' => 'roxy_req_showing',
            'post_status' => ['publish', 'draft'],
            'posts_per_page' => -1,
            'meta_query' => [[
                'key' => '_roxy_rs_status',
                'value' => ['active', 'threshold_met', 'pending_review'],
                'compare' => 'IN',
            ]],
        ]);

        $items[] = $wpdb->last_error !== '' || !is_array($active)
            ? self::item('Open requests', 'Read unavailable', self::WARN, 'The request list could not be verified; this is not an empty list.')
            : self::item('Open requests', count($active) > 0 ? count($active) . ' request(s)' : 'None', self::PASS);

        $items[] = self::scheduled_run_item('Daily review', 'roxy_rs_daily_review_last_result', true);

        if (function_exists('roxy_rs_table_backings')) {
            global $wpdb;
            $table = roxy_rs_table_backings();
            $items[] = self::record_count_item('Backing records', $table);
        }

        return $items;
    }

    private static function functional_will_call(): array {
        if (!self::module_enabled('will_call')) return [];

        global $wpdb;
        $table = $wpdb->prefix . 'roxy_will_call_checkins';
        return [self::record_count_item('Check-in records', $table)];
    }

    private static function functional_arcade(): array {
        if (!self::module_enabled('arcade')) return [];

        global $wpdb;
        $table = $wpdb->prefix . 'roxy_arcade_scores';
        return [self::record_count_item('Score records', $table)];
    }

    private static function functional_grosses(): array {
        if (!self::module_enabled('grosses')) return [];

        global $wpdb;
        $t_reports = $wpdb->prefix . 'roxy_grosses_reports';
        $t_logs = $wpdb->prefix . 'roxy_grosses_logs';

        $wpdb->last_error = '';
        $reports_exist = self::table_exists($t_reports);
        if ($wpdb->last_error !== '') {
            return [self::item('Report table', 'Unavailable', self::WARN, 'The saved-report table could not be checked because the database read failed.')];
        }
        if (!$reports_exist) {
            return [self::item('Report table', 'Missing — run activation', self::FAIL)];
        }

        $saved_reports = self::record_count_item('Saved reports', $t_reports);

        $status      = get_option('roxy_grosses_last_report', []);
        $last_date   = is_array($status) && !empty($status['report_date']) ? $status['report_date'] : 'Never';
        $last_mode   = is_array($status) && !empty($status['mode']) ? $status['mode'] : '';
        $settings    = get_option('roxy_grosses_settings', []);
        $sched_enabled = ($settings['schedule_enabled'] ?? '0') === '1';
        $advertiser_enabled = ($settings['advertiser_schedule_enabled'] ?? '0') === '1';
        $report_hook = class_exists('\\RoxyGrosses\\Scheduler') ? \RoxyGrosses\Scheduler::report_hook() : 'roxy_grosses_scheduled_send';
        $advertiser_hook = class_exists('\\RoxyGrosses\\Scheduler') ? \RoxyGrosses\Scheduler::advertiser_hook() : 'roxy_grosses_monthly_advertiser_send';
        $next_local  = class_exists('\\RoxyGrosses\\Scheduler') ? \RoxyGrosses\Scheduler::scheduled_time_local($report_hook) : '';
        $next_advertiser_local = class_exists('\\RoxyGrosses\\Scheduler') ? \RoxyGrosses\Scheduler::scheduled_time_local($advertiser_hook) : '';
        $last_auto_value = get_option('roxy_grosses_last_auto_date', '');
        $last_auto_invalid = !is_string($last_auto_value);
        $last_auto_date = $last_auto_invalid ? '' : trim($last_auto_value);
        $stale_status = self::PASS;
        $stale_detail = $last_auto_invalid ? 'Invalid marker' : ($last_auto_date ?: 'Never');
        $stale_note = '';
        $latest_log_detail = 'No logs found';
        $latest_log_status = self::WARN;
        $latest_log_note = '';

        try {
            $wpdb->last_error = '';
            $logs_exist = self::table_exists($t_logs);
            if ($wpdb->last_error !== '') throw new \RuntimeException('Grosses log table could not be checked.');
            if ($logs_exist) {
                $wpdb->last_error = '';
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $latest_log = $wpdb->get_row("SELECT event_type, mode, success, created_at, message FROM `{$t_logs}` ORDER BY id DESC LIMIT 1", ARRAY_A);
                if ($wpdb->last_error !== '' || (!is_array($latest_log) && $latest_log !== null)) {
                    throw new \RuntimeException('Grosses log history could not be read.');
                }
            }
            if (isset($latest_log)) {
                $required_log_fields = ['event_type', 'mode', 'success', 'created_at', 'message'];
                foreach ($required_log_fields as $field) {
                    if (!array_key_exists($field, $latest_log) || !is_string($latest_log[$field]) && $field !== 'success') {
                        throw new \RuntimeException('Grosses log row is incomplete.');
                    }
                }
                if (!in_array($latest_log['success'], [0, 1, '0', '1'], true)) {
                    throw new \RuntimeException('Grosses log outcome is malformed.');
                }
                $latest_log_detail = trim(sprintf(
                    '%s (%s) at %s',
                    $latest_log['event_type'],
                    $latest_log['mode'],
                    $latest_log['created_at']
                ));
                $latest_log_status = in_array($latest_log['success'], [1, '1'], true) ? self::PASS : self::WARN;
                $latest_log_note = $latest_log['message'];
            }
        } catch (\Throwable $error) {
            $latest_log_detail = 'Log history unavailable';
            $latest_log_status = self::WARN;
            $latest_log_note = 'The latest Grosses log result could not be verified; this is not an empty or successful log history.';
        }

        if ($sched_enabled) {
            if ($last_auto_invalid) {
                $stale_status = self::WARN;
                $stale_note = 'The saved automatic Grosses date is not a valid text date.';
            } elseif ($last_auto_date === '') {
                $stale_status = self::WARN;
                $stale_note = 'Automatic grosses are enabled, but no successful automatic run has been recorded yet.';
            } else {
                try {
                    $timezone = class_exists('\\RoxyGrosses\\Settings')
                        ? new \DateTimeZone(\RoxyGrosses\Settings::get_report_timezone())
                        : wp_timezone();
                    $last_auto = \DateTimeImmutable::createFromFormat('!Y-m-d', $last_auto_date, $timezone);
                    $date_errors = \DateTimeImmutable::getLastErrors();
                    if (!$last_auto || ($date_errors && ($date_errors['warning_count'] || $date_errors['error_count']))
                        || $last_auto->format('Y-m-d') !== $last_auto_date) {
                        throw new \RuntimeException('Automatic Grosses date is invalid.');
                    }
                    $today = new \DateTimeImmutable('today', $timezone);
                    $days = (int) $last_auto->diff($today)->format('%r%a');
                    if ($days < 0) {
                        $stale_status = self::WARN;
                        $stale_note = 'The saved automatic Grosses date is in the future.';
                    } elseif ($days >= 2) {
                        $stale_status = self::FAIL;
                        $stale_note = 'No successful automatic Grosses run is recorded in the last two report days. Check Daily scheduler outcome below to distinguish a failed run from a missing cron event.';
                    }
                } catch (\Throwable $e) {
                    $stale_status = self::WARN;
                    $stale_note = 'Could not interpret the last automatic grosses date.';
                }
            }
        }

        return [
            $saved_reports,
            self::item('Last report', $last_date . ($last_mode ? " ($last_mode)" : ''), self::PASS),
            self::item('Next daily cron', $next_local ?: 'Not scheduled', $next_local ? self::PASS : ($sched_enabled ? self::FAIL : self::PASS), $next_local ? '' : ($sched_enabled ? 'The daily grosses cron hook is missing.' : '')),
            self::item('Next advertiser cron', $next_advertiser_local ?: 'Not scheduled', $next_advertiser_local ? self::PASS : ($advertiser_enabled ? self::FAIL : self::PASS), $next_advertiser_local ? '' : ($advertiser_enabled ? 'The advertiser cron hook is missing.' : '')),
            self::item('Last automatic report date', $stale_detail, $stale_status, $stale_note),
            self::item('Latest log event', $latest_log_detail, $latest_log_status, $latest_log_note),
            self::scheduled_run_item('Daily scheduler outcome', 'roxy_grosses_last_scheduled_sync_result', $sched_enabled),
            self::scheduled_run_item('Advertiser scheduler outcome', 'roxy_grosses_last_advertiser_send_result', $advertiser_enabled),
        ];
    }

    private static function scheduled_run_item(string $label, string $option, bool $enabled, ?\DateTimeImmutable $now = null): array {
        if (!$enabled) return self::item($label, 'Not needed (disabled)', self::PASS);
        $result = get_option($option, null);
        if (!is_array($result) || ($result['version'] ?? null) !== 1) {
            return self::item($label, 'No run outcome recorded', self::WARN, 'No supported scheduler outcome is available.');
        }
        $status = $result['status'] ?? null;
        $started = self::scheduler_utc_time($result['started_at'] ?? null);
        $finished = self::scheduler_utc_time($result['completed_at'] ?? null);
        $now = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!is_string($result['run_id'] ?? null) || trim($result['run_id']) === '' || !$started
            || $started > $now || !in_array($status, ['running', 'completed', 'failed', 'skipped'], true)
            || ($status === 'running' ? ($result['completed_at'] ?? null) !== '' : (!$finished || $finished < $started || $finished > $now))) {
            return self::item($label, 'Outcome unavailable', self::WARN, 'The saved outcome has missing, invalid, or future run evidence.');
        }
        $message = $result['message'] ?? $result['error'] ?? '';
        $message = is_string($message) ? $message : '';
        if ($status === 'failed') return self::item($label, 'Last recorded run failed', self::FAIL, $message);
        if ($now->getTimestamp() - $started->getTimestamp() > 48 * 3600) {
            return self::item($label, 'Last recorded run is stale', self::WARN, 'Started ' . $result['started_at'] . ' UTC; no recent run outcome is recorded.');
        }
        if ($status === 'completed') {
            return self::item($label, 'Reported completion ' . $result['completed_at'] . ' UTC', self::PASS,
                'The worker returned normally; this is not independent verification of email delivery or every downstream write. ' . $message);
        }
        if ($status === 'skipped') return self::item($label, 'Skipped ' . $result['completed_at'] . ' UTC', self::WARN,
            'No work was performed by this invocation. Check the separate completion/freshness markers. ' . $message);
        if ($status === 'running') {
            return self::item($label, 'Run in progress', self::WARN, 'The last run may still be active or may have been interrupted.');
        }
        return self::item($label, 'Outcome unavailable', self::WARN, 'The saved scheduler result is incomplete or unrecognized.');
    }

    private static function scheduler_utc_time($value): ?\DateTimeImmutable {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $value ? $date : null;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    /** SQL failure and malformed results must never become a green zero count. */
    private static function record_count_item(string $label, string $table): array {
        global $wpdb;
        try {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) throw new \RuntimeException('Invalid table identity.');
            $wpdb->last_error = '';
            $exists = self::table_exists($table);
            if ($wpdb->last_error !== '' || !$exists) throw new \RuntimeException('Table unavailable.');
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $count = $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
            if ($wpdb->last_error !== '' || !(is_int($count) || is_string($count))
                || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $count)) throw new \RuntimeException('Count unavailable.');
            return self::item($label, (string) $count . ' total', self::PASS);
        } catch (\Throwable $error) {
            return self::item($label, 'Read unavailable', self::WARN, 'The stored record count could not be verified; this is not zero records.');
        }
    }

    private static function module_enabled(string $key): bool {
        return roxy_suite_module_enabled($key);
    }

    /** Distinguish a verified missing table from a failed existence query. */
    private static function table_item(string $label, string $table, string $missing_note = ''): array {
        global $wpdb;
        try {
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $table)) throw new \RuntimeException('Invalid table identity.');
            $wpdb->last_error = '';
            $exists = self::table_exists($table);
            if ($wpdb->last_error !== '') throw new \RuntimeException('Table existence could not be verified.');
            return $exists
                ? self::item($label, 'Exists', self::PASS)
                : self::item($label, 'Missing', self::FAIL, $missing_note);
        } catch (\Throwable $error) {
            return self::item($label, 'Unavailable', self::WARN, 'The database could not verify whether this table exists.');
        }
    }

    private static function table_exists(string $table): bool {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    private static function item(string $label, string $detail, string $status, string $note = ''): array {
        return compact('label', 'detail', 'status', 'note');
    }

    /**
     * Build a module data struct.
     *
     * @param string      $name   Display name (also used as key in run_full() functional map)
     * @param string|null $link   Optional admin URL for the module settings page
     * @param array       $items  Health check items (empty array for disabled modules)
     * @param string      $key    Module key for toggle ('' = not toggleable, e.g. Core)
     */
    private static function module(string $name, ?string $link, array $items, string $key = ''): array {
        $enabled = $key === '' || self::module_enabled($key);

        if (!$enabled) {
            return [
                'name'    => $name,
                'link'    => $link,
                'items'   => [],
                'overall' => 'disabled',
                'key'     => $key,
                'enabled' => false,
            ];
        }

        $overall = self::PASS;
        foreach ($items as $item) {
            if ($item['status'] === self::FAIL) { $overall = self::FAIL; break; }
            if ($item['status'] === self::WARN)   $overall = self::WARN;
        }

        return [
            'name'    => $name,
            'link'    => $link,
            'items'   => $items,
            'overall' => $overall,
            'key'     => $key,
            'enabled' => true,
        ];
    }

    // ── Render (Dashboard page) ──────────────────────────────────────────────────

    public static function render(): void {
        $modules = self::run_structural();

        $enabled_modules = array_filter($modules, fn($m) => $m['enabled'] ?? true);
        $pass_count = count(array_filter($enabled_modules, fn($m) => $m['overall'] === self::PASS));
        $total      = count($enabled_modules);
        $bar_color  = $pass_count === $total ? '#00a32a' : ($pass_count >= $total / 2 ? '#dba617' : '#d63638');
        $nonce      = wp_create_nonce('roxy_suite_run_tests');
        $tog_nonce  = wp_create_nonce('roxy_suite_toggle_module');
        $ajax_url   = admin_url('admin-ajax.php');
        ?>
        <style>
        .rs-health-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:16px;margin-top:16px}
        .rs-health-card{background:#fff;border:1px solid #dcdcde;border-radius:4px;overflow:hidden}
        .rs-health-card.rs-disabled{opacity:.75}
        .rs-health-card-header{display:flex;align-items:center;justify-content:space-between;padding:12px 16px;border-bottom:1px solid #dcdcde;background:#f9f9f9}
        .rs-health-card-header h3{margin:0;font-size:14px}
        .rs-health-card-header a{text-decoration:none;color:inherit}
        .rs-health-card-header a:hover{text-decoration:underline}
        .rs-header-right{display:flex;align-items:center;gap:8px}
        .rs-health-dot{width:12px;height:12px;border-radius:50%;flex-shrink:0}
        .rs-health-dot.pass{background:#00a32a}.rs-health-dot.warn{background:#dba617}.rs-health-dot.fail{background:#d63638}.rs-health-dot.disabled{background:#8c8f94}
        .rs-disabled-badge{font-size:11px;font-weight:600;color:#8c8f94;text-transform:uppercase;letter-spacing:.5px}
        /* Toggle switch */
        .rs-module-toggle{position:relative;display:inline-block;width:36px;height:20px;flex-shrink:0}
        .rs-module-toggle input{opacity:0;width:0;height:0;position:absolute}
        .rs-toggle-slider{position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background:#ccc;border-radius:20px;transition:.2s}
        .rs-toggle-slider:before{position:absolute;content:"";height:14px;width:14px;left:3px;bottom:3px;background:#fff;border-radius:50%;transition:.2s}
        .rs-module-toggle input:checked + .rs-toggle-slider{background:#00a32a}
        .rs-module-toggle input:checked + .rs-toggle-slider:before{transform:translateX(16px)}
        .rs-module-toggle input:disabled + .rs-toggle-slider{cursor:not-allowed;opacity:.6}
        .rs-health-table{width:100%;border-collapse:collapse;font-size:13px}
        .rs-health-table td{padding:8px 16px;border-bottom:1px solid #f0f0f0;vertical-align:top}
        .rs-health-table tr:last-child td{border-bottom:none}
        .rs-label{color:#3c434a;max-width:200px;word-break:break-all}
        .rs-detail{color:#646970;font-size:12px}
        .rs-note{color:#8c5309;font-size:11px;margin-top:2px}
        .rs-health-icon{font-size:16px;line-height:1}
        .rs-health-bar{display:flex;align-items:center;gap:12px;padding:12px 16px;background:<?php echo esc_attr($bar_color); ?>;color:#fff;border-radius:4px;margin-bottom:4px}
        .rs-health-bar strong{font-size:15px}
        .rs-health-bar span{opacity:.85;font-size:13px}
        .rs-health-actions{display:flex;align-items:center;gap:12px;margin-top:16px}
        .rs-health-timestamp{font-size:12px;color:#646970}
        #rs-run-tests.rs-loading{opacity:.6;pointer-events:none}
        </style>

        <div class="rs-health-bar">
            <strong id="rs-summary-text"><?php echo esc_html("$pass_count / $total modules passed structural diagnostics"); ?></strong>
            <span>Roxy Suite v<?php echo esc_html(ROXY_SUITE_VERSION); ?></span>
        </div>

        <div class="rs-health-actions">
            <button id="rs-run-tests" class="button button-primary">&#9654; Run Diagnostics</button>
            <span class="rs-health-timestamp" id="rs-timestamp"></span>
        </div>

        <div class="rs-health-grid" id="rs-health-grid"
             data-ajax-url="<?php echo esc_attr($ajax_url); ?>"
             data-toggle-nonce="<?php echo esc_attr($tog_nonce); ?>">
            <?php self::render_cards($modules); ?>
        </div>

        <script>
        (function(){
            const btn        = document.getElementById('rs-run-tests');
            const grid       = document.getElementById('rs-health-grid');
            const summary    = document.getElementById('rs-summary-text');
            const timestamp  = document.getElementById('rs-timestamp');
            const ajaxUrl    = grid.dataset.ajaxUrl;
            const togNonce   = grid.dataset.toggleNonce;
            const testNonce  = <?php echo wp_json_encode($nonce); ?>;

            // ── Module toggle ─────────────────────────────────────────────────
            grid.addEventListener('change', function(e) {
                const input = e.target;
                if (!input.classList.contains('rs-toggle-input')) return;

                const module  = input.dataset.module;
                const enabled = input.checked ? '1' : '0';
                input.disabled = true;

                fetch(ajaxUrl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: new URLSearchParams({
                        action: 'roxy_suite_toggle_module',
                        nonce:  togNonce,
                        module: module,
                        enabled: enabled,
                    })
                })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        // Reload so menus + health checks reflect the new state
                        window.location.reload();
                    } else {
                        alert('Toggle failed: ' + (data.data || 'Unknown error'));
                        input.checked  = !input.checked;
                        input.disabled = false;
                    }
                })
                .catch(err => {
                    alert('Request failed: ' + err.message);
                    input.checked  = !input.checked;
                    input.disabled = false;
                });
            });

            // ── Full test run ─────────────────────────────────────────────────
            btn.addEventListener('click', function() {
                btn.textContent = '⏳ Running diagnostics…';
                btn.classList.add('rs-loading');

                fetch(ajaxUrl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: new URLSearchParams({
                        action: 'roxy_suite_run_tests',
                        nonce:  testNonce,
                    })
                })
                .then(r => r.json())
                .then(data => {
                    btn.textContent = '▶ Run Diagnostics';
                    btn.classList.remove('rs-loading');

                    if (!data.success) {
                        alert('Test run failed: ' + (data.data || 'Unknown error'));
                        return;
                    }

                    const modules  = data.data.modules;
                    const elapsed  = data.data.elapsed_ms;
                    const active   = modules.filter(m => m.enabled !== false);
                    const passCount = active.filter(m => m.overall === 'pass').length;

                    summary.textContent = passCount + ' / ' + active.length + ' modules passed diagnostics (not an end-to-end checkout test)';

                    const bar = summary.closest('.rs-health-bar');
                    bar.style.background = passCount === active.length ? '#00a32a'
                        : passCount >= active.length / 2 ? '#dba617' : '#d63638';

                    timestamp.textContent = 'Completed in ' + elapsed + ' ms — ' + new Date().toLocaleTimeString();

                    grid.innerHTML = modules.map(mod => renderCard(mod)).join('');
                })
                .catch(err => {
                    btn.textContent = '▶ Run Diagnostics';
                    btn.classList.remove('rs-loading');
                    alert('Request failed: ' + err.message);
                });
            });

            function icon(status) {
                return status === 'pass' ? '✅' : status === 'warn' ? '⚠️' : '❌';
            }

            function esc(str) {
                const d = document.createElement('div');
                d.textContent = String(str);
                return d.innerHTML;
            }

            function renderCard(mod) {
                const isEnabled = mod.enabled !== false;
                const overall   = mod.overall || 'pass';

                const nameHtml = mod.link
                    ? `<a href="${esc(mod.link)}">${esc(mod.name)} →</a>`
                    : esc(mod.name);

                const dotHtml = isEnabled
                    ? `<span class="rs-health-dot ${esc(overall)}"></span>`
                    : `<span class="rs-disabled-badge">Disabled</span>`;

                const toggleHtml = mod.key
                    ? `<label class="rs-module-toggle" title="${isEnabled ? 'Disable module' : 'Enable module'}">
                           <input type="checkbox" class="rs-toggle-input"
                               data-module="${esc(mod.key)}"
                               ${isEnabled ? 'checked' : ''}>
                           <span class="rs-toggle-slider"></span>
                       </label>`
                    : '';

                let bodyHtml = '';
                if (!isEnabled) {
                    bodyHtml = `<table class="rs-health-table"><tbody>
                        <tr><td colspan="3" style="color:#8c8f94;font-style:italic;padding:12px 16px;">
                            Module disabled — use the toggle to re-enable.
                        </td></tr></tbody></table>`;
                } else {
                    const rows = mod.items.map(item => `
                        <tr>
                            <td style="width:24px;padding-right:4px"><span class="rs-health-icon">${icon(item.status)}</span></td>
                            <td class="rs-label">${esc(item.label)}${item.note ? `<div class="rs-note">${esc(item.note)}</div>` : ''}</td>
                            <td class="rs-detail">${esc(item.detail)}</td>
                        </tr>`).join('');
                    bodyHtml = `<table class="rs-health-table"><tbody>${rows}</tbody></table>`;
                }

                return `
                    <div class="rs-health-card${isEnabled ? '' : ' rs-disabled'}">
                        <div class="rs-health-card-header">
                            <h3>${nameHtml}</h3>
                            <div class="rs-header-right">${dotHtml}${toggleHtml}</div>
                        </div>
                        ${bodyHtml}
                    </div>`;
            }
        })();
        </script>
        <?php
    }

    private static function render_cards(array $modules): void {
        foreach ($modules as $mod):
            $is_enabled = $mod['enabled'] ?? true;
            $overall    = $mod['overall'] ?? self::PASS;
        ?>
            <div class="rs-health-card<?php echo $is_enabled ? '' : ' rs-disabled'; ?>">
                <div class="rs-health-card-header">
                    <h3>
                        <?php if ($mod['link']): ?>
                            <a href="<?php echo esc_url($mod['link']); ?>"><?php echo esc_html($mod['name']); ?> →</a>
                        <?php else: ?>
                            <?php echo esc_html($mod['name']); ?>
                        <?php endif; ?>
                    </h3>
                    <div class="rs-header-right">
                        <?php if ($is_enabled): ?>
                            <span class="rs-health-dot <?php echo esc_attr($overall); ?>"></span>
                        <?php else: ?>
                            <span class="rs-disabled-badge">Disabled</span>
                        <?php endif; ?>
                        <?php if ($mod['key'] !== ''): ?>
                            <label class="rs-module-toggle" title="<?php echo $is_enabled ? 'Disable module' : 'Enable module'; ?>">
                                <input type="checkbox" class="rs-toggle-input"
                                    data-module="<?php echo esc_attr($mod['key']); ?>"
                                    <?php echo $is_enabled ? 'checked' : ''; ?>>
                                <span class="rs-toggle-slider"></span>
                            </label>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!$is_enabled): ?>
                    <table class="rs-health-table"><tbody>
                        <tr><td colspan="3" style="color:#8c8f94;font-style:italic;padding:12px 16px;">
                            Module disabled — use the toggle to re-enable.
                        </td></tr>
                    </tbody></table>
                <?php else: ?>
                    <table class="rs-health-table">
                        <?php foreach ($mod['items'] as $item): ?>
                        <tr>
                            <td style="width:24px;padding-right:4px">
                                <span class="rs-health-icon"><?php
                                    echo match($item['status']) {
                                        self::PASS => '✅', self::WARN => '⚠️', default => '❌'
                                    };
                                ?></span>
                            </td>
                            <td class="rs-label">
                                <?php echo esc_html($item['label']); ?>
                                <?php if ($item['note'] !== ''): ?>
                                    <div class="rs-note"><?php echo esc_html($item['note']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="rs-detail"><?php echo esc_html($item['detail']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </div>
        <?php endforeach;
    }
}
