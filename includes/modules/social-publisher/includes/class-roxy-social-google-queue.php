<?php
namespace RoxySocial;
if (!defined('ABSPATH')) exit;

/** Google has independent approvals and receipts; Meta rows are never mutated here. */
final class GoogleQueue {
    public static bool $defer_source_sync = false;
    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'roxy_social_google_posts';
    }

    public static function install(): bool {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta('CREATE TABLE ' . self::table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_id BIGINT UNSIGNED NULL,
            content_mode VARCHAR(16) NOT NULL DEFAULT 'legacy',
            post_text LONGTEXT NOT NULL,
            photo_url TEXT NOT NULL,
            link_url TEXT NOT NULL,
            topic_type VARCHAR(24) NOT NULL DEFAULT 'STANDARD',
            event_title VARCHAR(255) NOT NULL DEFAULT '',
            event_start DATETIME NULL,
            event_end DATETIME NULL,
            scheduled_for DATETIME NOT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'draft',
            target_parent VARCHAR(190) NOT NULL DEFAULT '',
            remote_name VARCHAR(255) NOT NULL DEFAULT '',
            remote_state VARCHAR(32) NOT NULL DEFAULT '',
            search_url TEXT NULL,
            worker_token CHAR(36) NULL,
            revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
            last_error TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY source_id (source_id),
            KEY due (status, scheduled_for)
        ) " . $wpdb->get_charset_collate() . ';');
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . self::table());
        return is_array($columns) && !array_diff(['id','source_id','content_mode','post_text','photo_url','link_url','topic_type','event_title','event_start','event_end','scheduled_for','status','target_parent','remote_name','remote_state','search_url','worker_token','revision','last_error','created_at','updated_at'], $columns);
    }

    public static function get(int $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d', $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function all(): array {
        global $wpdb;
        return $wpdb->get_results('SELECT * FROM ' . self::table() . ' ORDER BY scheduled_for DESC,id DESC LIMIT 100', ARRAY_A) ?: [];
    }

    public static function eligible_source(array $source): bool {
        return in_array((string) ($source['status'] ?? ''), ['draft','approved','needs_review','failed'], true)
            && trim((string) ($source['post_text'] ?? '')) !== ''
            && (($source['campaign_key'] ?? '') === 'manual' || in_array((string) ($source['ai_status'] ?? ''), ['ready','manual'], true)
                || (class_exists(AI::class) && !AI::enabled()));
    }

    /** Destination preparation must never make an otherwise successful Meta save fail. */
    public static function source_saved(int $id): void {
        if (self::$defer_source_sync || !in_array(get_option('roxy_social_google_schema'), ['1','2'], true)) return;
        try {
            $source = Store::find($id);
            if ($source && self::eligible_source($source)) {
                $google = self::get(self::from_source($id));
                if ($google && ($google['content_mode'] ?? 'legacy') === 'shared' && $google['remote_name'] === ''
                    && in_array($google['status'], ['draft','approved','failed'], true)) {
                    $values = self::shared_values($source, $google);
                    if (self::content_changed($google, $values)) {
                        try { self::save((int) $google['id'], (int) $google['revision'], $values); }
                        catch (\Throwable $error) {
                            global $wpdb;
                            $wpdb->update(self::table(), ['status'=>'failed', 'last_error'=>'The shared content needs a Google-compatible image or caption. Customize the Google version before approving.', 'revision'=>(int)$google['revision']+1],
                                ['id'=>(int)$google['id'], 'revision'=>(int)$google['revision'], 'status'=>$google['status'], 'remote_name'=>'']);
                        }
                    }
                }
            }
        } catch (\Throwable $error) {
            error_log('Roxy Google draft preparation failed for social draft ' . $id . '; the upcoming-draft reconciliation will retry.');
        }
    }

    /** Bounded, repeatable recovery for missed hooks and existing upcoming drafts. */
    public static function sync_upcoming(int $limit = 25): array {
        global $wpdb;
        if (!in_array(get_option('roxy_social_google_schema'), ['1','2'], true)) return ['created' => 0, 'failed' => 0];
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT s.id FROM ' . Store::table_name() . ' s LEFT JOIN ' . self::table() . " g ON g.source_id=s.id
            WHERE g.id IS NULL AND s.status IN ('draft','approved','needs_review','failed')
            AND s.scheduled_for >= %s AND TRIM(s.post_text)<>''
            AND (s.campaign_key='manual' OR s.ai_status IN ('ready','manual') OR %d=1)
            ORDER BY s.scheduled_for,s.id LIMIT %d";
        $use_templates = class_exists(AI::class) && !AI::enabled();
        $ids = $wpdb->get_col($wpdb->prepare($sql, current_time('mysql'), $use_templates ? 1 : 0, $limit));
        $result = ['created' => 0, 'failed' => 0];
        foreach ($ids ?: [] as $id) {
            try {
                $source = Store::find((int) $id);
                if (!$source || !self::eligible_source($source) || (string) $source['scheduled_for'] < current_time('mysql')) continue;
                if (self::from_source((int) $id) > 0) $result['created']++;
            } catch (\Throwable $error) { $result['failed']++; }
        }
        return $result;
    }

    public static function from_source(int $id): int {
        global $wpdb;
        $existing = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE source_id=%d', $id));
        if ($existing) return $existing;
        $source = Store::find($id);
        if (!$source) throw new \RuntimeException('The source social draft no longer exists.');
        $ids = array_values(array_filter(array_map('absint', explode(',', (string) ($source['showing_ids'] ?? '')))));
        $photo = '';
        if (($source['media_type'] ?? '') === 'image') {
            $urls = json_decode((string) ($source['media_urls'] ?? ''), true);
            $photo = is_array($urls) && $urls ? (string) reset($urls) : (string) ($source['media_url'] ?? '');
        }
        if ($photo === '' && $ids) $photo = (string) get_the_post_thumbnail_url($ids[0], 'full');
        $start = ''; $end = '';
        foreach ($ids as $showing_id) {
            $date = Google::date((string) get_post_meta($showing_id, '_roxy_start', true));
            if (!$date) continue;
            $finish = $date->modify('+' . max(1, (int) get_post_meta($showing_id, '_roxy_duration_minutes', true) ?: 120) . ' minutes');
            if ($start === '' || $date->format('Y-m-d H:i:s') < $start) $start = $date->format('Y-m-d H:i:s');
            if ($end === '' || $finish->format('Y-m-d H:i:s') > $end) $end = $finish->format('Y-m-d H:i:s');
        }
        $now = current_time('mysql');
        $data = ['source_id' => $id, 'content_mode' => 'shared', 'post_text' => (string) $source['post_text'], 'photo_url' => $photo,
            'link_url' => $ids ? (string) get_permalink($ids[0]) : home_url('/showings/'),
            'topic_type' => $start !== '' ? 'EVENT' : 'STANDARD', 'event_title' => $ids ? get_the_title($ids[0]) : '',
            'event_start' => $start ?: null, 'event_end' => $end ?: null, 'scheduled_for' => (string) $source['scheduled_for'],
            'created_at' => $now, 'updated_at' => $now];
        if (!$wpdb->insert(self::table(), $data)) {
            $existing = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE source_id=%d', $id));
            if ($existing) return $existing;
            throw new \RuntimeException('The Google draft could not be saved.');
        }
        return (int) $wpdb->insert_id;
    }

    public static function save(int $id, int $revision, array $data): bool {
        global $wpdb;
        $row = self::get($id);
        if (!$row || (int) $row['revision'] !== $revision || !in_array($row['status'], ['draft','approved','failed'], true) || $row['remote_name'] !== '') return false;
        Google::payload($data);
        $data['content_mode'] = $data['content_mode'] ?? 'custom';
        if (isset($data['content_mode']) && !in_array($data['content_mode'], ['shared','custom'], true)) throw new \RuntimeException('Invalid Google content mode.');
        if (!Google::date((string) $data['scheduled_for'])) throw new \RuntimeException('Enter a valid publishing date and time.');
        $data['status'] = 'draft'; $data['last_error'] = ''; $data['target_parent'] = '';
        $data['revision'] = $revision + 1; $data['updated_at'] = current_time('mysql');
        return $wpdb->update(self::table(), $data, ['id' => $id, 'revision' => $revision, 'status' => $row['status'], 'remote_name' => '']) === 1;
    }

    public static function shared_values(array $source, array $google): array {
        $values = array_intersect_key($google, array_flip(['post_text','photo_url','link_url','topic_type','event_title','event_start','event_end','scheduled_for']));
        $values['post_text'] = (string) $source['post_text'];
        $values['scheduled_for'] = (string) $source['scheduled_for'];
        $values['content_mode'] = 'shared';
        if (($source['media_type'] ?? '') === 'image') {
            $urls = json_decode((string) ($source['media_urls'] ?? ''), true);
            $values['photo_url'] = is_array($urls) && $urls ? (string) reset($urls) : (string) ($source['media_url'] ?? '');
        } elseif (empty($google['photo_url'])) {
            // A video retains its associated still; do not replace it with a resized/CDN variant.
            foreach (array_filter(array_map('absint', explode(',', (string) ($source['showing_ids'] ?? '')))) as $showing) {
                $poster = get_the_post_thumbnail_url($showing, 'full');
                if ($poster) { $values['photo_url'] = (string) $poster; break; }
            }
        }
        return $values;
    }

    public static function content_changed(array $google, array $values): bool {
        foreach ($values as $key => $value) {
            if ($key === 'content_mode') continue;
            if (($google[$key] ?? null) !== $value) return true;
        }
        return false;
    }

    public static function customized(array $google, array $source): bool {
        $mode = $google['content_mode'] ?? 'legacy';
        if ($mode !== 'legacy') return $mode === 'custom';
        // Preserve legacy overrides until the editor explicitly returns them to shared mode.
        return self::content_changed($google, self::shared_values($source, $google));
    }

    public static function migrate_modes(): bool {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM " . self::table() . " WHERE content_mode='legacy'", ARRAY_A) ?: [];
        foreach ($rows as $google) {
            $source = Store::find((int) $google['source_id']);
            if (!$source) continue;
            if ($wpdb->update(self::table(), ['content_mode'=>self::customized($google, $source) ? 'custom' : 'shared'],
                ['id'=>(int)$google['id'], 'content_mode'=>'legacy']) === false) return false;
        }
        return true;
    }

    public static function action(int $id, int $revision, string $action): bool {
        global $wpdb;
        $row = self::get($id);
        if (!$row || (int) $row['revision'] !== $revision) return false;
        $data = ['updated_at' => current_time('mysql'), 'revision' => $revision + 1];
        if ($action === 'approve') {
            if (!Google::ready()) throw new \RuntimeException('Verify the Google connection and enable publishing before approving Google posts.');
            if (!in_array($row['status'], ['draft','failed'], true) || $row['remote_name'] !== '') return false;
            Google::payload($row);
            if ((string) $row['scheduled_for'] <= current_time('mysql')) throw new \RuntimeException('Choose a future publishing time before approving this Google draft.');
            $data += ['status' => 'approved', 'target_parent' => Google::option('parent'), 'last_error' => ''];
        } elseif ($action === 'unapprove') {
            if ($row['status'] !== 'approved') return false;
            $data += ['status' => 'draft', 'target_parent' => ''];
        } elseif ($action === 'cancel') {
            if (!in_array($row['status'], ['draft','approved','failed'], true) || $row['remote_name'] !== '') return false;
            $data['status'] = 'cancelled';
        } elseif ($action === 'reopen') {
            if ($row['status'] !== 'cancelled' || $row['remote_name'] !== '') return false;
            $data += ['status' => 'draft', 'target_parent' => '', 'last_error' => ''];
        } elseif ($action === 'review_absent') {
            if ($row['status'] !== 'needs_review' || $row['remote_name'] !== '') return false;
            $data += ['status' => 'draft', 'last_error' => 'Remote review confirmed no Google post exists. Review and approve again before publishing.', 'target_parent' => ''];
        } else return false;
        return $wpdb->update(self::table(), $data, ['id' => $id, 'revision' => $revision, 'status' => $row['status']]) === 1;
    }

    public static function due(): void {
        global $wpdb;
        // Never reclaim an interrupted create: it may have reached Google before the worker died.
        $wpdb->query($wpdb->prepare("UPDATE " . self::table() . " SET status='needs_review',last_error=%s,revision=revision+1 WHERE status='publishing' AND updated_at<%s",
            'The Google worker was interrupted. Review the Business Profile; no automatic create retry will be sent.', wp_date('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS, wp_timezone())));
        $wpdb->query($wpdb->prepare("UPDATE " . self::table() . " SET status='needs_review',last_error=%s,revision=revision+1 WHERE status='removing' AND updated_at<%s",
            'Google removal was interrupted. Check the recorded post before trying again.', wp_date('Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS, wp_timezone())));
        if (!Google::ready()) return;
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM " . self::table() . " WHERE status='approved' AND scheduled_for<=%s ORDER BY scheduled_for,id LIMIT 3", current_time('mysql')));
        foreach ($ids ?: [] as $id) self::publish((int) $id);
        $rows = $wpdb->get_results("SELECT * FROM " . self::table() . " WHERE status='processing' ORDER BY updated_at,id LIMIT 3", ARRAY_A);
        foreach ($rows ?: [] as $row) self::check_remote($row);
    }

    private static function finish(int $id, string $token, array $values): bool {
        global $wpdb;
        $values['updated_at'] = current_time('mysql');
        return $wpdb->update(self::table(), $values, ['id' => $id, 'status' => 'publishing', 'worker_token' => $token]) === 1;
    }

    public static function receipt(array $data, string $parent): array {
        $name = (string) ($data['name'] ?? '');
        if (!Google::valid_name($name, $parent)) return ['status' => 'needs_review', 'last_error' => 'Google accepted the request but returned no valid post identity. Review before retrying.'];
        $state = (string) ($data['state'] ?? '');
        $status = $state === 'LIVE' ? 'posted' : ($state === 'REJECTED' ? 'rejected' : 'processing');
        return ['remote_name' => $name, 'remote_state' => $state, 'status' => $status,
            'search_url' => esc_url_raw((string) ($data['searchUrl'] ?? '')),
            'last_error' => $status === 'rejected' ? 'Google rejected this post. Review it in Business Profile before making a replacement.' : ''];
    }

    public static function publish(int $id): bool {
        global $wpdb;
        if (!Google::ready()) return false;
        $token = wp_generate_uuid4();
        $claimed = $wpdb->query($wpdb->prepare("UPDATE " . self::table() . " SET status='publishing',worker_token=%s,revision=revision+1,updated_at=%s WHERE id=%d AND status='approved' AND remote_name='' AND scheduled_for<=%s",
            $token, current_time('mysql'), $id, current_time('mysql')));
        if ($claimed !== 1) return false;
        $row = self::get($id);
        if (!$row || $row['worker_token'] !== $token) return false;
        $sent = false;
        try {
            if ($row['target_parent'] !== Google::option('parent')) throw new \RuntimeException('The selected Google profile changed after approval. Save and approve this draft again.');
            $payload = Google::payload($row);
            if (class_exists(Tracking::class)) {
                $source = (int) ($row['source_id'] ?? 0);
                $payload['callToAction']['url'] = Tracking::url($payload['callToAction']['url'], 'google', $source);
                // The caption length was approved before adding query arguments; track the CTA only.
            }
            if ($row['topic_type'] === 'EVENT' && (string) $row['event_end'] <= current_time('mysql')) throw new \RuntimeException('This event has ended. Its Google post was not sent.');
            $sent = true;
            $result = Google::request('POST', Google::BASE . $row['target_parent'] . '/localPosts', $payload);
            $values = !empty($result['error']) ? ['status' => !empty($result['ambiguous']) ? 'needs_review' : 'failed', 'last_error' => $result['error']]
                : self::receipt($result['data'], $row['target_parent']);
        } catch (\Throwable $error) {
            $values = ['status' => $sent ? 'needs_review' : 'failed', 'last_error' => $error->getMessage()];
        }
        // A failed receipt write leaves publishing in place; the stale-worker guard stops duplicates.
        return self::finish($id, $token, $values);
    }

    public static function check_remote(array $row): bool {
        global $wpdb;
        if (!in_array($row['status'], ['posted','processing','rejected','needs_review'], true)) return false;
        if (!Google::valid_name((string) $row['remote_name'], (string) $row['target_parent'])) return false;
        $result = Google::request('GET', Google::BASE . $row['remote_name']);
        if (($result['http_code'] ?? 0) === 404) $values = ['status' => 'removed', 'last_error' => 'The recorded Google post no longer exists.'];
        else $values = !empty($result['error']) ? ['last_error' => $result['error']] : self::receipt($result['data'], $row['target_parent']);
        $values['updated_at'] = current_time('mysql');
        return $wpdb->update(self::table(), $values, ['id' => (int) $row['id'], 'revision' => (int) $row['revision'], 'status' => $row['status'], 'remote_name' => $row['remote_name']]) !== false;
    }

    public static function remove(array $row): bool {
        global $wpdb;
        if (!in_array($row['status'], ['posted','processing','rejected'], true) || !Google::valid_name((string) $row['remote_name'], (string) $row['target_parent'])) return false;
        $claim = ['id' => (int) $row['id'], 'revision' => (int) $row['revision'], 'status' => $row['status']];
        if ($wpdb->update(self::table(), ['status' => 'removing', 'revision' => (int) $row['revision'] + 1, 'updated_at' => current_time('mysql')], $claim) !== 1) return false;
        $result = Google::request('DELETE', Google::BASE . $row['remote_name']);
        $removed = !empty($result['success']) || ($result['http_code'] ?? 0) === 404;
        $values = ['status' => $removed ? 'removed' : 'needs_review', 'last_error' => $removed ? '' : (string) ($result['error'] ?? 'Google removal was not confirmed.'), 'updated_at' => current_time('mysql')];
        return $wpdb->update(self::table(), $values, ['id' => (int) $row['id'], 'status' => 'removing', 'revision' => (int) $row['revision'] + 1]) === 1;
    }
}
