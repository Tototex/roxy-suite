<?php
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
$options = ['roxy_newsletter_test_email' => 'test@example.test'];
$cache = $mail = [];
$lookup = 404;
$created = 200;
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function add_option($name, $value, ...$args) {
    if (isset($GLOBALS['options'][$name])) return false;
    $GLOBALS['options'][$name] = $value;
    return true;
}
function delete_option($name) { unset($GLOBALS['options'][$name]); }
function is_checkout() { return true; }
function sanitize_email($email) { return $email; }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL); }
function wc_get_order($id) { return $GLOBALS['order']; }
function wp_remote_request($url, $args) {
    $GLOBALS['patches']++;
    $GLOBALS['lookup_body']['status'] = 'subscribed';
    return [200, json_encode($GLOBALS['lookup_body'])];
}
function wp_salt($scheme) { return 'test-salt'; }
function mailchimp_get_api_key() { return 'fixture-us1'; }
function mailchimp_get_list_id() { return 'fixture'; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $expiry) { $GLOBALS['cache'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
function wp_remote_get($url, $args) { return [$GLOBALS['lookup'], json_encode($GLOBALS['lookup_body'] ?? [])]; }
function wp_remote_post($url, $args) {
    $body = json_decode($args['body'], true);
    $GLOBALS['posted'] = [$url, $body];
    return [$GLOBALS['created'], json_encode($GLOBALS['created'] === 400 ? ['title' => 'Member Exists'] : ['status' => $body['status'], 'id' => md5($body['email_address'])])];
}
function wp_remote_retrieve_response_code($response) { return $response[0]; }
function wp_remote_retrieve_body($response) { return $response[1]; }
function wp_json_encode($data) { return json_encode($data); }
function add_query_arg($params, $url) { return $url . '?' . http_build_query($params); }
function admin_url($path) { return home_url('/wp-admin/' . $path); }
function home_url($path) { return 'https://newportroxy.com' . $path; }
function wp_mail(...$args) { $GLOBALS['mail'][] = $args; return true; }
function verify($ok, $description) { if (!$ok) throw new RuntimeException($description); }

require dirname(__DIR__) . '/includes/class-roxy-suite-newsletter.php';
$class = RoxySuite\Newsletter::class;
$begin = new ReflectionMethod($class, 'begin');
$finish = new ReflectionMethod($class, 'finish');
$begin->setAccessible(true);
$finish->setAccessible(true);
verify(!$class::allows('someone@example.test') && $class::allows('test@example.test'), 'Only test address eligible before launch.');
$lookup = 200;
verify($begin->invoke(null, 'existing@example.test') === 'requested' && !$mail, 'Existing contact gets no email.');
$lookup = 503;
verify($begin->invoke(null, 'unknown@example.test') === 'error' && !$mail, 'Unknown audience state fails closed.');
$lookup = 404;
verify($begin->invoke(null, 'test@example.test') === 'requested' && count($mail) === 1, 'New address gets only a confirmation request.');
$begin->invoke(null, 'test@example.test');
verify(count($mail) === 1, 'Repeated signup is throttled.');
$pending = ['email' => 'test@example.test', 'requested_at' => '2026-11-12T00:00:00Z'];
$created = 400;
verify($finish->invoke(null, $pending) === 'existing' && count($mail) === 1, 'Member created elsewhere is not welcomed.');
$created = 503;
verify($finish->invoke(null, $pending) === 'unavailable' && count($mail) === 1, 'Provider failure cannot send a welcome.');
$created = 200;
verify($finish->invoke(null, $pending) === 'sent' && count($mail) === 2 && str_contains($mail[1][2], 'https://newportroxy.com/tickets/'), 'Confirmed fresh contact receives one welcome with tickets URL.');
verify(str_ends_with($posted[0], '/members?skip_merge_validation=true') && isset($posted[1]['timestamp_opt']), 'Uses create-only consent record.');
$options['roxy_newsletter_enabled'] = '1';
$field = $class::checkout_field('<label for="mailchimp_woocommerce_newsletter"><input id="mailchimp_woocommerce_newsletter" name="mailchimp_woocommerce_newsletter" checked="checked"></label>');
verify(str_contains($field, 'name="roxy_checkout_newsletter"') && str_contains($field, 'checked="checked"') && !str_contains($field, 'mailchimp_woocommerce_newsletter'), 'Checkout keeps its default but hides marketing selection from Mailchimp.');
$_POST = ['mailchimp_woocommerce_newsletter' => '1', 'subscribed' => '1'];
$class::discard_legacy_checkout_choice();
$class::prevent_cart_subscription();
verify($_POST === ['subscribed' => '0'], 'Old checkout and cart submissions cannot opt in directly.');
$order = new class {
    public bool $paid = false;
    public array $meta = [];
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function save_meta_data() {}
    public function is_paid() { return $this->paid; }
    public function get_billing_email() { return 'checkout@example.test'; }
};
$order->paid = true;
$class::capture_checkout_choice($order);
$class::confirm_checkout_signup(1);
verify(count($mail) === 2, 'Unchecked checkout sends nothing.');
$order->paid = false;
$_POST = ['roxy_checkout_newsletter' => '1'];
$class::capture_checkout_choice($order);
$class::confirm_checkout_signup(1);
verify(count($mail) === 2, 'Unpaid checkout sends nothing.');
$order->paid = true;
$lookup = 200;
$lookup_body = ['id' => md5($order->get_billing_email()), 'status' => 'transactional'];
$patches = 0;
$class::confirm_checkout_signup(1);
$class::confirm_checkout_signup(1);
verify(count($mail) === 3 && $patches === 0 && $mail[2][1] === 'Confirm your Roxy newsletter signup', 'Paid checkout sends only one confirmation before subscription.');
$checkout_pending = array_values(array_filter($cache, static fn($entry) => is_array($entry) && !empty($entry['checkout'])))[0];
$created = 400;
$lookup_body['status'] = 'unsubscribed';
verify($finish->invoke(null, $checkout_pending) === 'existing' && $patches === 0 && count($mail) === 3, 'Checkout never overrides an unsubscribe.');
$lookup_body['status'] = 'transactional';
verify($finish->invoke(null, $checkout_pending) === 'sent' && $patches === 1 && count($mail) === 4, 'Confirmed checkout promotes only the transactional contact and sends one welcome.');
verify($finish->invoke(null, $checkout_pending) === 'existing' && $patches === 1 && count($mail) === 4, 'Replayed checkout confirmation does not send another welcome.');
echo "Newsletter welcome regression passed.\n";
