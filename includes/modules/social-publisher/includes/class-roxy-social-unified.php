<?php
namespace RoxySocial;
if (!defined('ABSPATH')) exit;

/** Shared review controls; provider receipts and workers remain independent. */
final class Unified {
    public static function nearby(string $left, string $right): bool {
        $a = Google::date($left); $b = Google::date($right);
        return $a && $b && abs($a->getTimestamp() - $b->getTimestamp()) < 3 * HOUR_IN_SECONDS;
    }

    private static function render_schedule_warning(array $row): void {
        if ($row['scheduled_for'] <= current_time('mysql') || !in_array($row['status'], ['draft','approved','needs_review','failed'], true)) return;
        $google = self::google_for((int) $row['id']);
        $warnings = [];
        foreach (Store::all_recent() as $other) {
            if ((int) $other['id'] === (int) $row['id'] || !in_array($other['status'], ['draft','approved','publishing','needs_review','failed'], true)) continue;
            $platforms = array_intersect(($row['platform'] ?? '') === 'both' ? ['facebook','instagram'] : [$row['platform'] ?? 'none'],
                ($other['platform'] ?? '') === 'both' ? ['facebook','instagram'] : [$other['platform'] ?? 'none']);
            if (array_diff($platforms, ['none']) && self::nearby($row['scheduled_for'], $other['scheduled_for'])) {
                $warnings[] = 'Post #' . (int) $other['id'] . ' (' . implode(', ', array_diff($platforms, ['none'])) . ')';
            }
        }
        if ($google && in_array($google['status'], ['draft','approved','processing','needs_review','failed'], true)) {
            foreach (GoogleQueue::all() as $other) {
                if ((int) $other['id'] !== (int) $google['id'] && in_array($other['status'], ['draft','approved','processing','needs_review','failed'], true)
                    && self::nearby($google['scheduled_for'], $other['scheduled_for'])) $warnings[] = 'Google post #' . (int) $other['id'];
            }
        }
        if ($warnings) echo '<p class="notice notice-warning inline"><strong>Schedule overlap:</strong> Within 3 hours of ' . esc_html(implode('; ', $warnings)) . '. Review timing before approval.</p>';
    }

