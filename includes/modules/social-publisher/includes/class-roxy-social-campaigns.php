<?php
namespace RoxySocial;

if (!defined('ABSPATH')) exit;

final class Campaigns {
    public static function default_post_time(\DateTimeImmutable $day, array $showings, bool $event): \DateTimeImmutable {
        if (!$event) return $day->setTime(10, 0);
        $times = array_filter(array_map(static fn($p) => self::local_timestamp((string) get_post_meta($p->ID, '_roxy_start', true)), $showings));
        $today = array_filter($times, static fn($stamp) => wp_date('Y-m-d', $stamp, wp_timezone()) === $day->format('Y-m-d'));
        $slot = $day->setTime($today ? 8 : 17, 0);
        return $today && min($today) <= $slot->getTimestamp()
            ? (new \DateTimeImmutable('@' . (min($today) - 3600)))->setTimezone(wp_timezone()) : $slot;
    }

    /** Only remove a time suffix when it agrees with the actual showing time. */
    public static function campaign_title($post): string {
        $title = trim((string) $post->post_title);
        if (!preg_match('/^(.*?)\s+(?:-|\x{2013}|\x{2014})\s+(\d{1,2}:\d{2})$/u', $title, $match)) return $title;
        $stamp = self::local_timestamp((string) get_post_meta($post->ID, '_roxy_start', true));
        if (!$stamp || wp_date('H:i', $stamp, wp_timezone()) !== str_pad($match[2], 5, '0', STR_PAD_LEFT)) return $title;
        return trim($match[1]) ?: $title;
    }

    public static function init(): void {
        add_action('save_post_roxy_showing', [__CLASS__, 'showing_saved'], 50, 2);
        add_action('added_post_meta', [__CLASS__, 'showtime_saved'], 10, 4);
        add_action('updated_post_meta', [__CLASS__, 'showtime_saved'], 10, 4);
        add_action('roxy_social_generate_showing_campaign', [__CLASS__, 'generate_for_showing']);
        add_action('roxy_social_auto_assign_media', [__CLASS__, 'auto_assign_media'], 10, 3);
        add_action('roxy_social_auto_assign_asset', [__CLASS__, 'auto_assign_asset'], 10, 5);
    }

