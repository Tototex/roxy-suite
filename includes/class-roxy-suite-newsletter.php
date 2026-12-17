<?php
namespace RoxySuite;

if (!defined('ABSPATH')) exit;

final class Newsletter {
    private const ACTION = 'roxy_newsletter';
    private const ENABLED = 'roxy_newsletter_enabled';
    private const TEST_EMAIL = 'roxy_newsletter_test_email';
    private const WELCOME = 'Welcome to the Newport Roxy Theater';
    private const CHECKOUT_FIELD = 'roxy_checkout_newsletter';

    public static function init(): void {
        add_shortcode('roxy_newsletter_signup', [self::class, 'form']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
        add_action('admin_post_nopriv_' . self::ACTION, [self::class, 'handle']);
        add_filter('the_content', [self::class, 'tickets_link'], 25);
        add_filter('mailchimp_woocommerce_newsletter_field', [self::class, 'checkout_field']);
        add_action('woocommerce_before_checkout_process', [self::class, 'discard_legacy_checkout_choice'], 0);
        foreach (['wp_ajax_', 'wp_ajax_nopriv_'] as $prefix) {
            add_action($prefix . 'mailchimp_set_user_by_email', [self::class, 'prevent_cart_subscription'], 0);
        }
        add_action('woocommerce_checkout_create_order', [self::class, 'capture_checkout_choice'], 10, 1);
        add_action('woocommerce_order_status_processing', [self::class, 'confirm_checkout_signup'], 30);
        add_action('woocommerce_order_status_completed', [self::class, 'confirm_checkout_signup'], 30);
    }

    public static function checkout_field(string $html): string {
        if (!function_exists('is_checkout') || !is_checkout()) return $html;
        $html = str_replace('mailchimp_woocommerce_newsletter', self::CHECKOUT_FIELD, $html);
        return self::enabled() ? $html . '<small>Confirm by email to join the Roxy newsletter.</small>' : '';
    }

    public static function discard_legacy_checkout_choice(): void {
        // Cached checkout forms must not subscribe a shopper directly.
        unset($_POST['mailchimp_woocommerce_newsletter']);
    }

    public static function prevent_cart_subscription(): void {
        $_POST['subscribed'] = '0';
    }

    public static function capture_checkout_choice($order): void {
        $order->delete_meta_data('_roxy_newsletter_checkout');
        if (self::enabled() && ($_POST[self::CHECKOUT_FIELD] ?? '') === '1') {
            $order->update_meta_data('_roxy_newsletter_checkout', 'requested');
        }
    }

    public static function confirm_checkout_signup(int $order_id): void {
        $order = wc_get_order($order_id);
        if (!$order || !$order->is_paid() || $order->get_meta('_roxy_newsletter_checkout') !== 'requested') return;
        $email = strtolower(sanitize_email($order->get_billing_email()));
        if (!is_email($email) || !self::allows($email)) return;
        if (self::begin($email, true) === 'requested') {
            $order->update_meta_data('_roxy_newsletter_checkout', 'handled');
            $order->save_meta_data();
        }
    }

    private static function enabled(): bool {
        return get_option(self::ENABLED) === '1';
    }

    public static function allows(string $email): bool {
        $test = (string) get_option(self::TEST_EMAIL, '');
        return self::enabled() || ($test !== '' && hash_equals($test, $email));
    }

    private static function ready(): bool {
        return function_exists('cfturnstile_check') && function_exists('cfturnstile_field_show')
            && get_option('cfturnstile_key') && get_option('cfturnstile_secret')
            && function_exists('mailchimp_get_api_key') && function_exists('mailchimp_get_list_id');
    }

    private static function url(): string {
        return home_url('/newsletter/');
    }

    public static function tickets_link(string $content): string {
        if (!self::enabled() || !is_page('tickets') || !is_main_query() || !in_the_loop()) return $content;
        return $content . '<p><a href="' . esc_url(self::url()) . '">Sign up for the Roxy newsletter</a></p>';
    }

    public static function form(): string {
        if (!self::ready() || (!self::enabled() && !get_option(self::TEST_EMAIL))) return '<p>Newsletter signup is temporarily unavailable.</p>';
        $notice = match (sanitize_key($_GET['signup'] ?? '')) {
            'requested' => 'If your address is eligible, check your inbox for a confirmation link.',
            'error' => 'Signup could not be submitted. Please try again later.',
            default => '',
        };
        ob_start();
        if ($notice !== '') echo '<p role="status">' . esc_html($notice) . '</p>';
        ?>
        <p>Get movie schedules, live event announcements, and news from the Newport Roxy Theater.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <p><label for="roxy-newsletter-email">Email address</label><br>
                <input id="roxy-newsletter-email" name="email" type="email" autocomplete="email" maxlength="254" required></p>
            <p><label><input type="checkbox" name="consent" value="1" required> I want to receive the Roxy newsletter by email.</label></p>
            <?php cfturnstile_field_show('', '', self::ACTION, '-roxy-newsletter'); ?>
            <p><button type="submit">Sign up</button></p>
        </form>
        <?php
        return ob_get_clean();
    }

    private static function audience(): ?array {
        if (!function_exists('mailchimp_get_api_key') || !function_exists('mailchimp_get_list_id')) return null;
        $key = (string) mailchimp_get_api_key();
        $list = (string) mailchimp_get_list_id();
        if (!preg_match('/-(us[0-9]+)$/D', $key, $match) || !preg_match('/^[a-zA-Z0-9]+$/D', $list)) return null;
        return [
            'url' => 'https://' . $match[1] . '.api.mailchimp.com/3.0/lists/' . $list . '/members',
            'args' => ['headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'], 'redirection' => 0, 'timeout' => 12],
        ];
    }

