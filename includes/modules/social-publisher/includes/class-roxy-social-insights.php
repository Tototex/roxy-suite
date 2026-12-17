<?php
namespace RoxySocial;
if (!defined('ABSPATH')) exit;

/** Read-only provider checks and planning views, isolated from publishing workers. */
final class Insights {
    public static function init(): void {
        add_action('roxy_social_health_check', [__CLASS__, 'check_batch']);
        add_action('admin_post_roxy_social_health_check', [__CLASS__, 'check_action']);
        add_action('admin_post_roxy_social_coverage', [__CLASS__, 'save_coverage']);
        if (!wp_next_scheduled('roxy_social_health_check')) wp_schedule_event(time() + 600, 'hourly', 'roxy_social_health_check');
    }

    public static function warnings(array $row, string $now): array {
        $warnings = [];
        $status = (string) ($row['status'] ?? 'draft');
        if (in_array($status, ['failed','needs_review'], true)) $warnings[] = 'Needs attention';
        $late = strtotime($now . ' UTC') - strtotime($row['scheduled_for'] . ' UTC');
        if (in_array($status, ['approved','publishing','processing'], true) && $late > 900) $warnings[] = 'Overdue by more than 15 minutes';
        if (in_array($status, ['draft','approved','needs_review','failed'], true) && empty($row['media_url'])) $warnings[] = 'Missing media';
        if ($status === 'posted') {
            $platform = $row['platform'] ?? 'both';
            if (in_array($platform, ['both','facebook'], true) && empty($row['facebook_post_id'])) $warnings[] = 'Facebook receipt missing';
            if (in_array($platform, ['both','instagram'], true) && empty($row['instagram_media_id'])) $warnings[] = 'Instagram receipt missing';
            if (!empty($row['publish_facebook_story']) && ($row['media_type'] ?? '') === 'video' && $platform !== 'instagram') {
                $story = json_decode((string) ($row['facebook_story_state'] ?? ''), true);
                if (empty($story['ids']) || !empty($story['pending_id']) || count((array) $story['ids']) < (int) ($story['expected'] ?? 1)) $warnings[] = 'Facebook Story receipt incomplete';
            }
        }
        return $warnings;
    }

    public static function save_coverage(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Not allowed.');
        check_admin_referer('roxy_social_coverage');
        $showing = absint($_POST['showing_id'] ?? 0);
        if (get_post_type($showing) !== 'roxy_showing' || get_post_status($showing) !== 'publish') wp_die('Showing not found.');
        $ids = [];
        foreach (array_slice((array) ($_POST['post_ids'] ?? []), 0, 100) as $value) {
            $id = absint($value); $row = Store::find($id);
            if ($row && $row['campaign_key'] === 'manual' && $row['status'] !== 'removed') $ids[] = $id;
        }
        // Planning associations do not modify source/provider drafts or their revisions.
        $links = get_option('roxy_social_coverage', []);
        if (!is_array($links)) $links = [];
        $links[$showing] = array_values(array_unique($ids));
        update_option('roxy_social_coverage', $links, false);
        wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&tab=calendar'));
        exit;
    }

    public static function check_action(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Not allowed.');
        check_admin_referer('roxy_social_health_check');
        self::check_batch();
        wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&tab=health'));
        exit;
    }