    public static function showing_saved(int $post_id, $post): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!$post || $post->post_status !== 'publish' || !current_user_can('edit_post', $post_id)) return;
        self::generate_for_showing($post_id);
    }

    /** Builder/duplicate inserts fire save_post before their showtime metadata exists. */
    public static function showtime_saved($meta_id, int $post_id, string $key, $value): void {
        if ($key !== '_roxy_start' || !is_string($value) || $value === '') return;
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'roxy_showing' || $post->post_status !== 'publish') return;
        $args = [$post_id];
        if (!wp_next_scheduled('roxy_social_generate_showing_campaign', $args)) {
            wp_schedule_single_event(time() + 30, 'roxy_social_generate_showing_campaign', $args);
        }
    }

    public static function generate_for_showing(int $post_id): void {
        $source = get_post($post_id);
        if (!$source || $source->post_type !== 'roxy_showing' || $source->post_status !== 'publish') return;
        $title = self::campaign_title($source);
        $start = (string) get_post_meta($post_id, '_roxy_start', true);
        if ($title === '' || $start === '') return;
        $timestamp = self::local_timestamp($start);
        if (!$timestamp) return;
        $anchor = new \DateTimeImmutable('@' . $timestamp);
        $anchor = $anchor->setTimezone(wp_timezone())->setTime(0, 0);
        $day = (int) $anchor->format('N');
        if ($day < 5 || $day > 7) return;
        $friday = $anchor->modify('-' . ($day - 5) . ' days');
        $today = new \DateTimeImmutable('now', wp_timezone());
        if ($friday < $today->setTime(0, 0)) return;
        $posts = get_posts([
            'post_type' => 'roxy_showing',
            'post_status' => 'publish',
            'posts_per_page' => 50,
            'orderby' => 'meta_value',
            'meta_key' => '_roxy_start',
            'order' => 'ASC',
            'meta_query' => [[
                'key' => '_roxy_start',
                'value' => [$friday->format('Y-m-d') . 'T00:00', $friday->modify('+2 days')->format('Y-m-d') . 'T23:59'],
                'compare' => 'BETWEEN',
                'type' => 'CHAR',
            ]],
        ]);
        $showings = [];
        foreach ($posts as $showing) {
            if (strcasecmp(self::campaign_title($showing), $title) !== 0) continue;
            $showings[] = $showing;
        }
        if (!$showings) return;
        $post_id = (int) $showings[0]->ID;

        $campaign_key = sanitize_title($title) . '-' . $friday->format('Ymd');
        $media_url = get_the_post_thumbnail_url($post_id, 'large') ?: '';
        $trailer_url = (string) get_post_meta($post_id, '_roxy_trailer_url', true);
        $templates = [
            ['mon', -4, 'Coming this weekend', true],
            ['wed', -2, 'This weekend at the Roxy', true],
            ['fri', 0, 'Now playing', false],
            ['sat', 1, 'Now playing', false],
            ['sun', 2, 'Today at the Roxy', false],
        ];
        $event = in_array(get_post_meta($post_id, '_roxy_pricing_profile', true), ['live_event', 'free_event'], true);
        foreach ($templates as [$key, $offset, $heading, $trailer_post]) {
            $scheduled = self::default_post_time($friday->modify($offset . ' days'), $showings, $event);
            $post_key = $campaign_key . '-' . $key;
            $remaining = array_values(array_filter($showings, static function ($showing) use ($scheduled): bool {
                $stamp = self::local_timestamp((string) get_post_meta($showing->ID, '_roxy_start', true));
                return $stamp >= $scheduled->setTime(0, 0)->getTimestamp();
            }));
            $day_times = self::format_showtimes($remaining);
            if ($day_times === '') continue;
            $first = self::local_timestamp((string) get_post_meta($remaining[0]->ID, '_roxy_start', true));
            $effective_heading = $heading === 'Now playing' && wp_date('Y-m-d', $first, wp_timezone()) > $scheduled->format('Y-m-d')
                ? 'Coming this weekend' : $heading;
            $text = $event
                ? $effective_heading . ":\n\n" . $title . "\n\nShowtimes:\n" . $day_times . "\n\nTickets: " . get_permalink($post_id)
                : $effective_heading . ":\n\n" . $title . "\n\n" . $day_times . self::ticket_link_footer();
            Store::upsert([
                'campaign_key' => $campaign_key,
                'post_key' => $post_key,
                'showing_ids' => implode(',', wp_list_pluck($remaining, 'ID')),
                'scheduled_for' => $scheduled->format('Y-m-d H:i:s'),
                'post_text' => $text,
                'media_type' => $trailer_post && $trailer_url ? 'video_link' : 'image',
                'media_url' => $media_url,
                'trailer_url' => $trailer_url,
            ]);
        }
        if (Hangar::has_credentials() && !wp_next_scheduled('roxy_social_auto_assign_media', [$campaign_key, $title, $post_id])) wp_schedule_single_event(time() + 5, 'roxy_social_auto_assign_media', [$campaign_key, $title, $post_id]);
        AI::queue_campaign($campaign_key);
    }

    public static function auto_assign_media(string $campaign_key, string $title, int $showing_id): void {
        if ($campaign_key === '' || $title === '' || !Hangar::has_credentials()) return;
        $assets = array_values(array_filter(Hangar::search($title), static function (array $asset) use ($title): bool {
            if (!self::asset_matches_title($asset, $title)) return false;
            // Prefer publish-ready MP4 assets rather than platform-sensitive MOV files.
            return (bool) preg_match('/\.mp4$/i', (string) ($asset['filename'] ?? ''));
        }));
        if (!$assets) return;
        $trailers = array_values(array_filter($assets, static function (array $asset): bool {
            $category = trim((string) ($asset['asset_category'] ?? ''));
            $filename = (string) ($asset['filename'] ?? '');
            return preg_match('/^trailers?$/i', $category) || preg_match('/(?:^|[^a-z0-9])(?:official[-_ ]?)?(?:trailer|trlr)(?=[^a-z0-9]|\d|$)/i', $filename);
        }));
        if ($trailers) $assets = $trailers;
        usort($assets, static function (array $left, array $right): int {
            $left_vertical = self::looks_vertical($left) ? 0 : 1;
            $right_vertical = self::looks_vertical($right) ? 0 : 1;
            if ($left_vertical !== $right_vertical) return $left_vertical <=> $right_vertical;
            return (strtotime((string) ($left['start_date'] ?? '')) ?: PHP_INT_MAX) <=> (strtotime((string) ($right['start_date'] ?? '')) ?: PHP_INT_MAX);
        });
        $drafts = Store::campaign_rows($campaign_key);
        $used_by_prior_campaign = [];
        foreach (Store::all_recent() as $existing) {
            $asset_id = (int) ($existing['hangar_asset_id'] ?? 0);
            if ($asset_id <= 0) continue;
            $showing_ids = array_filter(array_map('absint', explode(',', (string) ($existing['showing_ids'] ?? ''))));
            $same_showing = in_array($showing_id, $showing_ids, true);
            if (!$same_showing && $showing_ids) {
                foreach ($showing_ids as $existing_showing_id) {
                    $existing_post = get_post($existing_showing_id);
                    if ($existing_post && strcasecmp(self::campaign_title($existing_post), trim($title)) === 0) {
                        $same_showing = true;
                        break;
                    }
                }
            }
            if ($same_showing && (string) ($existing['campaign_key'] ?? '') !== $campaign_key) $used_by_prior_campaign[$asset_id] = true;
        }
        $used_in_campaign = [];
        $delay = 10;
        foreach ($drafts as $draft) {
            if ((string) ($draft['media_type'] ?? '') !== 'video_link') continue;
            if (!in_array((string) $draft['status'], ['draft', 'needs_review'], true) || !empty($draft['hangar_asset_id'])) continue;
            $selected = null;
            foreach ($assets as $asset) {
                $asset_id = (int) $asset['asset_id'];
                if (isset($used_in_campaign[$asset_id]) || isset($used_by_prior_campaign[$asset_id])) continue;
                $selected = $asset;
                break;
            }
            // Reuse an older asset only when no unused matching asset remains.
            if (!$selected) {
                foreach ($assets as $asset) {
                    $asset_id = (int) $asset['asset_id'];
                    if (!isset($used_in_campaign[$asset_id])) {
                        $selected = $asset;
                        break;
                    }
                }
            }
            if ($selected) {
                $asset_id = (int) $selected['asset_id'];
                if (wp_schedule_single_event(time() + $delay, 'roxy_social_auto_assign_asset', [$campaign_key, $showing_id, (int) $draft['id'], $asset_id, (string) $selected['filename']])) {
                    $used_in_campaign[$asset_id] = true;
                    $delay += 30;
                }
            }
        }
    }

    public static function auto_assign_asset(string $campaign_key, int $showing_id, int $draft_id, int $asset_id, string $filename): void {
        $draft = Store::find($draft_id);
        if (!$draft || (string) $draft['campaign_key'] !== $campaign_key || (string) $draft['status'] !== 'draft' || ($draft['ai_status'] ?? '') === 'manual' || !empty($draft['last_error']) || !empty($draft['hangar_asset_id'])) return;
        $attachment_id = Hangar::import_social_asset($asset_id, $filename, $showing_id, $draft_id);
        if ($attachment_id) self::maybe_auto_approve($draft_id);
    }

    public static function maybe_auto_approve(int $draft_id): void {
        if (!get_option('roxy_social_auto_approve', false)) return;
        $draft = Store::find($draft_id);
        if (!$draft || (string) $draft['status'] !== 'draft') return;
        if (($draft['ai_status'] ?? '') === 'manual') return;
        if (!empty($draft['facebook_post_id']) || !empty($draft['instagram_media_id']) || !empty($draft['instagram_container_id']) || !empty($draft['last_error'])) return;
        if (empty($draft['media_url']) || empty($draft['hangar_asset_id'])) return;
        if (AI::enabled() && (string) ($draft['ai_status'] ?? 'pending') !== 'ready') return;
        Store::approve_snapshot($draft);
    }

    private static function looks_vertical(array $asset): bool {
        $text = strtolower(implode(' ', [(string) ($asset['filename'] ?? ''), (string) ($asset['asset_name'] ?? ''), (string) ($asset['description'] ?? '')]));
        return (bool) preg_match('/9x16|vertical|vertskin|portrait|1080x1920|1080x1350|4x5/', $text);
    }

    public static function asset_matches_title(array $asset, string $title): bool {
        $normalize = static fn(string $value): string => strtolower((string) preg_replace('/[^a-z0-9]/i', '', remove_accents($value)));
        $text = implode(' ', [(string) ($asset['filename'] ?? ''), (string) ($asset['asset_name'] ?? '')]);
        $full = $normalize($title);
        if ($full !== '' && strpos($normalize($text), $full) !== false) return true;
        $words = preg_split('/\s+/', trim($title));
        foreach ([[], ['the', 'a', 'an'], ['the', 'a', 'an', 'and'], ['of', 'the', 'and', 'a', 'an']] as $ignored) {
            $parts = array_filter($words, static fn(string $word): bool => !in_array(strtolower($word), $ignored, true));
            $initials = implode('', array_map(static fn(string $word): string => substr($word, 0, 1), $parts));
            if (strlen($initials) >= 3 && preg_match('/(?:^|[^a-z0-9])' . preg_quote($initials, '/') . '(?:$|[^a-z0-9])/i', $text)) return true;
        }
        return false;
    }

    private static function format_showtimes(array $showings): string {
        $lines = [];
        foreach ($showings as $showing) {
            $start = (string) get_post_meta($showing->ID, '_roxy_start', true);
            $timestamp = self::local_timestamp($start);
            if ($timestamp) $lines[] = wp_date('D, M j \\a\\t g:i A', $timestamp, wp_timezone());
        }
        return implode("\n", $lines);
    }

    /** Canonical published records, never caption parsing or assumed weekday times. */
    public static function verified_showtimes(array $draft): array {
        $raw = trim((string) ($draft['showing_ids'] ?? ''));
        if ($raw === '' || !preg_match('/^\d+(?:,\d+)*$/', $raw)) throw new \RuntimeException('Missing or invalid showing references.');
        $ids = array_unique(array_map('intval', explode(',', $raw)));
        if (count($ids) > 50) throw new \RuntimeException('Too many showing references.');
        $scheduled = self::local_timestamp((string) ($draft['scheduled_for'] ?? ''));
        if (!$scheduled) throw new \RuntimeException('Invalid Social schedule date.');
        $cutoff = (new \DateTimeImmutable('@' . $scheduled))->setTimezone(wp_timezone())->setTime(0, 0)->getTimestamp();
        $rows = [];
        $title = null;
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post || $post->post_type !== 'roxy_showing' || $post->post_status !== 'publish') throw new \RuntimeException('A referenced showing is no longer published.');
            $show_title = self::campaign_title($post);
            if ($show_title === '' || ($title !== null && strcasecmp($title, $show_title) !== 0)) throw new \RuntimeException('The showing titles do not match.');
            $title = $show_title;
            $stamp = self::local_timestamp((string) get_post_meta($id, '_roxy_start', true));
            if (!$stamp) throw new \RuntimeException('A referenced showing has an invalid date.');
            if ($stamp < $cutoff) continue;
            $rows[] = ['id' => $id, 'timestamp' => $stamp, 'title' => (string) $post->post_title,
                'line' => wp_date('D, M j, Y \\a\\t g:i A', $stamp, wp_timezone())];
        }
        usort($rows, static fn(array $a, array $b): int => ($a['timestamp'] <=> $b['timestamp']) ?: ($a['id'] <=> $b['id']));
        if (!$rows) throw new \RuntimeException('No remaining published showings for this draft.');
        return $rows;
    }

    private static function ticket_link_footer(): string {
        return "\n\nTickets:\n" . home_url('/tickets/');
    }

    public static function movie_ticket_footer(array $showtimes): string {
        $timezone = wp_timezone();
        $lines = array_map(static fn(array $row): string => wp_date('D, M j \\a\\t g:i A', $row['timestamp'], $timezone), $showtimes);
        return implode("\n", $lines) . self::ticket_link_footer();
    }

    public static function facebook_movie_caption_is_ready(array $draft): bool {
        $references = trim((string) ($draft['showing_ids'] ?? ''));
        if ($references === '') return true;

        $first_showing = (int) explode(',', $references, 2)[0];
        $profile = get_post_meta($first_showing, '_roxy_pricing_profile', true);
        if (in_array($profile, ['live_event', 'free_event'], true)) return true;

        $ticket_url = preg_quote(home_url('/tickets/'), '~');
        $caption = (string) ($draft['post_text'] ?? '');
        return self::verified_caption_schedule($draft)
            && preg_match('~(?:^|\n)Tickets:[ \t]*(?:\r?\n[ \t]*)?' . $ticket_url . '[ \t]*(?:\r?\n|$)~i', $caption) === 1;
    }

    /** Advisory schedule warning for the editor. Facebook movie delivery also checks the required fields. */
    public static function caption_schedule_warning(array $draft): string {
        if (($draft['campaign_key'] ?? '') === 'manual' && empty($draft['showing_ids'])) return '';
        $claims = [];
        foreach (preg_split('/\R/', (string) ($draft['post_text'] ?? '')) as $line) {
            $claim = self::schedule_claim_key((string) $line);
            if ($claim !== null) $claims[] = $claim;
        }
        if (!$claims) return '';
        try { $rows = self::verified_showtimes($draft); }
        catch (\RuntimeException $e) { return 'The linked showings could not be verified. Please review the advertised dates and times.'; }
        $expected = [];
        foreach ($rows as $row) {
            $key = self::schedule_claim_key(wp_date('D, M j \\a\\t g:i A', $row['timestamp'], wp_timezone()));
            if ($key !== null) $expected[] = $key;
        }
        sort($claims);
        sort($expected);
        return $claims === $expected ? '' : 'Caption dates or times may not match the latest published showings. Please review them.';
    }

    /** Strict compatibility check for callers that explicitly need verified schedule text. */
    public static function verified_caption_schedule(array $draft): bool {
        if (($draft['campaign_key'] ?? '') === 'manual' && empty($draft['showing_ids'])) return true;
        try { $rows = self::verified_showtimes($draft); }
        catch (\RuntimeException $e) { return false; }
        $claims = [];
        foreach (preg_split('/\R/', (string) ($draft['post_text'] ?? '')) as $line) {
            if (!preg_match('/\b\d{1,2}(?::\d{2})?\s*[AP]\\.?M\\.?\b/i', $line)) continue;
            $claim = self::schedule_claim_key((string) $line);
            if ($claim !== null) $claims[] = $claim;
            elseif (preg_match('/^\s*(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)(?:day)?\b/i', $line)) return false;
        }
        if (count($claims) !== count($rows)) return false;
        $expected = [];
        foreach ($rows as $row) {
            $key = self::schedule_claim_key(wp_date('D, M j \\a\\t g:i A', $row['timestamp'], wp_timezone()));
            if ($key === null) return false;
            $expected[] = $key;
        }
        sort($claims);
        sort($expected);
        return $claims === $expected;
    }

    private static function schedule_claim_key(string $line): ?string {
        $line = trim((string) preg_replace('/^[^\p{L}\p{N}]*/u', '', $line));
        $line = preg_replace('/^\s*(?:Tonight|Today)\s*[—-]\s*/iu', '', $line);
        if (!preg_match('/^(?:(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)(?:day)?\s*,?\s*)?([A-Z][a-z]{2,8})\s+(\d{1,2})(?:,?\s+\d{4})?\s+(?:at\s+)?(\d{1,2})(?::(\d{2}))?\s*([AP])\.?M\.?$/i', $line, $match)) return null;
        $month = date_parse($match[1]);
        if (empty($month['month']) || (int) $match[2] < 1 || (int) $match[2] > 31) return null;
        $hour = (int) $match[3];
        if ($hour < 1 || $hour > 12) return null;
        $minutes = isset($match[4]) && $match[4] !== '' ? (int) $match[4] : 0;
        if ($minutes > 59) return null;
        $hour = ($hour % 12) + (strtoupper($match[5]) === 'P' ? 12 : 0);
        return sprintf('%02d %02d %02d:%02d', (int) $month['month'], (int) $match[2], $hour, $minutes);
    }

    private static function local_timestamp(string $value): int {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?$/D', $value)) return 0;
        $normalized = str_replace('T', ' ', $value);
        $format = strlen($normalized) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s';
        $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $normalized, wp_timezone());
        return $parsed && $parsed->format($format) === $normalized ? $parsed->getTimestamp() : 0;
    }
}