    private static function request_signup(): void {
        $email = strtolower(sanitize_email(wp_unslash($_POST['email'] ?? '')));
        $result = 'requested';
        if (self::ready() && is_email($email) && ($_POST['consent'] ?? '') === '1' && self::allows($email)) {
            $challenge = cfturnstile_check('', self::ACTION);
            if (empty($challenge['success'])) $result = 'error';
            else $result = self::begin($email);
        }
        wp_safe_redirect(add_query_arg('signup', $result, self::url()), 303);
        exit;
    }

    private static function begin(string $email, bool $checkout = false): string {
        $audience = self::audience();
        if (!$audience) return 'error';
        $cooldown = 'roxy_nl_rate_' . hash_hmac('sha256', $email, wp_salt('nonce'));
        if (get_transient($cooldown)) return 'requested';
        set_transient($cooldown, 1, 15 * MINUTE_IN_SECONDS);
        $member = wp_remote_get($audience['url'] . '/' . md5($email) . '?fields=id,status', $audience['args']);
        $status = wp_remote_retrieve_response_code($member);
        $transactional = $checkout && $status === 200
            && (json_decode(wp_remote_retrieve_body($member), true)['status'] ?? '') === 'transactional';
        if ($status === 200 && !$transactional) return 'requested';
        if ($status !== 404 && !$transactional) {
            delete_transient($cooldown);
            return 'error';
        }

        $token = bin2hex(random_bytes(32));
        $pending = self::pending_key($token);
        if (!set_transient($pending, ['email' => $email, 'requested_at' => gmdate('c'), 'checkout' => $checkout], DAY_IN_SECONDS)) return 'error';
        $link = add_query_arg(['action' => self::ACTION, 'confirm' => $token], admin_url('admin-post.php'));
        if (wp_mail($email, 'Confirm your Roxy newsletter signup',
            "Please confirm that you want email updates from the Newport Roxy Theater:\n\n$link\n\nThis link expires in 24 hours. If you didn't request this, you can ignore this email.")) return 'requested';
        delete_transient($pending);
        delete_transient($cooldown);
        return 'error';
    }

    private static function pending_key(string $token): string {
        return 'roxy_nl_pending_' . hash('sha256', $token);
    }