    public static function google_for(int $source): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . GoogleQueue::table() . ' WHERE source_id=%d', $source), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function editable(array $row): bool {
        $story = json_decode((string) ($row['facebook_story_state'] ?? ''), true);
        return in_array($row['status'], ['draft','approved','needs_review','failed'], true)
            && !Publisher::requires_removal_review($row) && empty($row['facebook_post_id']) && empty($row['instagram_media_id'])
            && empty($row['instagram_container_id']) && empty($story['ids']) && empty($story['pending_id']);
    }

    public static function matches(array $row, string $filter): bool {
        if ($filter === 'upcoming') return $row['scheduled_for'] > current_time('mysql') && in_array($row['status'], ['draft','approved','needs_review','failed'], true);
        if ($filter === 'all' || (($row['platform'] ?? 'both') !== 'none' && $row['status'] === $filter)) return true;
        $google = self::google_for((int) $row['id']);
        return $google && ($google['status'] === $filter || ($filter === 'publishing' && $google['status'] === 'processing'));
    }

    public static function platform(bool $facebook, bool $instagram): string {
        return $facebook ? ($instagram ? 'both' : 'facebook') : ($instagram ? 'instagram' : 'none');
    }

    public static function render_destinations(array $row): void {
        $id = (int) $row['id']; $form = 'roxy-social-draft-' . $id;
        $google = self::google_for($id);
        $editable = self::editable($row);
        $google_editable = !$google || ($google['remote_name'] === '' && in_array($google['status'], ['draft','approved','failed','cancelled'], true));
        $selected = $google && $google['status'] !== 'cancelled';
        $disabled = $editable ? '' : ' disabled';
        echo '<fieldset class="roxy-destinations"><legend class="screen-reader-text">Destinations for post ' . $id . '</legend>';
        foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram'] as $key => $label) {
            $checked = in_array($row['platform'] ?? 'both', [$key,'both'], true);
            echo '<label><input form="' . $form . '" type="checkbox" name="send_' . $key . '" value="1"' . checked($checked, true, false) . $disabled . '> ' . $label . '</label> ';
        }
        echo '<label><input form="' . $form . '" type="checkbox" name="send_google" value="1"' . checked((bool) $selected, true, false) . (!$editable || !$google_editable ? ' disabled' : '') . '> Google</label></fieldset>';
        foreach (['unified' => '1', 'google_id' => $google['id'] ?? '0', 'google_revision' => $google['revision'] ?? '0'] as $key => $value) {
            echo '<input form="' . $form . '" type="hidden" name="' . $key . '" value="' . esc_attr((string) $value) . '">';
        }
        if ($selected && !$google_editable) echo '<input form="' . $form . '" type="hidden" name="send_google" value="1">';
        echo '<input form="' . $form . '" type="hidden" name="shared_defaults" value="1">';
        if ($editable && $google_editable) echo '<details' . ($google && GoogleQueue::customized($google, $row) ? ' open' : '') . '><summary>Google customization</summary><p><label><input form="' . $form . '" type="checkbox" name="customize_google" value="1"' . checked($google && GoogleQueue::customized($google, $row), true, false) . '> Customize for Google</label></p></details>';
        if ($google) self::render_google($google, false);
        elseif (!in_array($row['status'], ['removed','publishing'], true)) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_google_copy"><input type="hidden" name="source_id" value="' . $id . '">';
            wp_nonce_field('roxy_social_google_copy'); echo '<button class="button" type="submit">Prepare Google version</button></form>';
        }
    }

    public static function render_actions(array $row): void {
        self::render_schedule_warning($row);
        $id = (int) $row['id']; $form = 'roxy-social-draft-' . $id;
        $google = self::google_for($id); $editable = self::editable($row);
        $selected = $google && $google['status'] !== 'cancelled';
        if ($editable) {
            if ($row['status'] === 'needs_review') echo '<p><label><input form="' . $form . '" type="checkbox" name="remote_review_confirmed" value="1"> Remote accounts reviewed; retry is safe</label></p>';
            $all_approved = (($row['platform'] ?? 'both') === 'none' || $row['status'] === 'approved') && (!$selected || $google['status'] === 'approved');
            echo '<p><button form="' . $form . '" type="submit" name="intent" value="' . ($all_approved ? 'unapprove' : 'approve') . '" class="button button-primary roxy-unified-approve">' . ($all_approved ? 'Un-approve selected platforms' : 'Approve selected platforms') . '</button></p>';
        }
    }

    public static function render_status(array $row): void {
        $google = self::google_for((int) $row['id']);
        echo '<br><span class="description">Google: ' . esc_html($google ? self::google_status_label($google['status']) : 'Not prepared') . '</span>';
        if (class_exists(Insights::class)) Insights::links($row);
        if ($google && !empty($google['search_url']) && $google['status'] !== 'removed') echo '<p><a href="' . esc_url($google['search_url']) . '" target="_blank" rel="noopener noreferrer">View on Google</a></p>';
    }

    public static function render_google(array $google, bool $show_status = true): void {
        echo '<div class="roxy-google-version">';
        if ($show_status) echo '<p><strong>Google: ' . esc_html(self::google_status_label($google['status'])) . '</strong></p>';
        echo '<details><summary>Google preview &amp; options</summary>';
        if ($google['photo_url']) echo '<img src="' . esc_url($google['photo_url']) . '" alt="Google flyer" style="width:90px;height:110px;object-fit:contain">';
        echo '<p style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html($google['post_text']) . '</p><p>' . esc_html($google['scheduled_for']) . ' ' . esc_html(wp_timezone_string()) . '</p>';
        if ($google['topic_type'] === 'EVENT') echo '<p><strong>' . esc_html($google['event_title']) . '</strong><br>' . esc_html($google['event_start'] . ' - ' . $google['event_end']) . '</p>';
        echo '<p><a href="' . esc_url($google['link_url']) . '" target="_blank" rel="noopener noreferrer">Ticket / schedule link</a></p>';
        if ($google['last_error']) echo '<p role="alert" style="color:#b32d2e">' . esc_html($google['last_error']) . '</p>';
        if ($google['remote_name'] === '' && in_array($google['status'], ['draft','approved','failed'], true)) {
            echo '<p><a class="button" href="' . esc_url(GoogleAdmin::url(['edit' => $google['id']])) . '">Customize for Google</a></p>';
            GoogleAdmin::action_button($google, $google['status'] === 'approved' ? 'unapprove' : 'approve', $google['status'] === 'approved' ? 'Un-approve Google' : 'Approve Google', !Google::ready());
            GoogleAdmin::action_button($google, 'cancel', 'Cancel Google');
        } elseif ($google['status'] === 'cancelled') GoogleAdmin::action_button($google, 'reopen', 'Reopen Google draft');
        if ($google['search_url'] && $google['status'] !== 'removed') echo '<p><a href="' . esc_url($google['search_url']) . '" target="_blank" rel="noopener noreferrer">View on Google</a></p>';
        if ($google['remote_name'] && in_array($google['status'], ['posted','processing','rejected','needs_review'], true)) {
            GoogleAdmin::action_button($google, 'check', 'Check Google status');
            if ($google['status'] !== 'needs_review') GoogleAdmin::action_button($google, 'remove', 'Remove Google post');
        }
        if ($google['status'] === 'needs_review' && $google['remote_name'] === '') {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_google_action"><input type="hidden" name="google_action" value="review_absent"><input type="hidden" name="id" value="' . (int) $google['id'] . '"><input type="hidden" name="revision" value="' . (int) $google['revision'] . '">';
            wp_nonce_field('roxy_social_google_action');
            echo '<label><input type="checkbox" name="remote_reviewed" value="1" required> Confirmed absent on Google</label><p><button class="button">Return Google to draft</button></p></form>';
        }
        echo '</details></div>';
    }

    public static function google_status_label(string $status): string {
        return $status === 'approved' ? 'Scheduled' : ucwords(str_replace('_', ' ', $status));
    }

    public static function render_orphans(string $filter): void {
        $rows = array_filter(GoogleQueue::all(), static function ($row) use ($filter) {
            return (!$row['source_id'] || !Store::find((int) $row['source_id'])) && ($filter === 'all' || $row['status'] === $filter);
        });
        if (!$rows) return;
        echo '<h2>Other Google posts</h2><div class="roxy-orphan-posts">';
        foreach ($rows as $row) self::render_google($row);
        echo '</div>';
    }

    /** Save both snapshots atomically; no publish request is made by this action. */
    public static function save(int $id, array $input): array {
        global $wpdb;
        if (empty($input['shared_defaults']) && !array_key_exists('sync_google', $input)) throw new \RuntimeException('This editor has been updated. Reload before saving.');
        if ($wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('The draft could not be locked. Try again.');
        $deferred = GoogleQueue::$defer_source_sync;
        GoogleQueue::$defer_source_sync = true;
        try {
            $wpdb->get_row($wpdb->prepare('SELECT id FROM ' . Store::table_name() . ' WHERE id=%d FOR UPDATE', $id));
            $row = Store::find($id);
            if (!$row || !self::editable($row) || !hash_equals(Store::draft_revision($row), (string) ($input['draft_revision'] ?? ''))) throw new \RuntimeException('This draft changed or is locked. Reload before saving.');
            $wpdb->get_row($wpdb->prepare('SELECT id FROM ' . GoogleQueue::table() . ' WHERE source_id=%d FOR UPDATE', $id));
            $google = self::google_for($id);
            if ((int) ($google['id'] ?? 0) !== (int) ($input['google_id'] ?? 0) || (int) ($google['revision'] ?? 0) !== (int) ($input['google_revision'] ?? 0)) throw new \RuntimeException('The Google version changed. Reload before saving.');
            $platform = self::platform(!empty($input['send_facebook']), !empty($input['send_instagram']));
            $selected = !empty($input['send_google']);
            if ($platform === 'none' && !$selected) throw new \RuntimeException('Select at least one platform.');
            $text = sanitize_textarea_field(wp_unslash((string) ($input['post_text'] ?? '')));
            $date = Google::date((string) ($input['scheduled_for'] ?? ''));
            if ($text === '' || !$date) throw new \RuntimeException('Enter a caption and a valid publishing time.');
            $scheduled = $date->format('Y-m-d H:i:s');
            $mediaChanged = ($input['media_changed'] ?? '') === '1';
            $mediaType = $mediaChanged ? sanitize_key((string) ($input['media_type'] ?? '')) : $row['media_type'];
            $story = !empty($input['publish_facebook_story']) && $mediaType === 'video' && in_array($platform, ['both','facebook'], true);
            $changed = $text !== $row['post_text'] || $scheduled !== $row['scheduled_for'] || $platform !== $row['platform'] || $mediaChanged || (int) $story !== (int) $row['publish_facebook_story'];
            $approve = ($input['intent'] ?? '') === 'approve';
            $unapprove = ($input['intent'] ?? '') === 'unapprove';
            if ($approve && $row['status'] === 'needs_review' && empty($input['remote_review_confirmed'])) throw new \RuntimeException('Review the remote accounts and confirm that retrying is safe.');
            if ($changed && !Store::update_draft($id, $text, $scheduled,
                $mediaChanged ? esc_url_raw((string) ($input['media_url'] ?? '')) : null, $mediaType, Store::draft_revision($row),
                $mediaChanged ? Store::sanitize_media_urls((array) json_decode(wp_unslash((string) ($input['media_urls'] ?? '[]')), true)) : null, $story, $platform)) throw new \RuntimeException('The shared draft could not be saved. Reload before retrying.');
            $fresh = Store::find($id);
            if ($approve && $fresh['campaign_key'] !== 'manual' && !in_array($fresh['ai_status'], ['ready','manual'], true) && AI::enabled()) throw new \RuntimeException('Finish or edit the caption before approving this post.');
            $google = self::google_for($id);
            if ($selected) {
                if (!$google) { GoogleQueue::from_source($id); $google = self::google_for($id); }
                if ($google['status'] === 'cancelled') { GoogleQueue::action((int) $google['id'], (int) $google['revision'], 'reopen'); $google = self::google_for($id); }
                if (in_array($google['status'], ['needs_review','rejected'], true)) throw new \RuntimeException('Resolve the Google review separately before approving this post.');
                $custom = !empty($input['customize_google']) || (array_key_exists('sync_google', $input) && empty($input['sync_google']));
                if ($google['remote_name'] === '' && !$custom) {
                    $values = GoogleQueue::shared_values($fresh, $google);
                    if (GoogleQueue::content_changed($google, $values) || GoogleQueue::customized($google, $fresh)) {
                        if (!GoogleQueue::save((int) $google['id'], (int) $google['revision'], $values)) throw new \RuntimeException('The Google version could not be saved.');
                        $google = self::google_for($id);
                    }
                } elseif ($google['remote_name'] === '' && $custom && !GoogleQueue::customized($google, $row)) {
                    $values = array_intersect_key($google, array_flip(['post_text','photo_url','link_url','topic_type','event_title','event_start','event_end','scheduled_for']));
                    $values['content_mode'] = 'custom';
                    if (!GoogleQueue::save((int) $google['id'], (int) $google['revision'], $values)) throw new \RuntimeException('Google customization could not be saved.');
                    $google = self::google_for($id);
                }
                if ($approve && $google['remote_name'] === '' && $google['status'] !== 'approved') {
                    if (!GoogleQueue::action((int) $google['id'], (int) $google['revision'], 'approve')) throw new \RuntimeException('Google approval failed.');
                }
            } elseif ($google && $google['status'] !== 'cancelled') {
                if ($google['remote_name'] !== '' || !GoogleQueue::action((int) $google['id'], (int) $google['revision'], 'cancel')) throw new \RuntimeException('This Google post cannot be deselected while publishing or already live.');
            }
            if ($unapprove) {
                $google = self::google_for($id);
                if ($selected && $google && $google['status'] === 'approved' && !GoogleQueue::action((int) $google['id'], (int) $google['revision'], 'unapprove')) throw new \RuntimeException('Google could not be unapproved.');
                $fresh = Store::find($id);
                if ($fresh['status'] === 'approved' && !Store::update_status($id, 'draft', Store::draft_revision($fresh))) throw new \RuntimeException('Meta could not be unapproved.');
            }
            if ($approve && $platform !== 'none' && $fresh['status'] !== 'approved') {
                if ($scheduled <= current_time('mysql')) throw new \RuntimeException('Choose a future publishing time before approval.');
                if (empty($fresh['media_url']) && $platform !== 'facebook') throw new \RuntimeException('Instagram requires an image or video before approval.');
                if (!Store::update_status($id, 'approved', Store::draft_revision($fresh))) throw new \RuntimeException('Facebook / Instagram approval failed.');
            }
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Draft save was not confirmed. Reload and review.');
            $google = self::google_for($id);
            return ['revision' => Store::draft_revision(Store::find($id)), 'google_id' => $google['id'] ?? 0, 'google_revision' => $google['revision'] ?? 0,
                'message' => $approve ? 'Selected platforms approved.' : ($unapprove ? 'Selected platforms returned to draft.' : 'Saved. Changes require approval again.')];
        } catch (\Throwable $error) { $wpdb->query('ROLLBACK'); throw $error; }
        finally { GoogleQueue::$defer_source_sync = $deferred; }
    }

    public static function handle(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = absint($_POST['id'] ?? 0);
        check_admin_referer('roxy_social_update_draft_' . $id);
        try { $result = self::save($id, $_POST); }
        catch (\Throwable $error) {
            if (wp_doing_ajax()) wp_send_json_error(['message' => $error->getMessage()], 409);
            wp_die(esc_html($error->getMessage()));
        }
        if (wp_doing_ajax()) wp_send_json_success($result);
        wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&status=all&updated=1')); exit;
    }

    public static function delete_local(int $id): bool {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            $wpdb->get_row($wpdb->prepare('SELECT id FROM ' . Store::table_name() . ' WHERE id=%d FOR UPDATE', $id));
            $wpdb->get_row($wpdb->prepare('SELECT id FROM ' . GoogleQueue::table() . ' WHERE source_id=%d FOR UPDATE', $id));
            $google = self::google_for($id);
            if ($google && in_array($google['status'], ['publishing','removing'], true)) throw new \RuntimeException('Google is processing this post. Try again after it finishes.');
            if ($google && $google['remote_name'] === '' && in_array($google['status'], ['draft','approved','failed'], true)
                && !GoogleQueue::action((int) $google['id'], (int) $google['revision'], 'cancel')) throw new \RuntimeException('The queued Google version could not be cancelled.');
            if (Store::delete_unposted($id) === null) throw new \RuntimeException('The post could not be deleted. Reload and review.');
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Deletion was not confirmed.');
            return true;
        } catch (\Throwable $error) { $wpdb->query('ROLLBACK'); throw $error; }
    }
}
