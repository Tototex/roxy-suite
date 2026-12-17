<?php
namespace RoxyAdvertising;

if (!defined('ABSPATH')) exit;

final class Admin {
    private const PAGE = 'roxy-advertising';
    private const TABS = [
        'dashboard' => 'Dashboard',
        'advertisers' => 'Advertisers',
        'campaigns' => 'Campaigns',
        'agreements' => 'Agreements',
        'billing' => 'Billing',
        'outreach' => 'Outreach',
        'settings' => 'Settings',
    ];
    private const ADVERTISER_VIEWS = [
        ''=>'All advertisers', 'active'=>'Active', 'expired'=>'Expired', 'expiring'=>'Expiring soon',
        'prospect'=>'Prospects', 'contacted'=>'Reached out', 'needs_outreach'=>'Needs outreach',
        'followup'=>'Follow-ups due', 'needs_review'=>'Needs review', 'inactive'=>'Inactive',
    ];
    private const CAMPAIGN_VIEWS = [
        ''=>'All campaigns', 'active'=>'Active', 'expired'=>'Expired', 'expiring'=>'Expiring soon',
        'scheduled'=>'Scheduled', 'needs_review'=>'Needs review', 'draft'=>'Draft',
        'awaiting_acceptance'=>'Awaiting acceptance', 'pending_approval'=>'Pending approval',
        'paused'=>'Paused', 'cancelled'=>'Cancelled', 'creative'=>'Missing or revised creative',
    ];
    private const OUTREACH_TYPES = ['prospect_email'=>'Introduction', 'renewal_email'=>'Renewal', 'expiry_email'=>'Expiry notice'];

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'menu'], 11);
    }

    public static function menu(): void {
        add_submenu_page('roxy-suite', 'Advertising', 'Advertising', roxy_suite_admin_capability(), self::PAGE, [__CLASS__, 'render']);
    }

    public static function render(): void {
        if (!roxy_suite_user_can_access_admin()) return;

        $tab = sanitize_key((string) ($_GET['tab'] ?? 'dashboard'));
        if (!isset(self::TABS[$tab])) $tab = 'dashboard';
        $id = absint($_GET['id'] ?? 0);
        $new = (string) ($_GET['new'] ?? '') === '1';
        $advertiser_id = absint($_GET['advertiser_id'] ?? 0);

        echo '<div class="wrap roxy-ad-admin"><h1>Roxy Advertising</h1><nav class="nav-tab-wrapper" aria-label="Advertising sections">';
        foreach (self::TABS as $key => $label) {
            echo '<a class="nav-tab' . ($tab === $key ? ' nav-tab-active' : '') . '" href="' . esc_url(self::url($key)) . '"' . ($tab === $key ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        self::styles();
        self::notice();

        if ($tab === 'advertisers') self::advertisers($id, $new);
        elseif ($tab === 'campaigns') self::campaigns($id, $new);
        elseif ($tab === 'agreements') self::agreements($id, $new);
        elseif ($tab === 'billing') self::billing($advertiser_id);
        elseif ($tab === 'outreach') self::outreach($advertiser_id);
        elseif ($tab === 'settings') self::settings();
        else self::dashboard();
        echo '</div>';
    }

    private static function styles(): void {
        echo <<<'HTML'
<style>
.roxy-ad-admin{--ad-border:#d4d9df;--ad-muted:#50575e}
.roxy-ad-admin .nav-tab-wrapper{display:flex;flex-wrap:wrap;gap:4px;padding-top:12px}
.roxy-ad-admin .nav-tab{margin-left:0}
.roxy-ad-admin .roxy-ad-intro{font-size:14px;color:var(--ad-muted);margin:8px 0 16px}
.roxy-ad-admin .roxy-ad-tiles,.roxy-ad-admin .roxy-ad-panels{display:grid;gap:12px;margin:16px 0 24px}
.roxy-ad-admin .roxy-ad-tiles{grid-template-columns:repeat(auto-fit,minmax(min(100%,165px),1fr))}
.roxy-ad-admin .roxy-ad-panels{grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr))}
.roxy-ad-admin .roxy-ad-tile,.roxy-ad-admin .roxy-ad-panel{background:#fff;border:1px solid var(--ad-border);border-radius:8px;padding:15px 16px}
.roxy-ad-admin .roxy-ad-tile{display:block;text-decoration:none;color:#1d2327}
.roxy-ad-admin .roxy-ad-tile:hover{border-color:#2271b1;background:#f6faff}
.roxy-ad-admin .roxy-ad-tile strong{display:block;font-size:25px;line-height:1.2;margin-bottom:6px;color:#17496e}
.roxy-ad-admin .roxy-ad-tile span{font-weight:600}
.roxy-ad-admin .roxy-ad-panel h3{margin:0 0 10px;font-size:15px}
.roxy-ad-admin .roxy-ad-panel ul{margin:0;list-style:none}
.roxy-ad-admin .roxy-ad-panel li{padding:8px 0;margin:0;border-bottom:1px solid #edf0f3}
.roxy-ad-admin .roxy-ad-panel li:last-child{border-bottom:0}
.roxy-ad-admin .roxy-ad-quick,.roxy-ad-admin .roxy-ad-filters,.roxy-ad-admin .roxy-ad-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:12px 0}
.roxy-ad-admin .roxy-ad-quick a{background:#fff;border:1px solid var(--ad-border);border-radius:20px;padding:5px 11px;text-decoration:none}
.roxy-ad-admin .roxy-ad-quick a[aria-current]{background:#1d5278;color:#fff;border-color:#1d5278}
.roxy-ad-admin .roxy-ad-filters input[type=search]{width:min(100%,260px)}
.roxy-ad-admin .roxy-ad-table-wrap{overflow-x:auto;background:#fff;border:1px solid var(--ad-border);border-radius:8px}
.roxy-ad-admin .roxy-ad-table-wrap .widefat{border:0;box-shadow:none;min-width:580px}
.roxy-ad-admin .roxy-ad-table-wrap th{background:#f6f8fa;font-weight:600;white-space:nowrap}
.roxy-ad-admin .roxy-ad-table-wrap th,.roxy-ad-admin .roxy-ad-table-wrap td{padding:10px 12px}
.roxy-ad-admin .roxy-ad-table-wrap td{overflow-wrap:anywhere}
.roxy-ad-admin .roxy-ad-table-wrap td:first-child a{font-weight:600}
.roxy-ad-admin .roxy-ad-meta{display:block;color:var(--ad-muted);font-size:12px;margin-top:3px}
.roxy-ad-admin .roxy-ad-badge{display:inline-block;padding:2px 8px;border-radius:12px;background:#eef0f2;color:#35424d;font-weight:600;white-space:nowrap}
.roxy-ad-admin .roxy-ad-badge[data-status=active]{background:#e3f3e8;color:#205c36}
.roxy-ad-admin .roxy-ad-badge[data-status=expired]{background:#fbe9e9;color:#832b2b}
.roxy-ad-admin .roxy-ad-badge[data-status=expiring],.roxy-ad-admin .roxy-ad-badge[data-status=needs_review]{background:#fff1cf;color:#694710}
.roxy-ad-admin .roxy-advertising-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:0 16px;max-width:1100px;margin:14px 0 24px;padding:16px;background:#fff;border:1px solid var(--ad-border);border-radius:8px}
.roxy-ad-admin .roxy-advertising-form .roxy-ad-field{margin:8px 0;min-width:0}
.roxy-ad-admin .roxy-advertising-form .roxy-ad-field:has(textarea),.roxy-ad-admin .roxy-advertising-form>p:not(.roxy-ad-field){grid-column:1/-1}
.roxy-ad-admin .roxy-advertising-form textarea,.roxy-ad-admin .roxy-advertising-form input,.roxy-ad-admin .roxy-advertising-form select{max-width:100%}
</style>
HTML;
    }

    private static function url(string $tab = 'dashboard', array $args = []): string {
        return add_query_arg(array_merge(['page' => self::PAGE, 'tab' => $tab], $args), admin_url('admin.php'));
    }

    private static function notice(): void {
        $is_error = isset($_GET['error']);
        $raw = $is_error ? $_GET['error'] : ($_GET['notice'] ?? $_GET['message'] ?? null);
        if ($raw === null) return;
        $message = sanitize_text_field(wp_unslash((string) $raw));
        if ($message === '') return;
        $ok = !$is_error && (!isset($_GET['message']) || (string) ($_GET['ok'] ?? '') === '1');
        echo '<div class="notice notice-' . ($ok ? 'success' : 'error') . '"><p>' . esc_html($message) . '</p></div>';
    }

    private static function form_start(string $task, array $extra = []): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="roxy-advertising-form">';
        wp_nonce_field('roxy_advertising_action');
        echo '<input type="hidden" name="action" value="roxy_advertising_action"><input type="hidden" name="task" value="' . esc_attr($task) . '"><input type="hidden" name="return_tab" value="' . esc_attr(self::current_tab()) . '">';
        foreach ($extra as $key => $value) echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr((string) $value) . '">';
    }

    private static function current_tab(): string {
        $tab = sanitize_key((string) wp_unslash($_GET['tab'] ?? 'dashboard'));
        return isset(self::TABS[$tab]) ? $tab : 'dashboard';
    }

    private static function input(string $name, string $label, $value = '', string $type = 'text', array $options = []): void {
        $id = 'roxy-ad-' . sanitize_html_class($name);
        $required = !empty($options['required']) ? ' required' : '';
        $class = $options['class'] ?? '';
        echo '<p class="roxy-ad-field' . ($class !== '' ? ' ' . esc_attr($class) : '') . '"><label for="' . esc_attr($id) . '"><strong>' . esc_html($label) . '</strong></label><br>';
        if ($type === 'textarea') {
            echo '<textarea id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" rows="' . esc_attr((string) ($options['rows'] ?? 4)) . '" class="large-text"' . $required . '>' . esc_textarea((string) $value) . '</textarea>';
        } elseif ($type === 'select') {
            echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"' . $required . '>';
            foreach (($options['choices'] ?? []) as $choice => $choice_label) echo '<option value="' . esc_attr((string) $choice) . '"' . selected((string) $value, (string) $choice, false) . '>' . esc_html((string) $choice_label) . '</option>';
            echo '</select>';
        } elseif ($type === 'checkbox') {
            echo '<input id="' . esc_attr($id) . '" type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked(!empty($value), true, false) . '>';
        } else {
            $attrs = '';
            foreach (['min', 'step', 'max', 'placeholder'] as $attr) if (isset($options[$attr])) $attrs .= ' ' . $attr . '="' . esc_attr((string) $options[$attr]) . '"';
            echo '<input id="' . esc_attr($id) . '" class="regular-text" type="' . esc_attr($type) . '" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '"' . $attrs . $required . '>';
        }
        echo '</p>';
    }

    private static function select_choices(array $rows, string $label = 'Select advertiser'): array {
        $choices = [];
        foreach ($rows as $row) $choices[(string) (int) ($row['id'] ?? 0)] = (string) ($row['name'] ?? ('#' . (int) ($row['id'] ?? 0)));
        natcasesort($choices);
        return [''=>$label] + $choices;
    }

    private static function campaign_rows(array $campaigns, array $advertisers): array {
        $names = array_column($advertisers, 'name', 'id');
        $today = current_datetime();
        $end_limit = $today->modify('+60 days')->format('Y-m-d');
        $today = $today->format('Y-m-d');
        foreach ($campaigns as &$row) {
            $status = $row['status'];
            $end = $row['end_date'] ?? '';
            $dated = empty($row['ongoing']) && $end !== '';
            if ($status === 'ended' || ($dated && $end < $today && in_array($status, ['active','scheduled'], true))) {
                $status = 'expired';
            }
            $row['status'] = $status;
            $row['advertiser_name'] = $names[$row['advertiser_id']] ?? 'Unavailable advertiser';
            $row['views'] = [$status];
            if ($dated && $end >= $today && $end <= $end_limit && in_array($status, ['active','scheduled'], true) && empty($row['review_required'])) {
                $row['views'][] = 'expiring';
            }
            if (in_array($row['creative_status'] ?? '', ['missing','needs_revision'], true)) $row['views'][] = 'creative';
        }
        unset($row);
        return $campaigns;
    }

    private static function outreach_history(array $activities): array {
        $history = [];
        foreach ($activities as $activity) {
            $event = $activity['event'] ?? '';
            if (!isset(self::OUTREACH_TYPES[$event])) continue;
            $activity['message_type'] = self::OUTREACH_TYPES[$event];
            $activity['outcome'] = str_starts_with($activity['notes'] ?? '', 'Accepted by WordPress') ? 'Accepted for sending' : 'Needs verification';
            $history[] = $activity;
        }
        usort($history, static fn($a, $b) => strcmp($b['updated_at'], $a['updated_at']) ?: $b['id'] <=> $a['id']);
        return $history;
    }

    private static function advertiser_rows(array $advertisers, array $campaigns, array $history): array {
        $campaign_views = $latest = $contacted = [];
        foreach ($campaigns as $campaign) {
            $id = (int) $campaign['advertiser_id'];
            foreach ($campaign['views'] as $view) $campaign_views[$id][$view] = true;
        }
        foreach ($history as $entry) {
            $id = (int) $entry['record_id'];
            $latest[$id] ??= $entry;
            if ($entry['outcome'] === 'Accepted for sending') $contacted[$id] = true;
        }
        $today = current_datetime()->format('Y-m-d');
        foreach ($advertisers as &$row) {
            $id = (int) $row['id'];
            $views = [$row['stage']];
            if (isset($campaign_views[$id]['expired']) && !isset($campaign_views[$id]['active'])) $views[] = 'expired';
            if (isset($campaign_views[$id]['expiring'])) $views[] = 'expiring';
            if (isset($contacted[$id])) $views[] = 'contacted';
            // Keep uncertain attempts out of the first-contact queue until reviewed.
            if (!isset($latest[$id]) && $row['stage'] === 'prospect') $views[] = 'needs_outreach';
            if (!empty($row['next_followup']) && $row['next_followup'] <= $today) $views[] = 'followup';
            $row['views'] = $views;
            $row['last_outreach'] = $latest[$id]['updated_at'] ?? '';
            $row['outreach_detail'] = isset($latest[$id]) ? $latest[$id]['message_type'].' · '.$latest[$id]['outcome'] : '';
        }
        unset($row);
        return $advertisers;
    }

    private static function in_view(array $rows, string $view): array {
        return $view === '' ? $rows : array_values(array_filter($rows, static fn($row) => in_array($view, $row['views'], true)));
    }

    private static function tile(string $label, int $count, string $url): void {
        echo '<a class="roxy-ad-tile" href="'.esc_url($url).'"><strong>'.esc_html((string) $count).'</strong><span>'.esc_html($label).'</span></a>';
    }

    private static function local_time(string $utc): string {
        return $utc === '' ? '—' : get_date_from_gmt($utc, 'M j, Y g:i a T');
    }

    private static function query(string $key): string {
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
    }

    private static function record_list(array $rows, array $columns, string $tab, array $views, array $quick_views, array $search_fields, array $scope = []): void {
        $view = self::query('view');
        if (!isset($views[$view])) $view = '';
        $search = self::query('q');
        $sort = self::query('sort');
        $order = self::query('order');
        if (!isset($columns[$sort])) {
            $sort = match (true) {
                $tab === 'campaigns' && $view === 'expiring' => 'end_date',
                $view === 'contacted' => 'last_outreach',
                $view === 'followup' => 'next_followup',
                default => 'name',
            };
            $order = $sort === 'last_outreach' ? 'desc' : 'asc';
        }
        $direction = $order === 'desc' ? 'desc' : 'asc';
        $args = $scope + ['view'=>$view, 'q'=>$search, 'sort'=>$sort, 'order'=>$direction];
        echo '<nav class="roxy-ad-quick" aria-label="Quick filters">';
        foreach ($quick_views as $key) {
            echo '<a href="'.esc_url(self::url($tab, $scope + ['view'=>$key])).'"'.($key === $view ? ' aria-current="page"' : '').'>'.esc_html($views[$key]).'</a>';
        }
        echo '</nav><form method="get" action="'.esc_url(admin_url('admin.php')).'" class="roxy-ad-filters">';
        foreach (['page'=>self::PAGE, 'tab'=>$tab, 'sort'=>$sort, 'order'=>$direction] + $scope as $key => $value) {
            echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr((string) $value).'">';
        }
        echo '<label class="screen-reader-text" for="roxy-ad-search">Search '.esc_html($tab).'</label><input id="roxy-ad-search" type="search" name="q" placeholder="Search '.esc_attr($tab).'" value="'.esc_attr($search).'">';
        echo '<label class="screen-reader-text" for="roxy-ad-view">Filter '.esc_html($tab).'</label><select id="roxy-ad-view" name="view">';
        foreach ($views as $key => $label) echo '<option value="'.esc_attr($key).'"'.selected($key, $view, false).'>'.esc_html($label).'</option>';
        echo '</select><button class="button">Filter</button>';
        if ($view !== '' || $search !== '' || $scope) echo '<a href="'.esc_url(self::url($tab)).'">Clear filters</a>';
        echo '</form>';
        $rows = self::in_view($rows, $view);
        if ($search !== '') {
            $rows = array_values(array_filter($rows, static function ($row) use ($search, $search_fields) {
                foreach ($search_fields as $key) if (stripos((string) ($row[$key] ?? ''), $search) !== false) return true;
                return false;
            }));
        }
        usort($rows, static function ($a, $b) use ($sort, $direction) {
            $left = (string) ($a[$sort] ?? '');
            $right = (string) ($b[$sort] ?? '');
            if ($left === '' && $right !== '') return 1;
            if ($right === '' && $left !== '') return -1;
            $result = $sort === 'total' ? (float) $left <=> (float) $right : strnatcasecmp($left, $right);
            if ($result === 0) return strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id'];
            return $direction === 'desc' ? -$result : $result;
        });
        echo '<p class="roxy-ad-meta">'.esc_html(number_format_i18n(count($rows))).' matching '.esc_html($tab).'</p>';
        self::table($rows, $columns, $tab, $args);
    }

    private static function dashboard(): void {
        $advertisers = Store::all('advertiser');
        $campaigns = self::campaign_rows(Store::all('campaign'), $advertisers);
        $agreements = Store::all('agreement');
        $activities = Store::all('activity');
        $history = self::outreach_history($activities);
        $advertisers = self::advertiser_rows($advertisers, $campaigns, $history);
        $names = array_column($advertisers, 'name', 'id');
        $today = current_datetime()->setTime(0, 0);
        $expiring_rows = self::in_view($campaigns, 'expiring');
        $followup_rows = self::in_view($advertisers, 'followup');
        usort($expiring_rows, static fn($a, $b) => strcmp($a['end_date'], $b['end_date']));
        usort($followup_rows, static fn($a, $b) => strcmp($a['next_followup'], $b['next_followup']));
        $overdue_rows = $customer_requests = $pending_approval = [];
        $settings = Module::settings();
        $reminder_days = array_values(array_unique(array_filter(array_map('absint', explode(',', (string) ($settings['reminder_days'] ?? '60,30,14'))), static fn($days) => $days > 0 && $days <= 365)));
        $reminder_rows = [];
        foreach ($campaigns as $row) {
            if (!in_array($row['status'], ['active','scheduled'], true) || !empty($row['ongoing']) || !empty($row['review_required'])) continue;
            $end = self::parse_date((string) ($row['end_date'] ?? ''));
            if (!$end || $end < $today) continue;
            $days_left = (int) $today->diff($end)->format('%a');
            if (in_array($days_left, $reminder_days, true)) $reminder_rows[] = ['campaign'=>$row, 'days'=>$days_left];
        }
        foreach ($agreements as $row) if (($row['status'] ?? '') === 'accepted') $pending_approval[] = $row;
        foreach ($activities as $activity) {
            if (($activity['event'] ?? '') === 'customer_request') $customer_requests[] = $activity;
        }
        if (function_exists('wc_get_orders')) {
            foreach (Billing::orders() as $order) {
                if (!is_object($order) || !$order->needs_payment()) continue;
                $due = self::parse_date((string) $order->get_meta('_roxy_ad_due_date'));
                if ($due && $due < $today) $overdue_rows[] = $order;
            }
        }
        $draft_count = count(array_filter($advertisers, static fn($row) => Store::outreach_draft((int) $row['id']) !== []));
        echo '<h2>Advertising at a glance</h2><p class="roxy-ad-intro">Open any tile to see the matching records.</p><div class="roxy-ad-tiles">';
        foreach (['active'=>'Active advertisers','expired'=>'Expired advertisers','expiring'=>'Expiring within 60 days','prospect'=>'Prospects','contacted'=>'Reached out','needs_outreach'=>'Prospects to contact','followup'=>'Follow-ups due'] as $view => $label) {
            self::tile($label, count(self::in_view($advertisers, $view)), self::url('advertisers', ['view'=>$view]));
        }
        self::tile('Saved email drafts', $draft_count, self::url('outreach'));
        echo '</div><h2>What needs attention</h2><div class="roxy-ad-panels">';
        echo '<section class="roxy-ad-panel"><h3>Expiring campaigns</h3>';
        if (!$expiring_rows) echo '<p>No campaigns end within 60 days.</p>';
        else {
            echo '<ul>';
            foreach (array_slice($expiring_rows, 0, 5) as $row) {
                echo '<li><a href="'.esc_url(self::url('campaigns', ['id'=>$row['id']])).'">'.esc_html($row['name']).'</a><span class="roxy-ad-meta">'.esc_html($row['advertiser_name'].' · Ends '.$row['end_date']).'</span></li>';
            }
            echo '</ul><p><a href="'.esc_url(self::url('campaigns', ['view'=>'expiring'])).'">View expiring campaigns</a></p>';
        }
        echo '</section><section class="roxy-ad-panel"><h3>Follow-ups due</h3>';
        if (!$followup_rows) echo '<p>No advertiser follow-ups are due.</p>';
        else {
            echo '<ul>';
            foreach (array_slice($followup_rows, 0, 5) as $row) echo '<li><a href="'.esc_url(self::url('advertisers', ['id'=>$row['id']])).'">'.esc_html($row['name']).'</a><span class="roxy-ad-meta">'.esc_html('Due '.$row['next_followup']).'</span></li>';
            echo '</ul><p><a href="'.esc_url(self::url('advertisers', ['view'=>'followup'])).'">View follow-ups</a></p>';
        }
        echo '</section><section class="roxy-ad-panel"><h3>Latest outreach</h3>';
        if (!$history) echo '<p>No outreach attempts are recorded.</p>';
        else {
            echo '<ul>';
            foreach (array_slice($history, 0, 5) as $entry) {
                $id = (int) $entry['record_id'];
                echo '<li><a href="'.esc_url(self::url('outreach', ['advertiser_id'=>$id,'view'=>'history'])).'">'.esc_html($names[$id] ?? 'Advertiser #'.$id).'</a><span class="roxy-ad-meta">'.esc_html($entry['message_type'].' · '.$entry['outcome'].' · '.self::local_time($entry['updated_at'])).'</span></li>';
            }
            echo '</ul><p><a href="'.esc_url(self::url('outreach', ['view'=>'history'])).'">View outreach history</a></p>';
        }
        echo '</section></div><h2>Campaign operations</h2><div class="roxy-ad-tiles">';
        self::tile('Campaigns', count($campaigns), self::url('campaigns'));
        self::tile('Campaigns to review', count(self::in_view($campaigns, 'needs_review')), self::url('campaigns', ['view'=>'needs_review']));
        self::tile('Missing or revised creative', count(self::in_view($campaigns, 'creative')), self::url('campaigns', ['view'=>'creative']));
        self::tile('Accepted agreements to approve', count($pending_approval), self::url().'#roxy-ad-approvals');
        self::tile('Overdue invoices', count($overdue_rows), self::url().'#roxy-ad-overdue');
        self::tile('Portal requests', count($customer_requests), self::url().'#roxy-ad-requests');
        echo '</div>';
        echo '<div class="roxy-ad-panels"><section class="roxy-ad-panel" id="roxy-ad-requests"><h3>Portal requests</h3>';
        if (!$customer_requests) echo '<p>No customer portal requests are waiting.</p>';
        else {
            echo '<ul>';
            foreach (array_slice($customer_requests, 0, 10) as $activity) {
                $advertiser = Store::get((int) ($activity['record_id'] ?? 0), 'advertiser');
                $who = $advertiser ? (string) $advertiser['name'] : 'Advertiser record #' . (int) ($activity['record_id'] ?? 0);
                $link = $advertiser ? self::url('advertisers', ['id'=>(int) $advertiser['id']]) : self::url('outreach');
                echo '<li><a href="' . esc_url($link) . '">' . esc_html($who) . '</a> — ' . esc_html((string) ($activity['notes'] ?? '')) . ' <span class="description">' . esc_html((string) ($activity['updated_at'] ?? '')) . '</span></li>';
            }
            echo '</ul>';
        }
        echo '</section><section class="roxy-ad-panel" id="roxy-ad-approvals"><h3>Accepted agreements awaiting approval</h3>';
        if (!$pending_approval) echo '<p>No accepted agreements are waiting for approval.</p>';
        else {
            echo '<ul>';
            foreach ($pending_approval as $agreement) echo '<li><a href="' . esc_url(self::url('agreements', ['id'=>(int) $agreement['id']])) . '">' . esc_html((string) $agreement['name']) . '</a> — accepted; review and approve.</li>';
            echo '</ul>';
        }
        echo '</section>';
        if ($reminder_rows) {
            echo '<section class="roxy-ad-panel"><h3>Manager reminders</h3><ul>';
            foreach ($reminder_rows as $reminder) {
                $campaign = $reminder['campaign'];
                echo '<li><a href="' . esc_url(self::url('campaigns', ['id'=>(int) $campaign['id']])) . '">' . esc_html((string) $campaign['name']) . '</a> ends in ' . esc_html((string) $reminder['days']) . ' days (' . esc_html((string) $campaign['end_date']) . ').</li>';
            }
            echo '</ul></section>';
        }
        echo '<section class="roxy-ad-panel" id="roxy-ad-overdue"><h3>Overdue invoices</h3>';
        if ($overdue_rows) {
            echo '<ul>';
            foreach ($overdue_rows as $order) {
                $edit_url = method_exists($order, 'get_edit_order_url') ? $order->get_edit_order_url() : admin_url('post.php?post=' . (int) $order->get_id() . '&action=edit');
                echo '<li><a href="' . esc_url($edit_url) . '">Invoice #' . esc_html((string) $order->get_id()) . '</a> — due ' . esc_html((string) $order->get_meta('_roxy_ad_due_date')) . '</li>';
            }
            echo '</ul>';
        } else echo '<p>No invoices are overdue.</p>';
        echo '</section></div>';
    }

    private static function advertisers(int $edit_id, bool $new): void {
        $record = $edit_id ? Store::get($edit_id, 'advertiser') : null;
        if ($record || $new) {
            echo '<p><a href="'.esc_url(self::url('advertisers')).'">← All advertisers</a></p>';
            echo '<h2>' . esc_html($record ? $record['name'] : 'Add advertiser') . '</h2>';
            if ($record) {
                $id = (int) $record['id'];
                echo '<div class="roxy-ad-actions"><a class="button" href="'.esc_url(self::url('campaigns', ['advertiser_id'=>$id])).'">View campaigns</a> <a class="button" href="'.esc_url(self::url('outreach', ['advertiser_id'=>$id,'view'=>'history'])).'">Outreach history</a> <a class="button" href="'.esc_url(self::url('outreach', ['advertiser_id'=>$id])).'">'.(Store::outreach_draft($id) ? 'Review draft' : 'Compose email').'</a></div>';
            }
            self::form_start('save_advertiser', $record ? ['id' => (int) $record['id'], 'expected_modified' => (string) ($record['modified'] ?? '')] : []);
            self::input('name', 'Name', $record['name'] ?? '', 'text', ['required' => true]);
            self::input('stage', 'Stage', $record['stage'] ?? 'prospect', 'select', ['choices' => ['needs_review'=>'Needs review','prospect'=>'Prospect','active'=>'Active','inactive'=>'Inactive']]);
            self::input('contact', 'Contact', $record['contact'] ?? ''); self::input('email', 'Email', $record['email'] ?? '', 'email');
            self::input('email_cc', 'Email CC', $record['email_cc'] ?? '', 'text'); self::input('phone', 'Phone', $record['phone'] ?? '');
            self::input('address', 'Address', $record['address'] ?? '', 'textarea', ['rows'=>3]);
        $linked = !empty($record['user_id']) ? get_userdata((int)$record['user_id']) : null;
        echo '<input type="hidden" name="user_id" value="'.esc_attr((string)($record['user_id']??0)).'">';
        self::input('account_email', 'Customer login email', $linked ? $linked->user_email : '', 'email');
        echo '<p class="description">Enter an existing website account email to give that customer access to this advertiser’s portal.</p>';
        if ($linked) self::input('unlink_account', 'Remove customer portal access', false, 'checkbox');
            self::input('notes', 'Notes', $record['notes'] ?? '', 'textarea'); self::input('next_followup', 'Next follow-up', $record['next_followup'] ?? '', 'date');
            self::input('report_enabled', 'Receive monthly audience report', $record['report_enabled'] ?? false, 'checkbox');
            echo '<p class="description">Reports include this advertiser only when its account is active and a reviewed, verified campaign overlaps the reporting period. The existing Grosses recipient list remains the source until reviewed migration is complete.</p>';
            echo '<p><button class="button button-primary">Save advertiser</button> <a class="button" href="' . esc_url(self::url('advertisers')) . '">Cancel</a></p></form>';
            return;
        }
        echo '<h2>Advertisers</h2><p><a class="button button-primary" href="' . esc_url(self::url('advertisers', ['new'=>1])) . '">Add advertiser</a></p>';
        $advertisers = Store::all('advertiser');
        $campaigns = self::campaign_rows(Store::all('campaign'), $advertisers);
        $rows = self::advertiser_rows($advertisers, $campaigns, self::outreach_history(Store::all('activity')));
        self::record_list($rows, ['name'=>'Advertiser','stage'=>'Stage','email'=>'Contact','last_outreach'=>'Last outreach','next_followup'=>'Next follow-up'], 'advertisers', self::ADVERTISER_VIEWS,
            ['', 'active','expired','expiring','prospect','contacted','needs_outreach','followup'], ['name','contact','email','address']);
    }

    private static function campaigns(int $edit_id, bool $new): void {
        $record = $edit_id ? Store::get($edit_id, 'campaign') : null;
        $advertisers = Store::all('advertiser');
        $advertiser_id = absint(self::query('advertiser_id'));
        if ($record || $new) echo '<p><a href="'.esc_url(self::url('campaigns')).'">← All campaigns</a></p><h2>' . esc_html($record ? $record['name'] : 'Add campaign') . '</h2>';
        if ($record || $new) {
        self::form_start('save_campaign', $record ? ['id' => (int) $record['id'], 'expected_modified' => (string) ($record['modified'] ?? '')] : []);
        self::input('name', 'Name', $record['name'] ?? '', 'text', ['required'=>true]);
        self::input('advertiser_id', 'Advertiser', $record['advertiser_id'] ?? $advertiser_id, 'select', ['choices'=>self::select_choices($advertisers)]);
        self::input('status', 'Status', $record['status'] ?? 'draft', 'select', ['choices'=>array_combine(['needs_review','draft','awaiting_acceptance','pending_approval','scheduled','active','paused','ended','cancelled'], ['Needs review','Draft','Awaiting acceptance','Pending approval','Scheduled','Active','Paused','Ended','Cancelled'])]);
        self::input('start_date', 'Start date', $record['start_date'] ?? '', 'date'); self::input('end_date', 'End date', $record['end_date'] ?? '', 'date');
        self::input('ongoing', 'Ongoing arrangement with no end date', $record['ongoing'] ?? 0, 'checkbox');
        echo '<p class="description">An existing ongoing arrangement can be Active without invented dates or a contract. Clear the end date when selecting Ongoing.</p>';
        self::input('seconds', 'Duration (seconds)', $record['seconds'] ?? 0, 'number', ['min'=>0,'step'=>1]);
        self::input('total', 'Total', $record['total'] ?? '0.00', 'number', ['min'=>0,'step'=>'0.01']);
        self::input('billing_type', 'Billing type', $record['billing_type'] ?? 'cash', 'select', ['choices'=>['cash'=>'Cash','trade'=>'Trade','trial'=>'Trial']]);
        self::input('cadence', 'Cadence', $record['cadence'] ?? 'one_time', 'select', ['choices'=>['one_time'=>'One time','monthly'=>'Monthly','annual'=>'Annual']]);
        self::input('installment', 'Installment amount', $record['installment'] ?? '0.00', 'number', ['min'=>0,'step'=>'0.01']);
        self::input('paid_through', 'Paid through', $record['paid_through'] ?? '', 'date');
        self::input('billing_current_as_of', 'Billing confirmed up to date as of', $record['billing_current_as_of'] ?? '', 'date');
        self::input('placement', 'Placement', $record['placement'] ?? ''); self::input('frequency', 'Frequency', $record['frequency'] ?? '');
        self::input('creative_status', 'Creative status', $record['creative_status'] ?? 'missing', 'select', ['choices'=>['missing'=>'Missing','uploaded'=>'Uploaded','needs_revision'=>'Needs revision','approved'=>'Approved','running'=>'Running']]);
        self::input('creative_url', 'Creative URL', $record['creative_url'] ?? '', 'url');
        self::input('trade_value', 'Trade value', $record['trade_value'] ?? '0.00', 'number', ['min'=>0,'step'=>'0.01']);
        self::input('trade_we_owe', 'Trade obligation: we owe', $record['trade_we_owe'] ?? '', 'textarea', ['rows'=>3]);
        self::input('trade_they_owe', 'Trade obligation: they owe', $record['trade_they_owe'] ?? '', 'textarea', ['rows'=>3]);
        self::input('trade_fulfilled', 'Trade fulfilled', $record['trade_fulfilled'] ?? false, 'checkbox'); self::input('notes', 'Notes', $record['notes'] ?? '', 'textarea');
        echo '<p><button class="button button-primary">Save campaign</button> <a class="button" href="' . esc_url(self::url('campaigns')) . '">Cancel</a></p></form>';
        if ($record) {
            echo '<p><a class="button" href="'.esc_url(self::url('agreements', ['new'=>1,'campaign_id'=>(int)$record['id']])).'">Create agreement</a></p>';
            echo '<h3>Campaign documents</h3>' . Portal::files_html((int) $record['id']);
            self::upload_form((int) $record['id'], 'campaigns');
            echo '<h3>Renewal</h3><p>Prepare a draft for the next term, then review its dates and pricing and create a new agreement. This action does not send email.</p>';
            self::action_form('prepare_renewal', (int) $record['id'], (string) ($record['modified'] ?? ''), 'Prepare renewal draft');
        }
        return;
        }
        $scope = $advertiser_id ? ['advertiser_id'=>$advertiser_id] : [];
        $advertiser = $advertiser_id ? Store::get($advertiser_id, 'advertiser') : null;
        echo '<h2>'.esc_html($advertiser ? $advertiser['name'].' campaigns' : 'Campaigns').'</h2><p><a class="button button-primary" href="'.esc_url(self::url('campaigns', $scope + ['new'=>1])).'">Add campaign</a></p>';
        $rows = self::campaign_rows(Store::all('campaign', $scope), $advertisers);
        self::record_list($rows, ['name'=>'Campaign','advertiser_name'=>'Advertiser','status'=>'Status','start_date'=>'Start','end_date'=>'End','total'=>'Total'], 'campaigns', self::CAMPAIGN_VIEWS,
            ['', 'active','expired','expiring','scheduled','needs_review'], ['name','advertiser_name'], $scope);
    }

    private static function agreements(int $edit_id, bool $new): void {
        $record = $edit_id ? Store::get($edit_id, 'agreement') : null;
        $advertisers = Store::all('advertiser'); $campaigns = Store::all('campaign');
        echo '<div class="roxy-ad-actions">';
        foreach (['agreement'=>'Download fillable agreement PDF','rates'=>'Download rate sheet PDF'] as $key=>$label) {
            $url=wp_nonce_url(add_query_arg(['action'=>'roxy_advertising_template','template'=>$key],admin_url('admin-post.php')),'roxy_ad_template:'.$key);
            echo '<a class="button" href="'.esc_url($url).'">'.esc_html($label).'</a>';
        }
        echo '</div><p class="description">Open a draft agreement to enter dates and pricing, preview the PDF, and send it to the advertiser.</p>';
        if (!$record && !$new) echo '<p><a class="button button-primary" href="' . esc_url(self::url('agreements', ['new'=>1])) . '">New agreement</a></p>';
        if (!$record && $new) {
            $campaign=Store::get(absint(self::query('campaign_id')), 'campaign');
            echo '<h2>New agreement</h2>';
            self::form_start('save_agreement');
            self::input('advertiser_id', 'Advertiser', $campaign['advertiser_id']??'', 'select', ['choices'=>self::select_choices($advertisers)]);
            self::input('campaign_id', 'Campaign', $campaign['id']??'', 'select', ['choices'=>self::select_choices($campaigns, 'Select campaign')]);
            self::input('name', 'Agreement name', $campaign ? $campaign['name'].' agreement' : '', 'text', ['required'=>true]); self::input('terms', 'Terms', Module::settings()['contract_template'] ?? '', 'textarea', ['rows'=>8]);
            echo '<p><button class="button button-primary">Save draft agreement</button></p></form>';
        } elseif ($record) {
            echo '<h2>Agreement details</h2>';
            $status = (string) ($record['status'] ?? 'draft');
            echo '<p><strong>' . esc_html((string) ($record['name'] ?? 'Agreement')) . '</strong> — ' . esc_html(ucwords(str_replace('_', ' ', $status))) . '</p>';
            if ($status === 'draft') {
                self::form_start('save_agreement', ['id'=>(int) $record['id'], 'expected_modified'=>(string) ($record['modified'] ?? '')]);
                self::input('advertiser_id', 'Advertiser', $record['advertiser_id'] ?? '', 'select', ['choices'=>self::select_choices($advertisers)]);
                self::input('campaign_id', 'Campaign', $record['campaign_id'] ?? '', 'select', ['choices'=>self::select_choices($campaigns, 'Select campaign')]);
                self::input('name', 'Agreement name', $record['name'] ?? '', 'text', ['required'=>true]);
                self::input('terms', 'Terms', $record['terms'] ?? '', 'textarea', ['rows'=>8]);
                echo '<p><button class="button button-primary">Save draft agreement</button></p></form>';
            } else {
                echo '<div class="notice notice-info inline"><p><strong>Offered terms</strong></p><p>' . nl2br(esc_html((string) ($record['terms'] ?? ''))) . '</p></div>';
            }
            if (in_array($status, ['offered', 'accepted', 'approved'], true)) {
                $snapshot = is_array($record['snapshot'] ?? null) ? $record['snapshot'] : [];
                $campaign_snapshot = is_array($snapshot['campaign'] ?? null) ? $snapshot['campaign'] : [];
                echo '<h3>Offered campaign terms</h3><p>Dates: ' . esc_html((string) ($campaign_snapshot['start_date'] ?? '')) . ' – ' . esc_html((string) ($campaign_snapshot['end_date'] ?? '')) . '<br>Price: ' . esc_html((string) ($campaign_snapshot['total'] ?? '')) . '</p>';
            }
            if (in_array($status, ['accepted', 'approved'], true)) {
                echo '<p><strong>Signed by:</strong> ' . esc_html((string) ($record['signed_name'] ?? '')) . '<br><strong>Accepted at:</strong> ' . esc_html((string) ($record['accepted_at'] ?? '')) . '</p>';
            }
            echo '<h3>Agreement documents</h3>' . Portal::files_html((int) $record['id']);
            self::upload_form((int) $record['id'], 'agreements');
            if ($status === 'draft') {
                $preview = self::agreement_pdf_form($record);
                self::agreement_email_form($record, $preview);
                echo '<h3>Online acceptance</h3><p class="description">Offer the agreement in My advertising for customers with a linked website account.</p>';
                self::action_form('offer_agreement', (int) $record['id'], (string) ($record['modified'] ?? ''), 'Offer agreement in portal');
            }
            if ($status === 'accepted') self::action_form('approve_agreement', (int) $record['id'], (string) ($record['modified'] ?? ''), 'Approve agreement');
        }
        echo '<h2>Agreements</h2>'; self::table(Store::all('agreement'), ['name'=>'Agreement','advertiser_id'=>'Advertiser','campaign_id'=>'Campaign','status'=>'Status','modified'=>'Updated (UTC)'], 'agreements');
    }

    private static function agreement_pdf_form(array $record): string {
        $id = (int) $record['id'];
        $previews = array_filter(Portal::agreement_pdfs($id), static fn($file) => !empty($file['preview_hash']) && ($file['agreement_revision']??'') === $record['modified']);
        $requested = sanitize_key(self::query('preview'));
        $token = isset($previews[$requested]) ? $requested : (string) array_key_last($previews);
        $proposal = $previews[$token]['proposal'] ?? AgreementPdf::defaults($record);
        echo '<h3>Prepare agreement PDF</h3><p class="description">This PDF uses the standard agreement terms. Entering dates and price here updates the PDF only.</p>';
        self::form_start('prepare_agreement_pdf', ['id'=>$id, 'expected_modified'=>$record['modified']]);
        self::input('start_date', 'Start date', $proposal['start_date'], 'date', ['required'=>true]);
        self::input('end_date', 'End date', $proposal['end_date'], 'date', ['required'=>true]);
        self::input('total', 'Total price ($)', $proposal['total'], 'number', ['required'=>true,'min'=>0,'step'=>'0.01']);
        self::input('due_dates', 'Payment due dates', $proposal['due_dates'], 'text', ['placeholder'=>'Optional']);
        echo '<p><button class="button button-primary">Prepare PDF preview</button></p></form>';
        if ($token !== '') {
            $url = wp_nonce_url(add_query_arg(['action'=>'roxy_advertising_pdf_preview','id'=>$id,'pdf'=>$token],admin_url('admin-post.php')),'roxy_ad_pdf_preview:'.$id.':'.$token);
            echo '<h3 id="roxy-agreement-preview">Completed agreement preview</h3><p><a href="'.esc_url($url).'" target="_blank" rel="noopener">Open preview in a new tab</a></p>';
            echo '<iframe title="Completed advertising agreement PDF" src="'.esc_url($url).'" style="display:block;width:100%;height:640px;border:1px solid #c3c4c7"></iframe>';
        }
        return $token;
    }

    private static function agreement_email_form(array $record, string $preview): void {
        $id=(int)$record['id'];
        $pdfs=Portal::agreement_pdfs($id);
        if (!$pdfs) return;
        echo '<h3>Email completed agreement</h3>';
        $choices=[''=>'Select completed PDF'];
        foreach ($pdfs as $token=>$file) {
            $status=Module::agreement_pdf_status($id,$token);
            if ($status==='') {
                if (empty($file['preview_hash']) || $token===$preview) {
                    $choices[$token]=$token===$preview?'Agreement shown in preview':$file['name'].' ('.$file['uploaded_at'].' UTC)';
                }
            }
            else echo '<p>'.esc_html($file['name']).' — '.($status==='accepted'?'Accepted for sending':'Send attempted. Check email history before sending again.').'</p>';
        }
        if (count($choices)===1) return;
        $advertiser=Store::get((int)$record['advertiser_id'],'advertiser');
        $email=(string)($advertiser['email']??'');
        if (!is_email($email) || empty(Module::settings()['outreach_enabled'])) {
            echo '<p>Set a valid advertiser email and enable reviewed outreach in Settings to send an agreement.</p>';
            return;
        }
        self::form_start('send_agreement_pdf', ['id'=>$id,'expected_modified'=>$record['modified'],'recipient'=>$email]);
        echo '<p>To <strong>'.esc_html($email).'</strong></p>';
        self::input('pdf','Completed agreement PDF',isset($choices[$preview])?$preview:'','select',['choices'=>$choices,'required'=>true]);
        self::input('subject','Subject','Your Newport Roxy advertising agreement','text',['required'=>true]);
        self::input('body','Message',"Hello,\n\nAttached is your advertising agreement for the Newport Roxy Theater. Please review it and reply with the signed copy or any questions.\n\nThank you,\nJason\nNewport Roxy Theater\n509-671-3682",'textarea',['rows'=>8,'required'=>true]);
        self::input('include_rates','Also attach the rate sheet',false,'checkbox');
        echo '<p><button class="button button-primary">Send agreement email</button></p></form>';
    }

    private static function action_form(string $task, int $id, string $modified, string $label, string $id_field = 'id'): void {
        self::form_start($task, ['id'=>$id, $id_field=>$id, 'expected_modified'=>$modified]);
        echo '<button class="button button-primary">' . esc_html($label) . '</button></form>';
    }

    private static function upload_form(int $id, string $return_tab): void {
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('roxy_advertising_action');
        echo '<input type="hidden" name="action" value="roxy_advertising_action"><input type="hidden" name="task" value="upload_document"><input type="hidden" name="return_tab" value="' . esc_attr($return_tab) . '"><input type="hidden" name="id" value="' . esc_attr((string) $id) . '">';
        echo '<p><label>Upload PDF, MP4, JPEG, or PNG <input type="file" name="document" accept=".pdf,.mp4,.jpg,.jpeg,.png,application/pdf,video/mp4,image/jpeg,image/png" required></label> <button class="button">Upload file</button></p></form>';
    }

    private static function billing(int $advertiser_id): void {
        $campaigns = Store::all('campaign', $advertiser_id ? ['advertiser_id'=>$advertiser_id] : []);
        echo '<h2>Create invoice</h2><p>Invoice creation is explicit. Importing records does not create invoices.</p>';
        self::form_start('create_invoice');
        self::input('campaign_id', 'Campaign', '', 'select', ['choices'=>self::select_choices($campaigns, 'Select campaign')]);
        self::input('period', 'Billing period', current_datetime()->format('Y-m-d'), 'date', ['required'=>true]);
        self::input('amount', 'Amount', '', 'number', ['min'=>'0.01','step'=>'0.01','required'=>true]);
        self::input('label', 'Invoice label', '', 'text'); self::input('due_date', 'Due date', '', 'date');
        echo '<p><button class="button button-primary">Create invoice</button></p></form>';

        if (!class_exists('WooCommerce') || !function_exists('wc_get_orders')) { echo '<h2>Invoices</h2><p>WooCommerce is not available.</p>'; return; }
        echo '<h2>Invoices</h2><table class="widefat striped"><thead><tr><th>Order</th><th>Advertiser</th><th>Status</th><th>Amount</th><th>Customer payment</th><th>Action</th></tr></thead><tbody>';
        foreach (Billing::orders($advertiser_id) as $order) {
            if (!is_object($order)) continue;
            $edit_url = method_exists($order, 'get_edit_order_url') ? $order->get_edit_order_url() : admin_url('post.php?post=' . (int) $order->get_id() . '&action=edit');
            $pay_url = method_exists($order, 'get_checkout_payment_url') ? $order->get_checkout_payment_url() : '';
            echo '<tr><td><a href="' . esc_url($edit_url) . '">#' . esc_html((string) $order->get_id()) . '</a></td><td>' . esc_html(trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name())) . '</td><td>' . esc_html(wc_get_order_status_name($order->get_status())) . '</td><td>' . wp_kses_post($order->get_formatted_order_total()) . '</td><td>' . ($pay_url ? '<a href="' . esc_url($pay_url) . '" target="_blank" rel="noopener noreferrer">Pay invoice</a>' : '&mdash;') . '</td><td>';
            if ($order->needs_payment() && !$order->get_meta('_roxy_ad_invoice_send_attempt')) self::action_form('send_invoice', (int) $order->get_id(), '', 'Send invoice', 'order_id');
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function outreach(int $advertiser_id): void {
        $settings = Module::settings();
        $advertisers = Store::all('advertiser');
        $view = self::query('view');
        $compose = $view === 'compose' || ($advertiser_id && $view !== 'history');
        echo '<nav class="roxy-ad-quick" aria-label="Outreach views">';
        foreach ([''=>'Saved drafts','compose'=>'Compose email','history'=>'Outreach history'] as $key => $label) {
            $current = $compose ? $key === 'compose' : $key === $view;
            echo '<a href="'.esc_url(self::url('outreach', ['view'=>$key])).'"'.($current ? ' aria-current="page"' : '').'>'.esc_html($label).'</a>';
        }
        echo '</nav>';
        if ($view === 'history') {
            self::outreach_log($advertisers, $advertiser_id);
            return;
        }
        if ($compose) self::outreach_form($advertisers, $advertiser_id, !empty($settings['outreach_enabled']));
        echo '<h2>Saved drafts</h2><p class="roxy-ad-intro">Choose a draft to review the recipient and message.</p><div class="roxy-ad-table-wrap"><table class="widefat striped"><thead><tr><th>Advertiser</th><th>Email</th><th>Subject</th><th>Action</th></tr></thead><tbody>';
        $found=false;
        usort($advertisers, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        foreach ($advertisers as $a) {
            $d=Store::outreach_draft((int)$a['id']);
            if (!$d) continue;
            $found=true;
            echo '<tr><td>'.esc_html($a['name']).'</td><td>'.esc_html($a['email']).'</td><td>'.esc_html($d['subject']).'</td><td><a class="button" href="'.esc_url(self::url('outreach',['advertiser_id'=>$a['id']])).'">Review draft</a></td></tr>';
        }
        if (!$found) echo '<tr><td colspan="4">No saved drafts.</td></tr>';
        echo '</tbody></table></div>';
    }

    private static function outreach_form(array $advertisers, int $advertiser_id, bool $enabled): void {
        $draft=$advertiser_id ? Store::outreach_draft($advertiser_id) : [];
        $advertiser = $advertiser_id ? Store::get($advertiser_id, 'advertiser') : null;
        echo '<h2>'.($draft ? 'Review email draft' : 'Compose outreach').'</h2>';
        if ($advertiser) {
            echo '<p class="roxy-ad-intro">'.esc_html($advertiser['name'].' · '.($advertiser['email'] ?: 'Email address needed')).'</p>';
        }
        self::form_start('send_message', ['request_id'=>$draft['request_id']??wp_generate_uuid4(),'draft_modified'=>$draft['modified']??'']);
        if ($draft) {
            echo '<input type="hidden" name="advertiser_id" value="'.esc_attr((string) $advertiser_id).'">';
        } else {
            self::input('advertiser_id', 'Advertiser', $advertiser_id ?: '', 'select', ['choices'=>self::select_choices($advertisers),'required'=>true]);
        }
        self::input('kind', 'Message type', $draft['kind']??'prospect', 'select', ['choices'=>['renewal'=>'Renewal','expiry'=>'Expiry','prospect'=>'Prospect']]);
        self::input('subject', 'Subject', $draft['subject']??'', 'text', ['required'=>true]); self::input('body', 'Message', $draft['body']??'', 'textarea', ['rows'=>12,'required'=>true]);
        echo '<p>'.($enabled ? 'Review the recipient and message before sending.' : 'Outbound outreach is paused in Advertising settings.').'</p><p><button class="button button-primary" name="task" value="save_message_draft">Save draft</button> <button class="button" name="task" value="send_message"'.disabled(!$enabled, true, false).'>Send message</button></p></form>';
    }

    private static function outreach_log(array $advertisers, int $advertiser_id): void {
        $activities = Store::all('activity');
        $rows = self::outreach_history($activities);
        $names = array_column($advertisers, 'name', 'id');
        if ($advertiser_id) $rows = array_values(array_filter($rows, static fn($row) => (int) $row['record_id'] === $advertiser_id));
        echo '<h2>Outreach history</h2><form method="get" action="'.esc_url(admin_url('admin.php')).'" class="roxy-ad-filters"><input type="hidden" name="page" value="roxy-advertising"><input type="hidden" name="tab" value="outreach"><input type="hidden" name="view" value="history"><label for="roxy-ad-advertiser_id">Advertiser</label><select id="roxy-ad-advertiser_id" name="advertiser_id">';
        foreach (self::select_choices($advertisers, 'All advertisers') as $id => $name) {
            echo '<option value="'.esc_attr((string) $id).'"'.selected((int) $id, $advertiser_id, false).'>'.esc_html($name).'</option>';
        }
        echo '</select><button class="button">Filter</button></form><div class="roxy-ad-table-wrap"><table class="widefat striped"><thead><tr><th>Advertiser</th><th>Date and time</th><th>Message type</th><th>Outcome</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="4">No outreach attempts are recorded for this view.</td></tr>';
        foreach ($rows as $row) {
            $id = (int) $row['record_id'];
            echo '<tr><td><a href="'.esc_url(self::url('advertisers', ['id'=>$id])).'">'.esc_html($names[$id] ?? 'Advertiser #'.$id).'</a></td><td>'.esc_html(self::local_time($row['updated_at'])).'</td><td>'.esc_html($row['message_type']).'</td><td>'.esc_html($row['outcome']).'</td></tr>';
        }
        echo '</tbody></table></div>';
        if (!$advertiser_id) {
            echo '<details style="margin-top:16px"><summary>All advertising activity</summary>';
            self::table($activities, ['updated_at'=>'Date (UTC)','record_id'=>'Record','event'=>'Event','notes'=>'Notes'], 'outreach');
            echo '</details>';
        }
    }

    private static function settings(): void {
        $settings = Module::settings();
        echo '<h2>Advertising settings</h2>';
        self::form_start('save_settings');
        self::input('report_source', 'Reporting source', $settings['report_source'] ?? 'legacy', 'select', ['choices'=>['legacy'=>'Existing Grosses recipient list','managed'=>'Reviewed Advertising campaigns']]);
        self::input('report_copy_emails', 'Always copy these monthly report recipients', $settings['report_copy_emails'] ?? '');
        echo '<p class="description">Internal and reporting-service copies are retained separately from active advertiser contacts. Comma-separated email addresses.</p>';
        echo '<p class="description">Keep Existing Grosses recipient list selected until every active client and each overlapping campaign has been reviewed and verified. Then switch to Reviewed Advertising campaigns.</p>';
        self::input('public_page_id', 'Public advertising page ID', $settings['public_page_id'] ?? 0, 'number', ['min'=>0,'step'=>1]);
        echo '<p class="description">Optional WordPress page ID for the public advertising page.</p>';
        self::input('manager_email', 'Manager email', $settings['manager_email'] ?? get_option('admin_email'), 'email');
        self::input('sender_name', 'Advertising sender name', $settings['sender_name'] ?? '');
        self::input('sender_email', 'Advertising From email', $settings['sender_email'] ?? '', 'email');
        self::input('reply_to_email', 'Advertising Reply-To email', $settings['reply_to_email'] ?? '', 'email');
        self::input('sender_enabled', 'Use advertising From address', $settings['sender_enabled'] ?? false, 'checkbox');
        echo '<p class="description">Enable the custom From address after a received test confirms the mail provider preserves it and passes domain authentication. When disabled, the site sender is retained and the advertising Reply-To address still applies.</p>';
        echo '<p class="description">Applies to advertising outreach, advertising invoices, and monthly advertiser reports. Leave blank to use site defaults. Your mail provider must authorize the From address; these fields do not configure domain authentication.</p>';
        self::input('reminder_days', 'Reminder days', $settings['reminder_days'] ?? '60,30,14');
        self::input('contract_template', 'Contract template', $settings['contract_template'] ?? '', 'textarea', ['rows'=>8]);
        self::input('outreach_enabled', 'Enable outbound outreach', $settings['outreach_enabled'] ?? false, 'checkbox');
        echo '<p><button class="button button-primary">Save settings</button></p></form>';

        echo '<h2>Customer portal</h2>';
        if (function_exists('wc_get_account_endpoint_url')) {
            $portal_url = wc_get_account_endpoint_url('roxy-advertising');
            echo '<p>Customer advertising portal: <a href="' . esc_url($portal_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($portal_url) . '</a>. Customers sign in to review agreements, submit requests, and access shared files.</p>';
        } else echo '<p>The advertising portal URL is available when WooCommerce is active.</p>';
        echo '<p>Public inquiry form shortcode: <code>[roxy_advertising_inquiry]</code>. Add it to a page to show the inquiry form; this setting does not create or change any public page.</p>';

        $last_check = (string) get_option('roxy_advertising_last_check', '');
        $report_activities = array_values(array_filter(Store::all('activity'), static function ($row) { return ($row['event'] ?? '') === 'monthly_report_sent'; }));
        echo '<h2>Monthly reports</h2><p><strong>Last scheduled check:</strong> ' . ($last_check !== '' ? esc_html($last_check . ' UTC') : 'No scheduled check recorded.') . '</p>';
        if (!$report_activities) echo '<p>No monthly report delivery activity is recorded.</p>';
        else {
            echo '<table class="widefat striped"><thead><tr><th>Recorded</th><th>Delivery summary</th></tr></thead><tbody>';
            foreach (array_slice($report_activities, 0, 5) as $activity) echo '<tr><td>' . esc_html((string) ($activity['updated_at'] ?? '')) . '</td><td>' . esc_html((string) ($activity['notes'] ?? '')) . '</td></tr>';
            echo '</tbody></table>';
        }
    }

    private static function table(array $rows, array $columns, string $tab, array $sort_args = []): void {
        $actions = $tab !== 'outreach';
        echo '<div class="roxy-ad-table-wrap"><table class="widefat striped"><thead><tr>';
        foreach ($columns as $key => $label) {
            if (!$sort_args) { echo '<th scope="col">'.esc_html($label).'</th>'; continue; }
            $current = $sort_args['sort'] === $key;
            $ascending = $sort_args['order'] === 'asc';
            $next = array_merge($sort_args, ['sort'=>$key, 'order'=>$current && $ascending ? 'desc' : 'asc']);
            echo '<th scope="col"'.($current ? ' aria-sort="'.($ascending ? 'ascending' : 'descending').'"' : '').'><a href="'.esc_url(self::url($tab, $next)).'">'.esc_html($label).'<span aria-hidden="true">'.($current ? ($ascending ? ' ↑' : ' ↓') : ' ↕').'</span></a></th>';
        }
        echo ($actions ? '<th scope="col">Action</th>' : '').'</tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="' . (count($columns) + (int) $actions) . '">No matching records.</td></tr>';
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            echo '<tr>';
            foreach ($columns as $key => $_label) {
                $value = $row[$key] ?? '';
                if ($key === 'advertiser_id' || $key === 'campaign_id' || $key === 'record_id') {
                    $linked = Store::get((int)$value);
                    $value = $linked ? $linked['name'] : ((int)$value === 0 ? 'Advertising' : 'Unavailable record');
                }
                if ($key === 'modified') $value = $row['updated_at'] ?? '';
                if ($key === 'end_date' && !empty($row['ongoing'])) $value='Ongoing';
                echo '<td>';
                if (in_array($key, ['status','stage','creative_status'], true)) {
                    echo '<span class="roxy-ad-badge" data-status="'.esc_attr($value).'">'.esc_html(ucwords(str_replace('_', ' ', $value))).'</span>';
                    if (in_array('expiring', $row['views'] ?? [], true)) echo ' <span class="roxy-ad-badge" data-status="expiring">Expiring soon</span>';
                    elseif ($key === 'stage' && in_array('expired', $row['views'] ?? [], true)) echo ' <span class="roxy-ad-badge" data-status="expired">Expired campaign</span>';
                } elseif ($key === 'last_outreach') {
                    if ($value === '') echo '—';
                    else echo '<a href="'.esc_url(self::url('outreach', ['advertiser_id'=>$id,'view'=>'history'])).'">'.esc_html(self::local_time($value)).'</a><span class="roxy-ad-meta">'.esc_html($row['outreach_detail']).'</span>';
                } elseif ($key === 'name' && $actions) {
                    echo '<a href="'.esc_url(self::url($tab, ['id'=>$id])).'">'.esc_html($value).'</a>';
                } elseif ($key === 'advertiser_name') {
                    echo '<a href="'.esc_url(self::url('advertisers', ['id'=>$row['advertiser_id']])).'">'.esc_html($value).'</a>';
                } elseif ($key === 'email' && $tab === 'advertisers') {
                    if (!empty($row['contact'])) echo esc_html($row['contact']).'<br>';
                    echo esc_html($value ?: (($row['phone'] ?? '') ?: '—'));
                } elseif ($key === 'total' && $value !== '') {
                    echo esc_html('$'.number_format_i18n((float) $value, 2));
                } else {
                    echo esc_html(is_scalar($value) && $value !== '' ? (string) $value : '—');
                }
                echo '</td>';
            }
            if ($actions) echo '<td><a class="button" href="' . esc_url(self::url($tab, ['id'=>$id])) . '">Edit</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }

    private static function parse_date(string $value): ?\DateTimeImmutable {
        if ($value === '') return null;
        try { return new \DateTimeImmutable($value, wp_timezone()); } catch (\Throwable $e) { return null; }
    }
}