    private static function finish(array $pending): string {
        $audience = self::audience();
        if (!$audience) return 'unavailable';
        $email = $pending['email'];
        $id = md5($email);
        $lock = 'roxy_nl_confirm_' . hash_hmac('sha256', $email, wp_salt('nonce'));
        if (!add_option($lock, '1', '', false)) return 'unavailable';
        try {
            $consent = ['status' => 'subscribed', 'timestamp_signup' => $pending['requested_at'], 'timestamp_opt' => gmdate('c')];
            $response = wp_remote_post($audience['url'] . '?skip_merge_validation=true', $audience['args'] + ['body' => wp_json_encode(
                ['email_address' => $email] + $consent
            )]);
            $status = wp_remote_retrieve_response_code($response);
            $member = json_decode(wp_remote_retrieve_body($response), true);
            if ($status === 400 && ($member['title'] ?? '') === 'Member Exists') {
                if (empty($pending['checkout'])) return 'existing';
                $url = $audience['url'] . '/' . $id;
                // Order sync can create a non-marketing contact before the shopper confirms.
                $current = wp_remote_get($url . '?fields=id,status', $audience['args']);
                if (wp_remote_retrieve_response_code($current) !== 200) return 'unavailable';
                $contact = json_decode(wp_remote_retrieve_body($current), true);
                if (($contact['id'] ?? '') !== $id || ($contact['status'] ?? '') !== 'transactional') return 'existing';
                $response = wp_remote_request($url . '?skip_merge_validation=true', $audience['args'] + [
                    'method' => 'PATCH', 'body' => wp_json_encode($consent),
                ]);
                $status = wp_remote_retrieve_response_code($response);
                $member = json_decode(wp_remote_retrieve_body($response), true);
            }
            if ($status !== 200 || ($member['status'] ?? '') !== 'subscribed' || ($member['id'] ?? '') !== $id) return 'unavailable';

            $tickets = home_url('/tickets/');
            $body = "Thanks for signing up for the Newport Roxy Theater newsletter! We'll keep you in the loop on upcoming movies, live shows, and special events.\n\nTickets & Schedule: $tickets\n\nSee you at the Roxy!\nThe Newport Roxy Theater";
            return wp_mail($email, self::WELCOME, $body) ? 'sent' : 'mail_failed';
        } finally {
            delete_option($lock);
        }
    }

    public static function handle(): void {
        $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
        if ($post && !isset($_POST['confirm'])) self::request_signup();
        $token = (string) wp_unslash(($post ? $_POST : $_GET)['confirm'] ?? '');
        $pending = preg_match('/^[a-f0-9]{64}$/D', $token) ? get_transient(self::pending_key($token)) : false;
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        if (!self::ready() || !is_array($pending) || !self::allows($pending['email'])) {
            wp_die('This confirmation link is invalid or has expired.', 'Roxy newsletter', ['response' => 400]);
        }
        if (!$post) {
            $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
                . '<input type="hidden" name="confirm" value="' . esc_attr($token) . '"><p><button type="submit">Confirm newsletter signup</button></p></form>';
            wp_die($form, 'Confirm Roxy newsletter signup', ['response' => 200]);
        }
        // Only the request that consumes the token may create a member and send the email.
        if (!delete_transient(self::pending_key($token))) wp_die('This confirmation link has already been used.', 'Roxy newsletter', ['response' => 400]);
        $outcome = self::finish($pending);
        if ($outcome === 'unavailable') wp_die('We could not confirm your signup. Please try again later.', 'Roxy newsletter', ['response' => 503]);
        $message = match ($outcome) {
            'sent' => 'You are subscribed. Your welcome email is on its way.',
            'mail_failed' => 'You are subscribed, but the welcome email could not be sent.',
            default => 'This address is already on file. No changes were made.',
        };
        wp_die(esc_html($message) . ' <a href="' . esc_url(home_url('/tickets/')) . '">Tickets &amp; Schedule</a>', 'Roxy newsletter', ['response' => 200]);
    }
}