    public static function check_batch(): void {
        $cache = get_option('roxy_social_health_receipts', []);
        if (!is_array($cache)) $cache = [];
        $rows = array_filter(Store::all_recent(), static function ($row) {
            return ($row['status'] ?? '') !== 'removed' && (string) $row['scheduled_for'] >= wp_date('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS, wp_timezone())
                && (!empty($row['facebook_post_id']) || !empty($row['instagram_media_id']));
        });
        // Rotate a bounded batch; checking cannot create, retry, or remove a post.
        usort($rows, static function ($a, $b) use ($cache) {
            $order = ($cache[$a['id']]['checked'] ?? 0) <=> ($cache[$b['id']]['checked'] ?? 0);
            return $order ?: strcmp($b['scheduled_for'], $a['scheduled_for']);
        });
        foreach (array_slice($rows, 0, 5) as $row) {
            $result = ['checked' => time()];
            foreach (['facebook' => 'facebook_post_id', 'instagram' => 'instagram_media_id'] as $platform => $key) {
                $id = (string) ($row[$key] ?? '');
                if ($id === '' || !preg_match('/^[0-9_]+$/D', $id)) continue;
                $token = $platform === 'facebook' ? Meta::page_access_token() : Meta::access_token();
                if ($token === '') { $result[$platform] = ['state' => 'Connection unavailable']; continue; }
                $fields = $platform === 'facebook' ? 'id,permalink_url' : 'id,permalink';
                $response = wp_remote_get(add_query_arg(['fields' => $fields], 'https://graph.facebook.com/' . rawurlencode($id)),
                    ['timeout' => 12, 'headers' => ['Authorization' => 'Bearer ' . $token]]);
                $data = is_wp_error($response) ? [] : json_decode(wp_remote_retrieve_body($response), true);
                // Photo objects do not expose the same permalink fields as Page posts.
                if ($platform === 'facebook' && empty($data['id']) && !empty($data['error']) && (int) ($data['error']['code'] ?? 0) === 100) {
                    $response = wp_remote_get(add_query_arg(['fields' => 'id'], 'https://graph.facebook.com/' . rawurlencode($id)),
                        ['timeout' => 12, 'headers' => ['Authorization' => 'Bearer ' . $token]]);
                    $data = is_wp_error($response) ? [] : json_decode(wp_remote_retrieve_body($response), true);
                }
                $ok = is_array($data) && !empty($data['id']) && empty($data['error']);
                $result[$platform] = ['state' => $ok ? 'Confirmed by provider' : 'Check unavailable; review remotely',
                    'url' => $ok ? esc_url_raw((string) ($data['permalink_url'] ?? $data['permalink'] ?? '')) : ''];
            }
            $cache[$row['id']] = $result;
        }
        uasort($cache, static function ($a, $b) { return ($b['checked'] ?? 0) <=> ($a['checked'] ?? 0); });
        update_option('roxy_social_health_receipts', array_slice($cache, 0, 200, true), false);
        $google = array_filter(GoogleQueue::all(), static function ($row) {
            return !empty($row['remote_name']) && in_array($row['status'], ['posted','processing','rejected'], true);
        });
        usort($google, static function ($a, $b) { return strcmp($a['updated_at'], $b['updated_at']); });
        foreach (array_slice($google, 0, 3) as $row) GoogleQueue::check_remote($row);
    }

    public static function links(array $row): void {
        $cache = get_option('roxy_social_health_receipts', []);
        $receipt = $cache[$row['id']] ?? [];
        foreach (['facebook' => 'facebook_post_id','instagram' => 'instagram_media_id'] as $platform => $key) {
            if (empty($row[$key])) continue;
            $url = $receipt[$platform]['url'] ?? '';
            if ($url === '' && $platform === 'facebook') $url = 'https://www.facebook.com/' . rawurlencode($row[$key]);
            if ($url) echo '<p><a target="_blank" rel="noopener noreferrer" href="' . esc_url($url) . '">View on ' . esc_html(ucfirst($platform)) . '</a></p>';
            if (isset($receipt[$platform]['state'])) echo '<p>' . esc_html(ucfirst($platform) . ': ' . $receipt[$platform]['state']) . '</p>';
        }
        if ($receipt) echo '<p>Checked ' . esc_html(wp_date('M j, g:i a', $receipt['checked'], wp_timezone())) . '</p>';
    }

    private static function source_url(int $id): string {
        return admin_url('admin.php?page=roxy-social-posts&status=all#roxy-post-' . $id);
    }

    public static function render_health(): void {
        echo '<h2>Publishing Health</h2><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_health_check">';
        wp_nonce_field('roxy_social_health_check');
        echo '<p><button class="button">Check next batch</button></p></form><table class="widefat striped"><thead><tr><th>Post</th><th>Scheduled</th><th>Status / alerts</th><th>Provider checks</th><th>Google</th></tr></thead><tbody>';
        $rows = array_reverse(Store::all_recent());
        $google = [];
        foreach (GoogleQueue::all() as $g) if ($g['source_id']) $google[(int) $g['source_id']] = $g;
        foreach (array_slice($rows, 0, 100) as $row) {
            if ($row['status'] === 'removed') continue;
            $warnings = self::warnings($row, current_time('mysql'));
            $g = $google[$row['id']] ?? null;
            if ($g && in_array($g['status'], ['failed','needs_review','rejected'], true)) $warnings[] = 'Google needs attention';
            if ($g && $g['status'] === 'approved' && strtotime(current_time('mysql') . ' UTC') - strtotime($g['scheduled_for'] . ' UTC') > 900) $warnings[] = 'Google overdue';
            echo '<tr><td><a href="' . esc_url(self::source_url((int) $row['id'])) . '">#' . (int) $row['id'] . ' ' . esc_html($row['campaign_key']) . '</a></td><td>' . esc_html($row['scheduled_for']) . '</td><td>' . esc_html($row['status']);
            foreach ($warnings as $warning) echo '<p style="color:#b32d2e">' . esc_html($warning) . '</p>';
            echo '</td><td>'; self::links($row); echo '</td><td>';
            if ($g) Unified::render_google($g);
            else echo 'Not prepared';
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        self::render_results();
    }

    public static function render_results(): void {
        if (!function_exists('wc_get_orders')) return;
        echo '<h2>Recent Ticket Sources</h2><p>Latest 100 paid or refunded orders. Net ticket revenue excludes tax; untracked orders are not attributed.</p><table class="widefat striped"><thead><tr><th>Order</th><th>Source</th><th>Post</th><th>Net admissions</th><th>Net ticket revenue</th></tr></thead><tbody>';
        $orders = wc_get_orders(['limit' => 100, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order', 'status' => ['processing','completed','refunded']]);
        $count = 0;
        foreach ($orders as $order) {
            $source = (string) $order->get_meta('_roxy_social_source');
            $post = (int) $order->get_meta('_roxy_social_post_id');
            if (!$post || !in_array($source, ['facebook','instagram','google'], true)) continue;
            $quantity = 0; $revenue = 0;
            foreach ($order->get_items() as $item_id => $item) {
                if (!defined('ROXY_ST_META_SHOWING_ID') || !(int) get_post_meta($item->get_product_id(), ROXY_ST_META_SHOWING_ID, true)) continue;
                $quantity += max(0, (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item($item_id));
                $revenue += (float) $item->get_total() - (float) $order->get_total_refunded_for_item($item_id);
            }
            if ($order->get_status() === 'refunded') { $quantity = 0; $revenue = 0; }
            $count++;
            echo '<tr><td><a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html($order->get_order_number()) . '</a></td><td>' . esc_html(ucfirst($source)) . '</td><td><a href="' . esc_url(self::source_url($post)) . '">#' . $post . '</a></td><td>' . $quantity . '</td><td>' . wp_kses_post(wc_price($revenue, ['currency' => $order->get_currency()])) . '</td></tr>';
        }
        if (!$count) echo '<tr><td colspan="5">No tracked ticket orders in this sample yet.</td></tr>';
        echo '</tbody></table>';
    }

    public static function render_calendar(): void {
        $month = sanitize_text_field(wp_unslash($_GET['month'] ?? wp_date('Y-m')));
        if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month)) $month = wp_date('Y-m');
        $start = new \DateTimeImmutable($month . '-01', wp_timezone());
        $end = $start->modify('+1 month');
        $rows = array_filter(Store::all_recent(), static function ($row) { return $row['status'] !== 'removed'; });
        $google = [];
        foreach (GoogleQueue::all() as $g) if ($g['source_id'] && $g['status'] !== 'cancelled') $google[$g['source_id']] = $g;
        echo '<h2>Campaign Calendar</h2><form method="get"><input type="hidden" name="page" value="roxy-social-posts"><input type="hidden" name="tab" value="calendar"><label>Month <input type="month" name="month" value="' . esc_attr($month) . '"></label> <button class="button">View</button></form>';
        echo '<p>' . esc_html(wp_timezone_string()) . '</p><div style="overflow-x:auto"><table class="widefat striped"><thead><tr><th>Date</th><th>Campaign / post</th><th>Media</th><th>Destinations</th><th>Review</th></tr></thead><tbody>';
        $entries = [];
        foreach ($rows as $row) {
            $g = $google[$row['id']] ?? null;
            if (($row['platform'] ?? 'both') !== 'none') $entries[] = ['row' => $row, 'date' => $row['scheduled_for'], 'google' => false];
            if ($g) $entries[] = ['row' => $row, 'date' => $g['scheduled_for'], 'google' => true];
        }
        usort($entries, static function ($a, $b) { return strcmp($a['date'], $b['date']); });
        $seen = []; $seen_media = [];
        foreach ($entries as $entry) {
            if (substr($entry['date'], 0, 7) !== $month) continue;
            $row = $entry['row']; $g = $google[$row['id']] ?? null;
            $warnings = self::warnings($row, current_time('mysql'));
            $media = $entry['google'] ? ($g['photo_url'] ? 'Image' : 'Missing image') : ucfirst($row['media_type']);
            $key = ($entry['google'] ? 'google:' : 'meta:') . trim((string) ($entry['google'] ? $g['post_text'] : $row['post_text']));
            if (isset($seen[$key])) $warnings[] = 'Repeated caption';
            $seen[$key] = true;
            $media_url = $entry['google'] ? $g['photo_url'] : $row['media_url'];
            $media_key = ($entry['google'] ? 'google:' : 'meta:') . $row['campaign_key'] . ':' . $media_url;
            if ($media_url && isset($seen_media[$media_key])) $warnings[] = 'Repeated media';
            $seen_media[$media_key] = true;
            if (!$entry['google'] && $row['media_type'] === 'video' && !empty($row['publish_facebook_story'])) $media .= ' + Facebook Story';
            echo '<tr><td>' . esc_html($entry['date']) . '</td><td><a href="' . esc_url(self::source_url((int) $row['id'])) . '">#' . (int) $row['id'] . ' ' . esc_html($row['campaign_key']) . '</a></td><td>' . esc_html($media) . '</td><td>' . esc_html($entry['google'] ? 'Google: ' . $g['status'] : $row['platform'] . ': ' . $row['status']) . '</td><td>' . esc_html(implode('; ', $warnings)) . '</td></tr>';
        }
        echo '</tbody></table></div><h2>Showing Coverage</h2><table class="widefat striped"><thead><tr><th>Showing</th><th>Showtime</th><th>Coverage</th><th>Manual posts</th></tr></thead><tbody>';
        $links = get_option('roxy_social_coverage', []);
        $showings = get_posts(['post_type' => 'roxy_showing', 'post_status' => 'publish', 'posts_per_page' => 200,
            'meta_key' => '_roxy_start', 'orderby' => 'meta_value', 'order' => 'ASC',
            'meta_query' => [['key' => '_roxy_start', 'value' => [$start->format('Y-m-d'), $end->format('Y-m-d')], 'compare' => 'BETWEEN']]]);
        foreach ($showings as $showing) {
            $coverage = [];
            foreach ($rows as $row) if (in_array((int) $showing->ID, array_map('intval', explode(',', $row['showing_ids'] ?? '')), true)
                || in_array((int) $row['id'], (array) ($links[$showing->ID] ?? []), true)) $coverage[] = $row;
            $types = array_unique(array_column($coverage, 'media_type'));
            $message = $coverage ? count($coverage) . ' posts' : 'No linked advertising';
            if (count($coverage) > 1 && !in_array('video', $types, true)) $message .= '; no video';
            if (count($coverage) > 1 && !in_array('image', $types, true)) $message .= '; no image';
            if ($coverage && !array_filter($coverage, static function ($row) { return in_array($row['status'], ['approved','publishing','posted'], true); })) $message .= '; none approved';
            echo '<tr><td><a href="' . esc_url(get_edit_post_link($showing->ID)) . '">' . esc_html($showing->post_title) . '</a></td><td>' . esc_html(get_post_meta($showing->ID, '_roxy_start', true)) . '</td><td>' . esc_html($message) . '</td><td><details><summary>Link manual posts</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_coverage"><input type="hidden" name="showing_id" value="' . (int) $showing->ID . '">';
            wp_nonce_field('roxy_social_coverage');
            echo '<select multiple name="post_ids[]" size="4" style="max-width:100%" aria-label="' . esc_attr('Manual posts for ' . $showing->post_title) . '">';
            foreach ($rows as $row) if ($row['campaign_key'] === 'manual') echo '<option value="' . (int) $row['id'] . '"' . selected(in_array((int) $row['id'], (array) ($links[$showing->ID] ?? []), true), true, false) . '>#' . (int) $row['id'] . ' ' . esc_html(wp_trim_words($row['post_text'], 10)) . '</option>';
            echo '</select><p><button class="button">Save coverage</button></p></form></details></td></tr>';
        }
        echo '</tbody></table>';
    }
}
