<?php
// Run via wp eval-file. Use a disposable table and do not touch bookings or invoice records.
if (!defined('WP_CLI') || !WP_CLI) exit(1);
if (!class_exists('Roxy_EB_Rental_Invoices')) {
    require dirname(__DIR__) . '/includes/modules/event-booking/includes/class-roxy-eb-rental-invoices.php';
}

global $wpdb;
$original_prefix = $wpdb->prefix;
$wpdb->prefix = 'roxy_test_' . bin2hex(random_bytes(6)) . '_';
$table = Roxy_EB_Rental_Invoices::table();
add_filter('pre_option_roxy_eb_rental_invoice_schema', static fn() => '0');
add_filter('pre_update_option_roxy_eb_rental_invoice_schema', static fn($value, $old) => $old, 10, 2);
$check = static function ($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
};
$reject = static function (callable $fn) {
    try { $fn(); }
    catch (InvalidArgumentException | RuntimeException $expected) { return; }
    throw new LogicException('Invalid invoice write was accepted.');
};

try {
    $check(Roxy_EB_Rental_Invoices::install(), 'Could not install isolated test schema.');
    $data = ['reference' => 'TEST-RENTAL-1', 'bill_to' => 'Fixture Media', 'billing_address' => '1 Test St', 'contact' => 'Fixture contact',
        'issued_on' => '2026-11-09', 'service_month' => '2026-10', 'total' => '5100.00', 'check_received' => '4800.00'];
    $reject(static fn() => Roxy_EB_Rental_Invoices::create(array_replace($data, ['check_received' => '5100.01'])));
    $reject(static fn() => Roxy_EB_Rental_Invoices::create(array_replace($data, ['total' => '5100.001'])));
    $reject(static fn() => Roxy_EB_Rental_Invoices::create(array_replace($data, ['issued_on' => '2026-02-30'])));
    $id = Roxy_EB_Rental_Invoices::create($data);
    $row = Roxy_EB_Rental_Invoices::get($id);
    $check($row['billing_address'] === '1 Test St', 'Billing address was not retained.');
    $check((int) $row['total_cents'] === 510000 && Roxy_EB_Rental_Invoices::paid_cents($row) === 480000
        && Roxy_EB_Rental_Invoices::payments($row)[0]['method'] === 'check', 'Initial check or balance is incorrect.');
    $suppressed = $wpdb->suppress_errors(true);
    try { $reject(static fn() => Roxy_EB_Rental_Invoices::create($data)); }
    finally { $wpdb->suppress_errors($suppressed); }
    $check((int) $wpdb->get_var("SELECT COUNT(*) FROM $table") === 1, 'Duplicate invoice reference was saved.');
    $reject(static fn() => Roxy_EB_Rental_Invoices::record_payment($id, 1, '300.01', 'check'));
    $reject(static fn() => Roxy_EB_Rental_Invoices::record_payment($id, 1, '300', 'invalid'));
    Roxy_EB_Rental_Invoices::record_payment($id, 1, '100.50', 'check');
    $reject(static fn() => Roxy_EB_Rental_Invoices::record_payment($id, 1, '100.50', 'check'));
    $row = Roxy_EB_Rental_Invoices::get($id);
    $check(Roxy_EB_Rental_Invoices::paid_cents($row) === 490050 && (int) $row['revision'] === 2, 'Payment replay or cent precision failed.');
    Roxy_EB_Rental_Invoices::record_payment($id, 2, '199.50', 'check');
    $row = Roxy_EB_Rental_Invoices::get($id);
    $check(Roxy_EB_Rental_Invoices::paid_cents($row) === (int) $row['total_cents'], 'Final payment did not close the balance.');
    $reject(static fn() => Roxy_EB_Rental_Invoices::record_payment($id, 3, '0.01', 'check'));
    echo "Rental invoice checks passed: partial check, balance, duplicate protection, invalid dates and amounts, stale form, final payment.\n";
} finally {
    $wpdb->query("DROP TABLE IF EXISTS $table");
    $wpdb->prefix = $original_prefix;
}
