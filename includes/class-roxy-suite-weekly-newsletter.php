<?php
namespace RoxySuite;

if (!defined('ABSPATH')) exit;

final class WeeklyNewsletter {
    private const PAGE = 'roxy-weekly-newsletter';
    private const ACTION = 'roxy_weekly_newsletter';
    private const CRON = 'roxy_weekly_newsletter_draft';
    private const RUNS = 'roxy_weekly_newsletter_runs';
    private const REFRESH_WEEKS = 12;
    private const LISTS = 'roxy_weekly_newsletter_lists';
    private const SUPPRESSIONS = 'roxy_weekly_newsletter_suppressions';
    private const OPTION = 'roxy_weekly_newsletter_draft';
    private const TEST_INBOX = 'newportroxy@gmail.com';
    private const BREVO_KEY = 'roxy_weekly_newsletter_brevo_key';
    private const DAILY_LIMIT = 300;

    public static function init(): void {
        add_action('admin_menu', [self::class, 'menu'], 20);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
        add_action('init', [self::class, 'schedule']);
        add_action(self::CRON, [self::class, 'scheduled_draft']);
        add_action('roxy_weekly_newsletter_stats', [self::class, 'refresh_campaign_stats']);
        if (!wp_next_scheduled('roxy_weekly_newsletter_stats')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'roxy_weekly_newsletter_stats');
        }
    }

    public static function menu(): void {
        if (!roxy_suite_module_enabled('show_tickets')) return;
        add_submenu_page('roxy-suite', 'Weekly Newsletter', 'Weekly Newsletter', roxy_suite_admin_capability(), self::PAGE, [self::class, 'render']);
    }

    public static function schedule(): void {
        if (!roxy_suite_module_enabled('show_tickets') || wp_next_scheduled(self::CRON)) return;
        $now = current_datetime();
        $next = $now->modify('saturday this week')->setTime(11, 0);
        if ($next <= $now) $next = $next->modify('+7 days');
        wp_schedule_single_event($next->getTimestamp(), self::CRON);
    }

    public static function scheduled_draft(): void {
        self::schedule();
        if (!roxy_suite_module_enabled('show_tickets')) return;
        $draft = self::refresh();
        self::schedule_run($draft);
    }

    private static function start(string $value, \DateTimeZone $zone): ?\DateTimeImmutable {
        foreach (['Y-m-d\\TH:i', 'Y-m-d\\TH:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, $zone);
            if ($date && $date->format($format) === $value) return $date;
        }
        return null;
    }

    public static function build(\DateTimeImmutable $now): array {
        $end = $now->modify('+7 days');
        $groups = [];
        $showings = get_posts([
            'post_type' => 'roxy_showing', 'post_status' => 'publish', 'has_password' => false,
            'posts_per_page' => -1, 'meta_key' => '_roxy_start',
            'orderby' => ['meta_value' => 'ASC', 'ID' => 'ASC'],
            'meta_query' => [
                ['key' => '_roxy_start', 'value' => $now->format('Y-m-d\\TH:i'), 'compare' => '>='],
                ['key' => '_roxy_start', 'value' => $end->format('Y-m-d\\TH:i:s'), 'compare' => '<='],
            ],
        ]);
        foreach ($showings as $post) {
            $id = (int) $post->ID;
            $start = self::start((string) get_post_meta($id, '_roxy_start', true), $now->getTimezone());
            if (!$start || $start < $now || $start >= $end) continue;
            $parent = (int) get_post_meta($id, '_roxy_event_id', true);
            if ($parent && (get_post_type($parent) !== 'roxy_st_event' || get_post_status($parent) !== 'publish' || (string) get_post_field('post_password', $parent) !== '')) continue;
            $title = trim(wp_strip_all_tags(get_the_title($id)));
            $entry = $parent ?: $id;
            $heading = $parent ? trim(wp_strip_all_tags(get_the_title($parent))) : $title;
            $profile = get_post_meta($id, '_roxy_pricing_profile', true);
            $kind = $parent || in_array($profile, ['live_event', 'free_event'], true) ? 'event' : 'movie';
            $key = $parent ? 'event:' . $parent : $kind . ':' . strtolower($title);
            $url = get_permalink($entry);
            if ($heading === '' || !$url) continue;
            $poster = get_the_post_thumbnail_url($entry, 'medium') ?: get_the_post_thumbnail_url($id, 'medium') ?: '';
            if (!isset($groups[$key])) $groups[$key] = ['title' => $heading, 'poster' => $poster, 'url' => $url, 'times' => []];
            if (!$groups[$key]['poster'] && $poster) $groups[$key]['poster'] = $poster;
            $label = wp_date('D, M j', $start->getTimestamp(), $now->getTimezone()) . ' at ' . wp_date('g:i a', $start->getTimestamp(), $now->getTimezone());
            if ($parent && $title !== $heading) $label .= ' - ' . $title;
            $groups[$key]['times'][] = ['label' => $label, 'url' => $url, 'showing_id'=>$id];
        }
        return [
            'created' => $now->format(DATE_ATOM),
            'range' => $now->format('M j') . ' to ' . $end->format('M j, Y'),
            'subject' => 'This Week at the Roxy | ' . $now->format('M j'),
            'groups' => array_values($groups),
        ];
    }

    public static function refresh(): array {
        $start = self::batch_plan(current_datetime(), 1)['days'][0]['date'];
        $draft = self::build($start);
        update_option(self::OPTION, $draft, false);
        return $draft;
    }

    private static function revision(array $draft): string {
        return hash('sha256', wp_json_encode($draft));
    }

    private static function tagged_url(string $url, string $week, string $content): string {
        return add_query_arg(['utm_source'=>'brevo','utm_medium'=>'email',
            'utm_campaign'=>'roxy-weekly-'.$week,'utm_content'=>$content], $url);
    }

    // Freeze the showing IDs and link destinations with each issue, not the mutable preview.
    private static function issue(array $draft, string $week): array {
        $titles = [];
        foreach ($draft['groups'] as $index=>&$group) {
            $code = 'title'.($index+1);
            $titles[$code] = ['name'=>$group['title'],'ids'=>array_column($group['times'],'showing_id'),
                'urls'=>array_values(array_unique(array_merge([$group['url']],array_column($group['times'],'url'))))];
            $group['url'] = self::tagged_url($group['url'],$week,$code);
            foreach ($group['times'] as &$time) $time['url'] = self::tagged_url($time['url'],$week,$code);
            unset($time);
        }
        unset($group);
        $titles['schedule'] = ['name'=>'Tickets & Schedule','ids'=>[],'urls'=>[home_url('/tickets/')]];
        $draft['schedule_url'] = self::tagged_url(home_url('/tickets/'),$week,'schedule');
        return [$draft,$titles];
    }

    public static function email(array $draft, bool $test = true, bool $brevo = false): string {
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
            . '<body style="margin:0;background:#f1f2f3;font-family:Arial,sans-serif;color:#1d2327">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:20px 10px">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff">'
            . '<tr><td style="padding:24px;background:#201d20;color:#ffffff;border-top:5px solid #bd3248">'
            . '<p style="margin:0 0 8px;font-size:13px;font-weight:bold">NEWPORT ROXY THEATER</p>'
            . '<h1 style="margin:0 0 8px;font-size:28px">This Week at the Roxy</h1>'
            . '<p style="margin:0;font-size:15px">' . esc_html($draft['range']) . '</p></td></tr>';
        if ($test) $html .= '<tr><td style="padding:12px 24px;background:#fff1ca;color:#322600;font-size:14px"><strong>Staff test</strong> &middot; Not sent to subscribers</td></tr>';
        if (!$draft['groups']) $html .= '<tr><td style="padding:24px">No showings are currently listed for this week.</td></tr>';
        foreach ($draft['groups'] as $group) {
            $html .= '<tr><td style="padding:20px 24px;border-bottom:1px solid #dcdcde">'
                . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>';
            if ($group['poster']) $html .= '<td width="96" valign="top" style="padding-right:14px"><img width="96" src="' . esc_url($group['poster']) . '" alt="" style="display:block;width:96px;max-width:100%;height:auto"></td>';
            $html .= '<td valign="top"><h2 style="font-size:19px;margin:0 0 8px"><a style="color:#812437" href="' . esc_url($group['url']) . '">' . esc_html($group['title']) . '</a></h2>';
            foreach ($group['times'] as $time) {
                $html .= '<p style="margin:0 0 5px;font-size:14px;line-height:1.4"><a style="color:#32383c" href="' . esc_url($time['url']) . '">' . esc_html($time['label']) . '</a></p>';
            }
            $html .= '</td></tr></table></td></tr>';
        }
        return $html . '<tr><td align="center" style="padding:24px"><a style="display:inline-block;background:#812437;color:#ffffff;font-weight:bold;padding:12px 20px;text-decoration:none;border-radius:4px" href="'
            . esc_url($draft['schedule_url'] ?? home_url('/tickets/')) . '">Tickets &amp; Schedule</a></td></tr>'
            . '<tr><td align="center" style="background:#f6f7f7;padding:16px;font-size:13px">Newport Roxy Theater &middot; '
            . ($brevo ? '120 S Washington Ave, Newport, WA 99156<br><a href="{{ unsubscribe }}">Unsubscribe</a>' : 'Newport, WA')
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    public static function send_test(array $draft): bool {
        if (empty($draft['groups'])) return false;
        return wp_mail(self::TEST_INBOX, '[TEST] ' . $draft['subject'], self::email($draft), ['Content-Type: text/html; charset=UTF-8']);
    }

    public static function batch_plan(\DateTimeImmutable $now, int $count): array {
        $sunday = $now->modify('sunday this week')->setTime(15, 0);
        if ($sunday <= $now) $sunday = $sunday->modify('+7 days');
        $remaining = max(0, $count);
        $days = [];
        for ($i = 0; $i < 6; $i++) {
            $size = min(self::DAILY_LIMIT, $remaining);
            $slot = $sunday->modify('+' . $i . ' days')->setTime($i === 0 ? 15 : 10, 0);
            $days[] = ['date' => $slot, 'count' => $size];
            $remaining -= $size;
        }
        return ['days' => $days, 'overflow' => $remaining];
    }

    private static function brevo_key(): string {
        if (defined('ROXY_NEWSLETTER_BREVO_API_KEY')) return trim((string) ROXY_NEWSLETTER_BREVO_API_KEY);
        $saved = get_option(self::BREVO_KEY, '');
        $raw = is_string($saved) ? base64_decode($saved, true) : false;
        if (!$raw || strlen($raw) < 29 || !function_exists('openssl_decrypt')) return '';
        return (string) openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', wp_salt('auth'), true),
            OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::BREVO_KEY);
    }

    private static function save_brevo_key(string $key): bool {
        if (!function_exists('openssl_encrypt') || !preg_match('/\A[a-zA-Z0-9._-]{24,255}\z/', $key)) return false;
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt($key, 'aes-256-gcm', hash('sha256', wp_salt('auth'), true),
            OPENSSL_RAW_DATA, $iv, $tag, self::BREVO_KEY);
        return $encrypted !== false && update_option(self::BREVO_KEY, base64_encode($iv . $tag . $encrypted), false);
    }

    private static function brevo_request(string $key, string $path, array $payload, int $expected, string $method = 'POST'): array|string {
        $args = [
            'headers' => ['api-key' => $key, 'Content-Type' => 'application/json'],
            'timeout' => 20, 'redirection' => 0,
        ];
        if ($method !== 'GET') $args['body'] = wp_json_encode($payload);
        $response = wp_remote_request('https://api.brevo.com/v3/' . $path, $args + ['method' => $method]);
        if (is_wp_error($response)) return 'brevo_connection';
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== $expected) return 'brevo_http_' . $status;
        if ($status === 204) return [];
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($body) ? $body : [];
    }

    private static function subscribed_contacts(): array|string {
        if (!function_exists('mailchimp_get_api_key') || !function_exists('mailchimp_get_list_id')) return 'audience_missing';
        $key = (string) mailchimp_get_api_key();
        $list = (string) mailchimp_get_list_id();
        if (!preg_match('/-((?:us)[0-9]+)$/D', $key, $match) || !preg_match('/^[a-zA-Z0-9]+$/D', $list)) return 'audience_missing';
        $contacts = $excluded = [];
        for ($offset = 0; ; $offset += 1000) {
            $response = wp_remote_get('https://' . $match[1] . '.api.mailchimp.com/3.0/lists/' . rawurlencode($list)
                . '/members?count=1000&offset=' . $offset
                . '&fields=members.email_address,members.status,total_items', [
                    'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
                    'timeout' => 20, 'redirection' => 0,
                ]);
            if (is_wp_error($response)) return 'audience_connection';
            if ((int) wp_remote_retrieve_response_code($response) !== 200) return 'audience_unavailable';
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (!is_array($data) || !isset($data['members']) || !is_array($data['members'])) return 'audience_unavailable';
            foreach ($data['members'] as $member) {
                $email = strtolower(trim((string) ($member['email_address'] ?? '')));
                if (!is_email($email)) continue;
                if (($member['status'] ?? '') === 'subscribed') $contacts[$email] = $email;
                else $excluded[$email] = true;
            }
            if (count($data['members']) < 1000) break;
        }
        $square = self::square_contacts($excluded);
        if (is_string($square)) return $square;
        foreach ($square as $email) $contacts[$email] = $email;
        $emails = array_values(array_diff_key($contacts, $excluded));
        sort($emails, SORT_STRING);
        return $emails;
    }

    private static function square_contacts(array &$excluded): array|string {
        if (!class_exists('\\RoxyGrosses\\Settings') || !\RoxyGrosses\Settings::has_square_access_token()) return 'square_unavailable';
        $settings = \RoxyGrosses\Settings::get_all();
        $base = ($settings['square_environment'] ?? 'production') === 'sandbox'
            ? 'https://connect.squareupsandbox.com' : 'https://connect.squareup.com';
        $token = \RoxyGrosses\Settings::square_access_token();
        $emails = [];
        $cursor = '';
        do {
            $payload = ['limit' => 100];
            if ($cursor !== '') $payload['cursor'] = $cursor;
            $response = wp_remote_post($base . '/v2/customers/search', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'Square-Version' => '2026-01-22',
                ],
                'body' => wp_json_encode($payload), 'timeout' => 25, 'redirection' => 0,
            ]);
            if (is_wp_error($response)) return 'square_connection';
            $status = (int) wp_remote_retrieve_response_code($response);
            if ($status === 401 || $status === 403) return 'square_customer_permission';
            if ($status !== 200) return 'square_unavailable';
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (!is_array($data) || !isset($data['customers']) || !is_array($data['customers'])) return 'square_unavailable';
            foreach ($data['customers'] as $customer) {
                $email = strtolower(trim((string) ($customer['email_address'] ?? '')));
                if (!is_email($email)) continue;
                $unsubscribed = $customer['preferences']['email_unsubscribed'] ?? null;
                if ($unsubscribed === true) $excluded[$email] = true;
                if ($unsubscribed === false) $emails[$email] = $email;
            }
            $next = $data['cursor'] ?? '';
            if ($next !== '' && !is_string($next)) return 'square_unavailable';
            $cursor = (string) $next;
        } while ($cursor !== '');
        return array_values($emails);
    }

    private static function newsletter_lists(string $key): array|string {
        $lists = self::brevo_request($key, 'contacts/lists?limit=50&offset=0', [], 200, 'GET');
        if (is_string($lists)) return $lists;
        $folders = self::brevo_request($key, 'contacts/folders?limit=50&offset=0', [], 200, 'GET');
        if (is_string($folders)) return $folders;
        $folder_id = (int) ($folders['folders'][0]['id'] ?? 0);
        if ($folder_id < 1) return 'folder_unavailable';
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $name = 'Roxy Weekly Newsletter Batch ' . $i;
            foreach (($lists['lists'] ?? []) as $list) if (($list['name'] ?? '') === $name) $ids[$i] = (int) $list['id'];
        }
        for ($i = 1; $i <= 6; $i++) {
            if (!empty($ids[$i])) continue;
            $created = self::brevo_request($key, 'contacts/lists', ['folderId' => $folder_id, 'name' => 'Roxy Weekly Newsletter Batch ' . $i], 201);
            if (is_string($created) || empty($created['id'])) return is_string($created) ? $created : 'list_create_failed';
            $ids[$i] = (int) $created['id'];
        }
        ksort($ids);
        update_option(self::LISTS, array_values($ids), false);
        return array_values($ids);
    }

    private static function wait_for_process(string $key, int $process_id): array|false {
        if ($process_id < 1) return false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $process = self::brevo_request($key, "processes/$process_id", [], 200, 'GET');
            if (is_string($process)) return false;
            if (($process['status'] ?? '') === 'completed') return $process;
            if (in_array(($process['status'] ?? ''), ['failed', 'error', 'cancelled'], true)) return false;
            sleep(1);
        }
        return false;
    }

    private static function members(string $key, int $list_id): array|string {
        $members = [];
        for ($offset = 0; ; $offset += 500) {
            $page = self::brevo_request($key, "contacts/lists/$list_id/contacts?limit=500&offset=$offset", [], 200, 'GET');
            if (is_string($page)) return $page;
            if (!is_array($page['contacts'] ?? null)) return 'suppression_read_failed';
            foreach ($page['contacts'] as $contact) {
                $email = strtolower(trim((string) ($contact['email'] ?? '')));
                if (!is_email($email)) return 'invalid_list_member';
                $members[$email] = !empty($contact['emailBlacklisted']) || !empty($contact['listUnsubscribed']);
            }
            if (count($page['contacts']) < 500) break;
        }
        ksort($members, SORT_STRING);
        return $members;
    }

    private static function prepare_batch(string $key, int $list_id, array $emails, array $existing): string {
        $current = self::members($key, $list_id);
        if (is_string($current)) return $current;
        $path = "contacts/lists/$list_id/contacts";
        $target = array_fill_keys($emails, false);
        ksort($target, SORT_STRING);
        if ($current === $target) return '';
        // Removing everyone from an empty list is a Brevo error. Only unlink stale members.
        foreach (array_chunk(array_keys(array_diff_key($current, $target)), 100) as $chunk) {
            $result = self::brevo_request($key, "$path/remove", ['emails' => $chunk], 201);
            if (is_string($result)) return 'remove_' . $result;
        }
        $missing = array_diff_key($target, $current);
        foreach (array_chunk(array_keys(array_intersect_key($missing, $existing)), 100) as $chunk) {
            $result = self::brevo_request($key, "$path/add", ['emails' => $chunk], 201);
            if (is_string($result)) return 'add_' . $result;
        }
        $new = array_keys(array_diff_key($missing, $existing));
        if ($new) {
            $import = self::brevo_request($key, 'contacts/import', [
                'jsonBody' => array_map(static fn($email) => ['email' => $email], $new),
                'listIds' => [$list_id], 'updateExistingContacts' => false, 'disableNotification' => true,
            ], 202);
            if (is_string($import)) return 'import_' . $import;
            if (!self::wait_for_process($key, (int) ($import['processId'] ?? 0))) return 'import_incomplete';
        }
        // A process completion or report URL alone does not establish audience membership.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($attempt) sleep(2);
            $actual = self::members($key, $list_id);
            if (is_string($actual)) return $actual;
            if ($actual === $target) return '';
        }
        return 'membership_mismatch';
    }

    private static function newsletter_suppressions(string $key, array $lists): array|string {
        $saved = get_option(self::SUPPRESSIONS, []);
        $suppressed = is_array($saved) ? $saved : [];
        $existing = [];
        for ($offset = 0; ; $offset += 1000) {
            $page = self::brevo_request($key, "contacts?limit=1000&offset=$offset", [], 200, 'GET');
            if (is_string($page)) return $page;
            $contacts = $page['contacts'] ?? null;
            if (!is_array($contacts)) return 'suppression_read_failed';
            foreach ($contacts as $contact) {
                $email = strtolower(sanitize_email((string) ($contact['email'] ?? '')));
                if ($email === '' || !is_email($email)) continue;
                $existing[$email] = true;
                if (!empty($contact['emailBlacklisted']) || !empty($contact['listUnsubscribed'])) $suppressed[$email] = true;
            }
            if (count($contacts) < 1000) break;
        }
        foreach ($lists as $list_id) {
            for ($offset = 0; ; $offset += 500) {
                $page = self::brevo_request($key, "contacts/lists/$list_id/contacts?limit=500&offset=$offset", [], 200, 'GET');
                if (is_string($page)) return $page;
                $contacts = $page['contacts'] ?? null;
                if (!is_array($contacts)) return 'suppression_read_failed';
                foreach ($contacts as $contact) {
                    $email = strtolower(sanitize_email((string) ($contact['email'] ?? '')));
                    if ($email !== '' && !empty($contact['listUnsubscribed'])) $suppressed[$email] = true;
                }
                if (count($contacts) < 500) break;
            }
        }
        update_option(self::SUPPRESSIONS, $suppressed, false);
        return ['suppressed' => $suppressed, 'existing' => $existing];
    }

    private static function previous_run_complete(): bool {
        $runs = get_option(self::RUNS, []);
        if (!is_array($runs)) return true;
        $key = self::brevo_key();
        foreach (array_slice($runs, -self::REFRESH_WEEKS) as $run) {
            if (!is_array($run) || empty($run['campaigns'])) continue;
            foreach ($run['campaigns'] as $campaign_id) {
                $campaign = self::brevo_request($key, 'emailCampaigns/' . (int) $campaign_id . '?excludeHtmlContent=true', [], 200, 'GET');
                if (is_string($campaign) || !in_array(($campaign['status'] ?? ''), ['sent', 'cancelled', 'archive'], true)) return false;
            }
        }
        return true;
    }

    private static function schedule_run(array $draft): void {
        $week = self::batch_plan(current_datetime(), 1)['days'][0]['date']->format('Y-m-d');
        $lock = 'roxy_weekly_lock_' . $week;
        if (!add_option($lock, time(), '', false)) return;
        try {
            self::queue_week($draft, $week);
        } finally {
            delete_option($lock);
        }
    }

    private static function queue_week(array $draft, string $week): void {
        if (empty($draft['groups'])) return;
        if (self::brevo_key() === '') { self::record_error('brevo_missing'); return; }
        $revision = self::revision($draft);
        $runs = get_option(self::RUNS, []);
        if (!is_array($runs)) $runs = [];
        foreach ($runs as $run) if (($run['week'] ?? '') === $week || ($run['revision'] ?? '') === $revision) return;
        if (!self::previous_run_complete()) {
            self::record_error('previous_campaign_pending');
            return;
        }
        $emails = self::subscribed_contacts();
        if (is_string($emails)) { self::record_error($emails); return; }
        if (!$emails) { self::record_error('audience_empty'); return; }
        $key = self::brevo_key();
        $lists = self::newsletter_lists($key);
        if (is_string($lists) || count(array_unique($lists)) !== 6 || min($lists) < 1) { self::record_error(is_string($lists) ? $lists : 'lists_unavailable'); return; }
        $contact_state = self::newsletter_suppressions($key, $lists);
        if (is_string($contact_state)) { self::record_error($contact_state); return; }
        $suppressed = $contact_state['suppressed'];
        $existing = $contact_state['existing'];
        $emails = array_values(array_filter($emails, static fn($email) => empty($suppressed[$email])));
        if (!$emails) { self::record_error('audience_empty'); return; }
        $plan = self::batch_plan(current_datetime(), count($emails));
        if ($plan['overflow'] > 0) { self::record_error('audience_over_limit'); return; }
        $campaign_ids = [];
        [$draft,$titles] = self::issue($draft,$week);
        $chunks = array_chunk($emails, self::DAILY_LIMIT);
        foreach ($chunks as $index => $chunk) {
            $failure = self::prepare_batch($key, (int) $lists[$index], $chunk, $existing);
            if ($failure !== '') { self::record_error('batch_' . ($index+1) . '_' . $failure); return; }
        }
        if ($plan['days'][0]['date']->format('Y-m-d') !== $week || $plan['days'][0]['date'] <= current_datetime()) {
            self::record_error('missed_window'); return;
        }
        // Reserve the week before the first remote write. Never replay an ambiguous POST.
        // Keep historical snapshots. Only the recent window is polled and used for scheduling.
        $runs[] = ['week'=>$week, 'revision'=>$revision, 'created'=>current_time('mysql'), 'titles'=>$titles,
            'campaigns'=>[], 'status'=>'preparing', 'sizes'=>array_map('count', $chunks)];
        $last = array_key_last($runs);
        if (!update_option(self::RUNS, $runs, false)) { self::record_error('reservation_failed'); return; }
        foreach ($chunks as $index => $chunk) {
            $send_at = $plan['days'][$index]['date'];
            $campaign = self::brevo_request($key, 'emailCampaigns', [
                'name' => 'Roxy Weekly | ' . $draft['range'] . ' | Batch ' . ($index + 1),
                'subject' => $draft['subject'], 'sender' => ['name' => 'Newport Roxy Theater', 'email' => 'info@newportroxy.com'],
                'replyTo' => 'info@newportroxy.com', 'htmlContent' => self::email($draft, false, true),
                'recipients' => ['listIds' => [(int) $lists[$index]]],
                'scheduledAt' => $send_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z'),
            ], 201);
            if (is_string($campaign) || empty($campaign['id'])) {
                self::record_error(is_string($campaign) ? $campaign : 'campaign_create_failed');
                return;
            }
            $campaign_id = (int) $campaign['id'];
            $campaign_ids[] = $campaign_id;
            $runs[$last]['campaigns'] = $campaign_ids;
            if (!update_option(self::RUNS, $runs, false)) { self::record_error('campaign_save_failed'); return; }
            // scheduledAt schedules on creation; verify the remote slot and list before continuing.
            $check = self::brevo_request($key, "emailCampaigns/$campaign_id?excludeHtmlContent=true", [], 200, 'GET');
            if (!is_array($check) || !in_array($check['status'] ?? '', ['queued','scheduled'], true)
                || strtotime($check['scheduledAt'] ?? '') !== $send_at->getTimestamp()
                || ($check['recipients']['lists'] ?? []) !== [(int)$lists[$index]]) {
                self::record_error('campaign_schedule_failed'); return;
            }
        }
        $runs[$last]['status'] = 'scheduled';
        update_option(self::RUNS, $runs, false);
        delete_option('roxy_weekly_newsletter_last_error');
        self::refresh_campaign_stats();
    }

    private static function record_error(string $code): void {
        if (get_option('roxy_weekly_newsletter_last_error') !== $code) {
            wp_mail(self::TEST_INBOX, 'Roxy weekly newsletter needs attention',
                'Scheduling stopped: ' . sanitize_key($code) . '. Check the Weekly Newsletter campaign report and Brevo before retrying.');
        }
        update_option('roxy_weekly_newsletter_last_error', sanitize_key($code), false);
    }

    public static function refresh_campaign_stats(): void {
        $key = self::brevo_key();
        $runs = get_option(self::RUNS, []);
        if ($key === '' || !is_array($runs)) return;
        foreach (array_slice(array_keys($runs), -self::REFRESH_WEEKS) as $index) {
            $run = &$runs[$index];
            if (empty($run['campaigns'])) continue;
            $prior = array_column($run['stats'] ?? [], null, 'id');
            $run['stats'] = [];
            $complete = true;
            foreach ($run['campaigns'] as $campaign_id) {
                $campaign = self::brevo_request($key, 'emailCampaigns/' . (int) $campaign_id . '?excludeHtmlContent=true', [], 200, 'GET');
                if (is_string($campaign) || !is_array($campaign['statistics']['globalStats'] ?? null)) {
                    $cached = $prior[$campaign_id] ?? ['id'=>$campaign_id, 'status'=>'unknown'];
                    $cached['stale'] = true;
                    $complete = false;
                    $run['stats'][] = $cached;
                    continue;
                }
                $run['stats'][] = [
                    'id' => (int) $campaign_id, 'status' => sanitize_key($campaign['status'] ?? 'unknown'),
                    'scheduledAt' => sanitize_text_field($campaign['scheduledAt'] ?? ''),
                    'statistics' => $campaign['statistics']['globalStats'] ?? [],
                    'links' => $campaign['statistics']['linksStats'] ?? null,
                ];
            }
            if ($complete) $run['refreshed_at'] = time();
            if (!empty($run['titles']) && function_exists('wc_get_orders')) {
                try {
                    $run['sales'] = self::ticket_sales($run);
                    unset($run['sales_stale']);
                } catch (\Throwable $e) {
                    $run['sales_stale'] = true;
                }
            }
        }
        unset($run);
        update_option(self::RUNS, $runs, false);
    }

    public static function send_brevo_test(array $draft): string {
        if (empty($draft['groups'])) return 'failed';
        $key = self::brevo_key();
        if ($key === '') return 'brevo_missing';
        // The test draft deliberately has no audience and no send time.
        $campaign = self::brevo_request($key, 'emailCampaigns', [
            'name' => '[ROXY TEST] ' . $draft['subject'],
            'subject' => '[BREVO TEST] ' . $draft['subject'],
            'sender' => ['name' => 'Newport Roxy Theater', 'email' => 'info@newportroxy.com'],
            'replyTo' => 'info@newportroxy.com',
            'htmlContent' => self::email($draft, true, true),
        ], 201);
        if (is_string($campaign)) return $campaign;
        $id = (int) ($campaign['id'] ?? 0);
        if ($id < 1) return 'failed';
        $result = self::brevo_request($key, "emailCampaigns/$id/sendTest", ['emailTo' => [self::TEST_INBOX]], 204);
        return is_string($result) ? $result : 'brevo_sent';
    }

    public static function handle(): void {
        if (!roxy_suite_user_can_access_admin() || !roxy_suite_module_enabled('show_tickets') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Not allowed.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $intent = sanitize_key($_POST['intent'] ?? '');
        if ($intent === 'refresh') {
            self::refresh();
            $notice = 'refreshed';
        } elseif ($intent === 'save_brevo_key') {
            if (!current_user_can('manage_options') || defined('ROXY_NEWSLETTER_BREVO_API_KEY')) wp_die('Not allowed.', '', ['response' => 403]);
            $key = $_POST['brevo_key'] ?? '';
            $notice = is_string($key) && self::save_brevo_key(trim(wp_unslash($key))) ? 'brevo_saved' : 'brevo_key_failed';
        } elseif ($intent === 'test' || $intent === 'brevo_test') {
            $draft = get_option(self::OPTION);
            $revision = $_POST['revision'] ?? '';
            if (!is_string($revision)) $revision = '';
            if (!is_array($draft) || !hash_equals(self::revision($draft), $revision)) {
                $notice = 'changed';
            } else {
                $notice = $intent === 'brevo_test' ? self::send_brevo_test($draft) : (self::send_test($draft) ? 'sent' : 'failed');
            }
        } elseif ($intent === 'refresh_stats') {
            self::refresh_campaign_stats();
            $notice = 'stats_refreshed';
        } else wp_die('Unknown newsletter action.', '', ['response' => 400]);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'notice' => $notice], admin_url('admin.php')));
        exit;
    }

    private const COUNTERS = ['sent','delivered','uniqueViews','uniqueClicks','hardBounces','softBounces','unsubscriptions'];

    private static function report(array $run): array {
        $stats = array_column($run['stats'] ?? [], null, 'id');
        $sizes = $run['sizes'] ?? [];
        $totals = array_fill_keys(self::COUNTERS, 0);
        $rows = [];
        $active = $queued = $done = 0;
        $partial = $stale = false;
        foreach (array_unique($run['campaigns'] ?? []) as $index=>$id) {
            $batch = $stats[$id] ?? ['id'=>$id, 'status'=>'unknown'];
            $values = $batch['statistics'] ?? [];
            $status = $batch['status'] ?? 'unknown';
            $stale = $stale || !empty($batch['stale']);
            $batch['size'] = $sizes[$index] ?? null;
            // Brevo returns zero-filled reports even for future campaigns.
            if (in_array($status, ['queued','scheduled','draft'], true) && empty($values['sent'])) {
                $queued++;
                $batch['statistics'] = [];
                if ($status === 'draft') $partial = true;
            } elseif (!$values) {
                $partial = true;
            } else {
                $active++;
                if (in_array($status, ['sent','archive'], true)) $done++;
                elseif (!in_array($status, ['running','sending','queued'], true)) $partial = true;
                foreach (self::COUNTERS as $field) {
                    if (!is_numeric($values[$field] ?? null)) {
                        $partial = true;
                        $totals[$field] = null;
                    } elseif (isset($totals[$field])) {
                        $totals[$field] += (int)$values[$field];
                    }
                }
            }
            $rows[] = $batch;
        }
        if (!$active) $totals = [];
        $planned = count($sizes) ?: count($rows);
        $label = $queued === $planned ? 'Queued' : ($done === $planned ? 'Sent' : 'In progress');
        if ($partial || !$planned || count($rows) !== $planned) $label = 'Partial report';
        if ($stale) $label .= ' (stale)';
        return ['status'=>$label, 'rows'=>$rows, 'planned'=>$planned, 'done'=>$done,
            'size'=>$sizes ? array_sum($sizes) : null, 'statistics'=>$totals];
    }

    private static function report_cells(array $item): void {
        $s = $item['statistics'] ?? [];
        $number = static fn($n)=>is_numeric($n) ? number_format_i18n((int)$n) : '&mdash;';
        echo '<td>'.$number($item['size']).'</td>';
        foreach (['sent','delivered','uniqueViews','uniqueClicks'] as $field) {
            echo '<td>'.$number($s[$field] ?? null);
            if (in_array($field,['uniqueViews','uniqueClicks'],true) && isset($s[$field]) && ($s['delivered'] ?? 0)>0) {
                echo ' <small>('.number_format_i18n(100*$s[$field]/$s['delivered'],1).'%)</small>';
            }
            echo '</td>';
        }
        $bounces = isset($s['hardBounces'],$s['softBounces']) ? $s['hardBounces']+$s['softBounces'] : null;
        foreach ([$bounces,$s['hardBounces']??null,$s['softBounces']??null,$s['unsubscriptions']??null] as $n) {
            echo '<td>'.$number($n).'</td>';
        }
    }

    private static function trend_data(array $runs): array {
        $weeks = [];
        foreach (array_slice($runs, -self::REFRESH_WEEKS) as $run) {
            $report = self::report($run);
            $date = $run['week'] ?? ($report['rows'][0]['scheduledAt'] ?? '');
            if (!$date) continue;
            $start = (new \DateTimeImmutable($date, wp_timezone()))->setTimezone(wp_timezone())->setTime(0, 0);
            $stats = $report['statistics'];
            $rate = static fn($n,$d) => isset($stats[$n]) && ($stats[$d] ?? 0) > 0
                ? 100 * $stats[$n] / $stats[$d] : null;
            $weeks[$start->format('Y-m-d')] = [
                'date'=>$start, 'status'=>$report['status'], 'subscribers'=>$report['size'],
                'delivery'=>$rate('delivered','sent'), 'opens'=>$rate('uniqueViews','delivered'),
                'clicks'=>$rate('uniqueClicks','delivered'),
            ];
        }
        if (!$weeks) return [];
        ksort($weeks);
        // Keep empty weeks on the time axis, without drawing a line across them.
        $end = end($weeks)['date'];
        $first = max(reset($weeks)['date'], $end->modify('-11 weeks'));
        $points = [];
        for ($date=$first; $date <= $end; $date=$date->modify('+1 week')) {
            $points[] = $weeks[$date->format('Y-m-d')] ?? ['date'=>$date];
        }
        return $points;
    }

    private static function render_trends(array $runs): void {
        $weeks = self::trend_data($runs);
        if (!$weeks) return;
        echo <<<'HTML'
<style>
.roxy-trends{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}
.roxy-trends figure{background:white;border:1px solid #dcdcde;margin:0;padding:16px;border-radius:5px;min-width:0}
.roxy-trends figcaption{font-weight:600;color:#3c434a}
.roxy-trends strong{font-size:24px;line-height:1.6;color:#1d2327}
.roxy-trends small{font-size:12px;color:#50575e}
.roxy-trends .plot{height:92px;position:relative;margin:8px 0}
.roxy-trends .axis{display:flex;justify-content:space-between;gap:6px}
.roxy-trends .point{position:absolute;top:0;height:100%;cursor:crosshair}
.roxy-trends .point:before{content:"";position:absolute;top:var(--y);left:50%;width:7px;height:7px;border-radius:50%;background:var(--ink);border:1px solid white;transform:translate(-50%,-50%)}
.roxy-trends .point:is(:hover,:focus):after{content:attr(aria-label);position:absolute;bottom:100%;left:var(--anchor);transform:translateX(calc(-1 * var(--anchor)));background:#1d2327;color:white;font-size:12px;padding:6px 9px;border-radius:4px;white-space:nowrap;z-index:1}
@media(max-width:1280px){.roxy-trends{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){.roxy-trends{grid-template-columns:1fr}}
</style>
<div class="roxy-trends">
HTML;
        $metrics = ['subscribers'=>['Subscribers','#245da3'], 'delivery'=>['Delivery rate','#007565'],
            'opens'=>['Open rate','#823358'], 'clicks'=>['Click rate','#a64b08']];
        foreach ($metrics as $key=>[$label,$color]) {
            $percent = $key !== 'subscribers';
            $format = static fn($v)=>number_format_i18n($v, $percent ? 1 : 0).($percent ? '%' : '');
            $values = [];
            foreach ($weeks as $i=>$week) if (isset($week[$key])) $values[$i] = $week[$key];
            echo '<figure style="--ink:'.$color.'"><figcaption>'.esc_html($label).'</figcaption>';
            if (!$values) {
                echo '<strong>&mdash;</strong><br><small>'.($key==='delivery' ? 'Awaiting sends' : 'Awaiting deliveries').'</small></figure>';
                continue;
            }
            $last = array_key_last($values);
            $latest = $weeks[$last];
            echo '<strong>'.esc_html($format($values[$last])).'</strong>';
            if (isset($values[$last-1])) {
                $change = round($values[$last]-$values[$last-1], $percent ? 1 : 0);
                echo ' <small>'.($change>0 ? '+' : '').number_format_i18n($change,$percent ? 1 : 0).($percent?' pp':'').' vs prior week</small>';
            }
            echo '<br><small>'.esc_html($latest['date']->format('M j').' · '.$latest['status']).'</small>';
            $min = min($values);
            $max = max($values);
            $width = 100 / count($weeks);
            $path = '';
            $dots = '';
            foreach ($values as $i=>$v) {
                $x = ($i+0.5)*$width;
                $y = $max==$min ? 50 : 90-80*($v-$min)/($max-$min);
                $path .= (isset($values[$i-1])?'L':'M').$x.' '.$y.' ';
                $tip = $weeks[$i]['date']->format('M j, Y').': '.$format($v).' · '.$weeks[$i]['status'];
                $dots .= '<span class="point" tabindex="0" role="img" aria-label="'.esc_attr($tip).'" style="left:'.($i*$width).'%;width:'.$width.'%;--y:'.$y.'%;--anchor:'.$x.'%"></span>';
            }
            echo '<div class="plot"><svg aria-hidden="true" width="100%" height="100%" viewBox="0 0 100 100" preserveAspectRatio="none">'
                .'<path d="M0 10H100M0 50H100M0 90H100" stroke="#e4e6e9" vector-effect="non-scaling-stroke"/>'
                .'<path d="'.$path.'" fill="none" stroke="'.$color.'" stroke-width="2" vector-effect="non-scaling-stroke"/></svg>'.$dots.'</div>';
            echo '<small class="axis"><span>'.$weeks[0]['date']->format('M j').'</span>';
            if (count($weeks)>1) echo '<span>'.end($weeks)['date']->format('M j').'</span>';
            echo '</small></figure>';
        }
        echo '</div>';
    }

    private static function render_reports(): void {
        $runs = get_option(self::RUNS, []);
        echo '<h2>Weekly results</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        echo '<button class="button" type="submit" name="intent" value="refresh_stats">Refresh campaign reports</button>';
        $updated = is_array($runs) ? (int) (end($runs)['refreshed_at'] ?? 0) : 0;
        if ($updated) echo ' &nbsp; Last full update: '.esc_html(wp_date('M j, Y, g:i a', $updated));
        echo '</form>';
        if (!$runs || !is_array($runs)) { echo '<p>No scheduled newsletter campaigns yet.</p>'; return; }
        self::render_trends($runs);
        self::report_table(array_slice($runs, -self::REFRESH_WEEKS));
        $archive = array_slice($runs, 0, -self::REFRESH_WEEKS);
        if ($archive) {
            echo '<details style="margin:16px 0"><summary style="cursor:pointer;font-weight:600">Archived weekly results ('.count($archive).')</summary>';
            self::report_table($archive, true);
            echo '</details>';
        }
    }

    private static function ticket_sales(array $run): array {
        $campaign = 'roxy-weekly-'.$run['week'];
        $meta = '_wc_order_attribution_utm_campaign';
        if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $ids = wc_get_orders(['return'=>'ids','limit'=>-1,'type'=>'shop_order','status'=>wc_get_is_paid_statuses(),
                'meta_query'=>[['key'=>$meta,'value'=>$campaign]]]);
        } else {
            $ids = get_posts(['post_type'=>'shop_order','post_status'=>array_map(static fn($s)=>'wc-'.$s,wc_get_is_paid_statuses()),
                'fields'=>'ids','posts_per_page'=>-1,'meta_key'=>$meta,'meta_value'=>$campaign]);
        }
        $sales = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order || !$order->is_paid() || $order->get_meta($meta)!==$campaign
                || $order->get_meta('_wc_order_attribution_utm_source')!=='brevo'
                || $order->get_meta('_wc_order_attribution_utm_medium')!=='email') continue;
            $code = (string)$order->get_meta('_wc_order_attribution_utm_content');
            if (!isset($run['titles'][$code])) continue;
            $lines = [];
            foreach ($order->get_items() as $item) {
                $show = (int)get_post_meta($item->get_product_id(), ROXY_ST_META_SHOWING_ID, true);
                if (!$show) continue;
                $lines[] = [$show, (int)$item->get_quantity() - abs((int)$order->get_qty_refunded_for_item($item->get_id())),
                    (int)round(100*((float)$item->get_total()-abs((float)$order->get_total_refunded_for_item($item->get_id()))))];
            }
            self::credit_order($sales,$run['titles'],$code,$lines);
        }
        return $sales;
    }

    private static function credit_order(array &$sales, array $titles, string $code, array $lines): void {
        $counted = false;
        foreach ($lines as [$show,$qty,$cents]) {
            if ($qty <= 0 || $cents <= 0 || !$show) continue;
            if ($code !== 'schedule' && !in_array($show,$titles[$code]['ids'],true)) continue;
            $sales[$code] ??= ['orders'=>0,'tickets'=>0,'cents'=>0];
            if (!$counted) $sales[$code]['orders']++;
            $counted = true;
            $sales[$code]['tickets'] += $qty;
            $sales[$code]['cents'] += $cents;
        }
    }

    private static function title_clicks(array $run): array {
        $clicks = [];
        $paths = [];
        foreach ($run['titles'] as $code=>$title) {
            foreach ($title['urls'] as $url) $paths[rtrim($url,'/')] = $code;
        }
        foreach ($run['stats'] ?? [] as $batch) {
            if (empty($batch['statistics']['sent'])) continue;
            if (!is_array($batch['links'] ?? null)) return [];
            if (!$clicks) $clicks = array_fill_keys(array_keys($run['titles']),0);
            foreach ($batch['links'] as $url=>$stats) {
                $path = rtrim(explode('?',html_entity_decode($url),2)[0],'/');
                if (isset($paths[$path]) && is_numeric($stats['nbClick'] ?? null)) {
                    $clicks[$paths[$path]] += (int)$stats['nbClick'];
                }
            }
        }
        return $clicks;
    }

    private static function title_report(array $run): void {
        if (empty($run['titles'])) return;
        $clicks = self::title_clicks($run);
        echo '<details open><summary style="cursor:pointer;color:#135e96">Movies and events &middot; Clicks and ticket sales</summary>';
        echo '<table class="widefat striped"><thead><tr><th>Newsletter link</th><th>Link clicks</th><th>Paid orders</th><th>Tickets sold</th><th>Ticket revenue</th><th>Orders / clicks</th></tr></thead><tbody>';
        foreach ($run['titles'] as $code=>$title) {
            $sales = $run['sales'][$code] ?? ['orders'=>0,'tickets'=>0,'cents'=>0];
            $available = isset($run['sales']) && (!empty($sales['orders']) || !empty(array_filter(array_column(array_column($run['stats'] ?? [],'statistics'),'sent'))));
            echo '<tr><th scope="row">'.esc_html($title['name']).'</th><td>'.(isset($clicks[$code]) ? number_format_i18n($clicks[$code]) : '&mdash;').'</td>';
            echo '<td>'.($available ? number_format_i18n($sales['orders']) : '&mdash;').'</td><td>'.($available ? number_format_i18n($sales['tickets']) : '&mdash;').'</td>';
            echo '<td>'.($available ? '$'.number_format_i18n($sales['cents']/100,2) : '&mdash;').'</td>';
            echo '<td>'.($available && !empty($clicks[$code]) ? number_format_i18n(100*$sales['orders']/$clicks[$code],1).'%' : '&mdash;').'</td></tr>';
        }
        echo '</tbody></table><p class="description">'.(!empty($run['sales_stale'])?'Sales refresh failed. ':'').'Clicks include repeat visits. Orders use WooCommerce checkout attribution. Ticket totals exclude tax and deduct item refunds.</p></details>';
    }

    private static function report_table(array $runs, bool $archived = false): void {
        $columns = '<th>Status</th><th>Audience</th><th>Sent</th><th>Delivered</th><th>Unique opens</th><th>Unique clicks</th><th>Bounced</th><th>Hard</th><th>Soft</th><th>Unsubscribed</th>';
        echo '<div style="overflow:auto;margin-top:12px"><table class="widefat" style="min-width:1130px"><thead><tr><th>Week of</th>'.$columns.'</tr></thead><tbody>';
        foreach (array_reverse($runs) as $run) {
            $report = self::report($run);
            $date = $run['week'] ?? ($report['rows'][0]['scheduledAt'] ?? $run['created'] ?? '');
            $week = $date ? wp_date('M j, Y', (new \DateTimeImmutable($date,wp_timezone()))->getTimestamp()) : 'Unknown';
            if ($archived && !empty($run['refreshed_at'])) $week .= ' (as of '.wp_date('M j, Y', $run['refreshed_at']).')';
            echo '<tr style="background:#f0f6fc"><th scope="row"><strong>'.esc_html($week).'</strong></th><td>'.esc_html($report['status']).'</td>';
            self::report_cells($report);
            echo '</tr><tr><td colspan="11">';
            self::title_report($run);
            echo '<details><summary style="cursor:pointer;color:#135e96">'.(int)$report['done'].' of '.(int)$report['planned'].' batches sent</summary>';
            echo '<table class="widefat striped"><thead><tr><th>Batch / scheduled</th>'.$columns.'</tr></thead><tbody>';
            foreach ($report['rows'] as $batch) {
                $ts = strtotime($batch['scheduledAt'] ?? '');
                echo '<tr><th scope="row">#'.(int)$batch['id'].' &middot; '.esc_html($ts ? wp_date('D M j, g:i a',$ts) : 'Unknown').'</th>';
                echo '<td>'.esc_html(ucfirst($batch['status']).(!empty($batch['stale']) ? ' (stale)' : '')).'</td>';
                self::report_cells($batch);
                echo '</tr>';
            }
            echo '</tbody></table></details></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function render(): void {
        if (!roxy_suite_user_can_access_admin() || !roxy_suite_module_enabled('show_tickets')) return;
        $draft = get_option(self::OPTION);
        $last_error = sanitize_key((string) get_option('roxy_weekly_newsletter_last_error', ''));
        $connected = self::brevo_key() !== '' && function_exists('mailchimp_get_api_key') && function_exists('mailchimp_get_list_id')
            && (string) mailchimp_get_api_key() !== '' && (string) mailchimp_get_list_id() !== '';
        $automation_status = $last_error !== '' ? 'Paused — connection needs attention' : ($connected ? 'On' : 'Waiting for connection');
        echo '<div class="wrap"><h1>Weekly Newsletter</h1><p><strong>Automatic weekly sends: ' . esc_html($automation_status) . '</strong> &middot; Brevo batches: up to 300 per day, Sunday afternoon and Monday–Friday mornings &middot; Tests: ' . esc_html(self::TEST_INBOX) . '</p>';
        $notice = sanitize_key($_GET['notice'] ?? '');
        $messages = ['refreshed' => 'Draft refreshed.', 'sent' => 'The test email was accepted by the mail service.',
            'changed' => 'The draft changed. Review this preview before sending a test.', 'failed' => 'The test email could not be sent.',
            'brevo_saved' => 'Brevo key saved. Send a test to verify the connection.',
            'brevo_key_failed' => 'The Brevo API key could not be saved.', 'brevo_missing' => 'A Brevo API key is required.',
            'brevo_connection' => 'Brevo did not confirm the request. Check Brevo and the inbox before retrying.',
            'brevo_sent' => 'Brevo accepted the test for the Roxy inbox. No subscribers were emailed.',
            'stats_refreshed' => 'Campaign reports refreshed.'];
        if (preg_match('/^brevo_http_(\d{3})$/', $notice, $match)) {
            $messages[$notice] = 'Brevo returned HTTP ' . $match[1] . '. Check the API key, verified sender, and campaign access in Brevo.';
        }
        if (isset($messages[$notice])) echo '<div class="notice ' . (in_array($notice, ['refreshed', 'sent', 'brevo_saved', 'brevo_sent'], true) ? 'notice-success' : 'notice-error') . '"><p>' . esc_html($messages[$notice]) . '</p></div>';
        self::render_reports();
        $has_key = self::brevo_key() !== '';
        echo '<h2>Brevo</h2><p>' . ($has_key ? 'Connected' : 'Not connected') . ' &middot; Audience sources: subscribed Mailchimp contacts + opted-in Square customers, deduplicated and filtered against Brevo suppressions</p>';
        if (current_user_can('manage_options') && !defined('ROXY_NEWSLETTER_BREVO_API_KEY')) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
            wp_nonce_field(self::ACTION);
            echo '<p><label for="roxy-brevo-key">Brevo API key</label> <input id="roxy-brevo-key" type="password" name="brevo_key" autocomplete="new-password" required> ';
            echo '<button class="button" type="submit" name="intent" value="save_brevo_key">' . ($has_key ? 'Replace key' : 'Save key') . '</button></p></form>';
        }
        $capacity = self::batch_plan(current_datetime(), self::DAILY_LIMIT * 6);
        echo '<p><strong>Batch capacity:</strong> ';
        $labels = [];
        foreach ($capacity['days'] as $day) $labels[] = $day['date']->format('D, M j g:i a') . ': up to ' . $day['count'];
        echo esc_html(implode(' | ', $labels)) . '.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        if (is_array($draft)) echo '<input type="hidden" name="revision" value="' . esc_attr(self::revision($draft)) . '">';
        echo '<p><button class="button" type="submit" name="intent" value="refresh">Refresh draft</button> ';
        if (!empty($draft['groups'])) {
            if ($has_key) echo '<button class="button button-primary" type="submit" name="intent" value="brevo_test">Send Brevo test to Roxy inbox</button> ';
            echo '<button class="button" type="submit" name="intent" value="test">Send Gmail test to Roxy inbox</button>';
        }
        echo '</p></form>';
        if (is_array($draft)) {
            echo '<p><strong>Subject:</strong> ' . esc_html($draft['subject']) . '</p>';
            echo '<iframe title="Weekly newsletter preview" sandbox="" style="display:block;width:100%;max-width:710px;height:740px;border:1px solid #c3c4c7" srcdoc="' . esc_attr(self::email($draft, false)) . '"></iframe>';
        } else echo '<p>No draft yet.</p>';
        $error_messages = [
            'brevo_http_403' => 'The saved Brevo key cannot access contacts and lists. Replace it with a key authorized for Contacts and Email Campaigns. No newsletter was queued.',
            'square_customer_permission' => 'The Square token cannot read customer records. Add CUSTOMERS_READ permission in Square and update the saved token. No newsletter was queued.',
            'square_connection' => 'Square could not be reached while building the audience. No newsletter was queued.',
            'square_unavailable' => 'Square did not return a complete customer list. No newsletter was queued.',
            'audience_connection' => 'The Mailchimp subscriber list could not be reached. No newsletter was queued.',
            'audience_unavailable' => 'Mailchimp did not return a complete subscriber list. No newsletter was queued.',
            'audience_over_limit' => 'The subscribed audience exceeds the six-day free-plan limit of 1,800. No newsletter was queued.',
            'audience_sync_failed' => 'Brevo did not confirm a complete audience-list update. No newsletter was queued.',
            'campaign_schedule_failed' => 'Brevo did not confirm every scheduled batch. Review Brevo before retrying.',
            'previous_campaign_pending' => 'A previous newsletter batch is still active, so another run was held.',
        ];
        if ($last_error !== '') echo '<h2>Automation status</h2><p class="notice notice-error inline">' . esc_html($error_messages[$last_error] ?? ('Scheduling stopped: ' . $last_error . '. Review any batches already scheduled in Brevo.')) . '</p>';
        echo '</div>';
    }
}
