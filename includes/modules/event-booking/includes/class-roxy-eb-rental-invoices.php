<?php
if (!defined('ABSPATH')) exit;

final class Roxy_EB_Rental_Invoices {
    private const SCHEMA_OPTION = 'roxy_eb_rental_invoice_schema';
    private const METHODS = ['check' => 'Check', 'cash' => 'Cash', 'transfer' => 'Bank transfer', 'other' => 'Other'];

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'roxy_eb_rental_invoices';
    }

    public static function install(): bool {
        global $wpdb;
        if (get_option(self::SCHEMA_OPTION) === '2') return true;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            reference varchar(80) NOT NULL,
            bill_to varchar(190) NOT NULL,
            billing_address varchar(255) NOT NULL DEFAULT '',
            contact varchar(190) NOT NULL,
            issued_on date NOT NULL,
            service_month char(7) NOT NULL,
            total_cents int unsigned NOT NULL,
            payments longtext NOT NULL,
            revision int unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY invoice_reference (reference)
        ) $charset;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table
            || $wpdb->get_var("SHOW COLUMNS FROM $table WHERE Field = 'billing_address'") !== 'billing_address') return false;
        update_option(self::SCHEMA_OPTION, '2', false);
        return true;
    }

    private static function cents(string $value): ?int {
        if (!preg_match('/^([0-9]{1,7})(?:\.([0-9]{1,2}))?$/D', trim($value), $m)) return null;
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public static function get(int $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function payments(array $row): array {
        $payments = json_decode($row['payments'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payments) || $payments !== array_values($payments)) throw new RuntimeException('Invalid invoice payment history.');
        return $payments;
    }

    public static function paid_cents(array $row): int {
        return array_sum(array_column(self::payments($row), 'cents'));
    }

    private static function payment(int $cents, string $method): array {
        return ['cents' => $cents, 'method' => $method, 'recorded_at' => current_time('mysql'), 'recorded_by' => get_current_user_id()];
    }

    public static function create(array $input): int {
        global $wpdb;
        $ref = strtoupper(trim((string) ($input['reference'] ?? '')));
        $name = sanitize_text_field($input['bill_to'] ?? '');
        $address = sanitize_text_field($input['billing_address'] ?? '');
        $contact = sanitize_text_field($input['contact'] ?? '');
        $issued = (string) ($input['issued_on'] ?? '');
        $month = (string) ($input['service_month'] ?? '');
        $total = self::cents((string) ($input['total'] ?? ''));
        $initial = self::cents((string) (($input['check_received'] ?? '') ?: '0'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $issued);
        if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,79}$/D', $ref) || $name === '' || strlen($name) > 190 || strlen($contact) > 190 || strlen($address) > 255
            || !$date || $date->format('Y-m-d') !== $issued || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)
            || !$total || $initial === null || $initial > $total) {
            throw new InvalidArgumentException('Enter a unique reference, bill-to name, valid dates and a positive total. The check cannot exceed the total.');
        }
        $saved = $wpdb->insert(self::table(), [
            'reference' => $ref, 'bill_to' => $name, 'billing_address' => $address, 'contact' => $contact, 'issued_on' => $issued, 'service_month' => $month,
            'total_cents' => $total, 'payments' => wp_json_encode($initial ? [self::payment($initial, 'check')] : []),
        ], ['%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s']);
        if ($saved !== 1) throw new RuntimeException('Invoice was not saved. Check whether this reference is already recorded.');
        return (int) $wpdb->insert_id;
    }

    public static function record_payment(int $id, int $revision, string $amount, string $method): void {
        global $wpdb;
        $row = self::get($id);
        if (!$row || (int) $row['revision'] !== $revision) throw new RuntimeException('The invoice changed. Reload it before recording another payment.');
        $cents = self::cents($amount);
        $payments = self::payments($row);
        if (!$cents || $cents > (int) $row['total_cents'] - array_sum(array_column($payments, 'cents')) || !isset(self::METHODS[$method])) {
            throw new InvalidArgumentException('Enter a payment method and an amount no greater than the balance due.');
        }
        $payments[] = self::payment($cents, $method);
        $saved = $wpdb->update(self::table(), ['payments' => wp_json_encode($payments), 'revision' => $revision + 1],
            ['id' => $id, 'revision' => $revision], ['%s', '%d'], ['%d', '%d']);
        if ($saved !== 1) throw new RuntimeException('The payment was not recorded. Reload the invoice before trying again.');
    }

    private static function url(): string {
        return admin_url('admin.php?page=roxy-event-booking&tab=invoices');
    }

    public static function handle(): void {
        if (!roxy_suite_user_can_access_admin() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wp_die('Not allowed.', '', ['response' => 403]);
        $id = absint($_POST['invoice_id'] ?? 0);
        check_admin_referer('roxy_eb_rental_invoice_' . $id);
        if (!self::install()) wp_die('Invoice storage is unavailable.');
        $input = wp_unslash($_POST);
        try {
            if ($id) self::record_payment($id, absint($input['revision'] ?? 0), (string) ($input['amount'] ?? ''), sanitize_key($input['method'] ?? ''));
            else $id = self::create($input);
        } catch (InvalidArgumentException | RuntimeException | JsonException $error) {
            wp_die(esc_html($error->getMessage()), 'Invoice not saved', ['back_link' => true]);
        }
        wp_safe_redirect(self::url() . '&saved=1#invoice-' . $id);
        exit;
    }

    private static function money(int $cents): string {
        return '$' . number_format($cents / 100, 2);
    }

    private static function form_start(int $id): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_eb_record_rental_invoice">';
        echo '<input type="hidden" name="invoice_id" value="' . $id . '">';
        wp_nonce_field('roxy_eb_rental_invoice_' . $id);
    }

    public static function render(): void {
        if (!roxy_suite_user_can_access_admin()) return;
        global $wpdb;
        echo '<div class="wrap"><h2>Rental Invoices</h2>';
        if (!self::install()) { echo '<div class="notice notice-error"><p>Invoice storage is unavailable.</p></div></div>'; return; }
        if (isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Invoice record saved.</p></div>';
        echo '<details><summary>Record an issued invoice</summary>';
        self::form_start(0);
        echo '<table class="form-table"><tbody>';
        foreach ([
            'reference' => ['Invoice reference', 'text', ' required maxlength="80"'],
            'bill_to' => ['Bill to', 'text', ' required maxlength="190"'],
            'billing_address' => ['Billing address', 'text', ' maxlength="255" class="regular-text"'],
            'contact' => ['Contact', 'text', ' maxlength="190"'],
            'issued_on' => ['Invoice date', 'date', ' required'],
            'service_month' => ['Rental month', 'month', ' required'],
            'total' => ['Invoice total ($)', 'number', ' required min="0.01" step="0.01"'],
            'check_received' => ['Check already received ($)', 'number', ' min="0" step="0.01"'],
        ] as $name => [$label, $type, $attributes]) {
            echo '<tr><th><label for="roxy-invoice-' . $name . '">' . $label . '</label></th><td><input id="roxy-invoice-' . $name . '" name="' . $name . '" type="' . $type . '"' . $attributes . '></td></tr>';
        }
        echo '</tbody></table><p><button class="button button-primary" type="submit">Record invoice</button></p></form></details>';
        $rows = $wpdb->get_results('SELECT * FROM ' . self::table() . ' ORDER BY issued_on DESC, id DESC', ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) { echo '<div class="notice notice-error"><p>Could not read invoices.</p></div></div>'; return; }
        echo '<table class="widefat striped" style="margin-top:16px"><thead><tr><th>Invoice</th><th>Bill to</th><th>Rental month</th><th>Total</th><th>Paid</th><th>Balance due</th><th>Payments</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="7">No rental invoices recorded.</td></tr>';
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            try { $payments = self::payments($row); }
            catch (JsonException | RuntimeException $error) {
                echo '<tr id="invoice-' . $id . '"><td>' . esc_html($row['reference']) . '</td><td colspan="6">Payment history could not be read. No changes can be made.</td></tr>';
                continue;
            }
            $paid = array_sum(array_column($payments, 'cents'));
            $balance = (int) $row['total_cents'] - $paid;
            echo '<tr id="invoice-' . $id . '"><td><strong>' . esc_html($row['reference']) . '</strong><br>' . esc_html($row['issued_on']) . '</td>';
            echo '<td>' . esc_html($row['bill_to']) . ($row['billing_address'] !== '' ? '<br>' . esc_html($row['billing_address']) : '') . ($row['contact'] !== '' ? '<br>' . esc_html($row['contact']) : '') . '</td><td>' . esc_html($row['service_month']) . '</td>';
            echo '<td>' . self::money((int) $row['total_cents']) . '</td><td>' . self::money($paid) . '</td><td><strong>' . self::money($balance) . '</strong></td>';
            echo '<td><details><summary>' . ($balance === 0 ? 'Paid in full' : 'View or record payments') . '</summary>';
            foreach ($payments as $payment) {
                echo '<p>' . esc_html((self::METHODS[$payment['method']] ?? 'Other') . ': ' . self::money((int) $payment['cents'])) . '<br><small>Recorded ' . esc_html($payment['recorded_at']) . '</small></p>';
            }
            if ($balance > 0) {
                self::form_start($id);
                echo '<input type="hidden" name="revision" value="' . (int) $row['revision'] . '">';
                echo '<p><label>Amount ($) <input name="amount" type="number" required min="0.01" max="' . number_format($balance / 100, 2, '.', '') . '" step="0.01" style="width:100px"></label></p>';
                echo '<p><label>Method <select name="method">';
                foreach (self::METHODS as $key => $label) echo '<option value="' . $key . '">' . $label . '</option>';
                echo '</select></label></p><p><button class="button" type="submit">Record payment</button></p></form>';
            }
            echo '</details></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
