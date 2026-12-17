<?php
namespace RoxySocial;
if (!defined('ABSPATH')) exit;

final class GoogleAdmin {
    public static function init(): void {
        foreach (['settings','connect','callback','discover','select','enable','disconnect','copy','save','action'] as $action) {
            add_action('admin_post_roxy_social_google_' . $action, [__CLASS__, $action]);
        }
        add_action('roxy_social_publish_due', [GoogleQueue::class, 'due']);
        add_action('roxy_social_publish_due', [GoogleQueue::class, 'sync_upcoming'], 5, 0);
        add_action('roxy_social_draft_saved', [GoogleQueue::class, 'source_saved']);
        if (get_option('roxy_social_google_schema') !== '2' && GoogleQueue::install()) {
            if (GoogleQueue::migrate_modes()) update_option('roxy_social_google_schema', '2', false);
        }
    }

    public static function url(array $args = []): string {
        if (isset($args['edit'])) { $args['google_edit'] = $args['edit']; unset($args['edit']); }
        return add_query_arg(array_merge(['page' => 'roxy-social-posts', 'status' => 'all'], $args), admin_url('admin.php'));
    }

    private static function guard(string $action, bool $settings = false): void {
        if (!roxy_suite_user_can_access_admin() || ($settings && !current_user_can('manage_options'))) wp_die('Insufficient permissions.');
        check_admin_referer('roxy_social_google_' . $action);
    }

    private static function redirect(string $message, array $args = []): void {
        set_transient('roxy_social_google_notice_' . get_current_user_id(), $message, 120);
        if (in_array((string) ($_REQUEST['action'] ?? ''), ['roxy_social_google_settings','roxy_social_google_callback','roxy_social_google_discover','roxy_social_google_select','roxy_social_google_enable','roxy_social_google_disconnect'], true)) $args = array_merge(['tab'=>'settings','section'=>'google'], $args);
        wp_safe_redirect(self::url($args)); exit;
    }

    private static function form(string $action, array $hidden = []): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:12px 0">';
        echo '<input type="hidden" name="action" value="roxy_social_google_' . esc_attr($action) . '">';
        wp_nonce_field('roxy_social_google_' . $action);
        foreach ($hidden as $name => $value) echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
    }

    public static function settings(): void {
        self::guard('settings', true);
        $client = sanitize_text_field(wp_unslash((string) ($_POST['client_id'] ?? '')));
        $secret = trim(wp_unslash((string) ($_POST['client_secret'] ?? '')));
        if ($client !== '' && !preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/D', $client)) self::redirect('Enter a valid Google web application OAuth client ID.');
        $changed = $client !== Google::option('client_id') || $secret !== '';
        if ($client !== Google::option('client_id') && $secret === '') self::redirect('Enter the matching client secret when changing the OAuth client.');
        try { if ($secret !== '') Google::save_secret('client_secret', $secret); } catch (\Throwable $error) { self::redirect($error->getMessage()); }
        update_option('roxy_social_google_client_id', $client, false);
        if ($changed) self::reset_connection();
        self::redirect('Google settings saved.');
    }

    private static function reset_connection(): void {
        foreach (['refresh_token','verified_parent','parent','location_label'] as $key) delete_option('roxy_social_google_' . $key);
        update_option('roxy_social_google_enabled', false, false);
        delete_transient('roxy_social_google_access');
        delete_transient('roxy_social_google_locations');
    }

    public static function disconnect(): void {
        self::guard('disconnect', true);
        self::reset_connection();
        self::redirect('Google disconnected locally and publishing paused. Existing Google posts and Meta schedules are unchanged. You can also revoke the app in your Google account.');
    }

    public static function connect(): void {
        self::guard('connect', true);
        if (Google::option('client_id') === '' || Google::secret('client_secret') === '') self::redirect('Save your Google OAuth client ID and secret first.');
        $state = bin2hex(random_bytes(32));
        set_transient('roxy_social_google_oauth_' . get_current_user_id(), ['hash' => hash('sha256', $state), 'session' => hash('sha256', wp_get_session_token())], 10 * MINUTE_IN_SECONDS);
        $url = add_query_arg(['client_id' => Google::option('client_id'), 'redirect_uri' => Google::redirect_url(), 'response_type' => 'code',
            'scope' => Google::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state], 'https://accounts.google.com/o/oauth2/v2/auth');
        wp_redirect($url); exit;
    }

    public static function callback(): void {
        if (!roxy_suite_user_can_access_admin() || !current_user_can('manage_options')) wp_die('Insufficient permissions.');
        $key = 'roxy_social_google_oauth_' . get_current_user_id();
        $expected = get_transient($key);
        delete_transient($key);
        $state = (string) ($_GET['state'] ?? '');
        if (!is_array($expected) || !hash_equals($expected['hash'], hash('sha256', $state)) || !hash_equals($expected['session'], hash('sha256', wp_get_session_token()))) wp_die('Google authorization expired or could not be verified. Start connecting again.');
        if (!empty($_GET['error'])) self::redirect('Google authorization was not completed. Existing credentials were retained.');
        $code = wp_unslash((string) ($_GET['code'] ?? ''));
        if ($code === '') self::redirect('Google returned no authorization code.');
        try { Google::exchange_code($code); } catch (\Throwable $error) { self::redirect($error->getMessage()); }
        delete_transient('roxy_social_google_locations');
        self::redirect('Google connected. Load your profiles, select the Roxy, and verify access before enabling publishing.');
    }

    public static function discover(): void {
        self::guard('discover', true);
        try {
            $locations = Google::discover();
            set_transient('roxy_social_google_locations', $locations, 15 * MINUTE_IN_SECONDS);
            self::redirect($locations ? 'Profiles loaded. Select the Roxy profile below.' : 'Google returned no accessible profiles. Connect with the profile owner account.');
        } catch (\Throwable $error) { self::redirect($error->getMessage()); }
    }

    public static function select(): void {
        self::guard('select', true);
        $parent = (string) ($_POST['parent'] ?? '');
        $locations = get_transient('roxy_social_google_locations');
        if (!is_array($locations) || !isset($locations[$parent]) || !Google::valid_parent($parent)) self::redirect('Load profiles again before selecting one.');
        // The posts endpoint is checked too: listing locations alone does not establish publishing API access.
        $result = Google::request('GET', Google::BASE . $parent . '/localPosts?pageSize=1');
        if (!empty($result['error'])) self::redirect($result['error']);
        update_option('roxy_social_google_enabled', false, false);
        update_option('roxy_social_google_parent', $parent, false);
        update_option('roxy_social_google_verified_parent', $parent, false);
        update_option('roxy_social_google_location_label', $locations[$parent]['title'] . ' - ' . $locations[$parent]['address'], false);
        self::redirect('Google profile access verified. Publishing is still paused until you enable it.');
    }

    public static function enable(): void {
        self::guard('enable', true);
        $enabled = isset($_POST['enabled']);
        if ($enabled) {
            $parent = (string) Google::option('parent');
            if (!Google::valid_parent($parent) || Google::secret('refresh_token') === '') self::redirect('Connect Google and select a verified profile first.');
            $result = Google::request('GET', Google::BASE . $parent . '/localPosts?pageSize=1');
            if (!empty($result['error'])) self::redirect($result['error']);
            update_option('roxy_social_google_verified_parent', $parent, false);
        }
        update_option('roxy_social_google_enabled', $enabled, false);
        self::redirect($enabled ? 'Google publishing enabled. Only separately approved Google drafts will publish.' : 'Google publishing paused.');
    }

    public static function copy(): void {
        self::guard('copy');
        try {
            $id = GoogleQueue::from_source(absint($_POST['source_id'] ?? 0));
            wp_safe_redirect(self::url(['edit' => $id])); exit;
        } catch (\Throwable $error) { self::redirect($error->getMessage()); }
    }

    public static function save(): void {
        self::guard('save');
        $id = absint($_POST['id'] ?? 0);
        $data = [];
        foreach (['post_text','event_title'] as $key) $data[$key] = sanitize_textarea_field(wp_unslash((string) ($_POST[$key] ?? '')));
        foreach (['photo_url','link_url'] as $key) $data[$key] = esc_url_raw(wp_unslash((string) ($_POST[$key] ?? '')));
        $data['topic_type'] = (string) ($_POST['topic_type'] ?? 'STANDARD');
        $data['content_mode'] = 'custom';
        foreach (['event_start','event_end','scheduled_for'] as $key) {
            $date = Google::date((string) ($_POST[$key] ?? ''));
            $data[$key] = $date ? $date->format('Y-m-d H:i:s') : null;
        }
        try {
            if (!GoogleQueue::save($id, absint($_POST['revision'] ?? 0), $data)) self::redirect('The Google draft changed or is locked. Reload before editing.');
        } catch (\Throwable $error) {
            set_transient('roxy_social_google_input_' . get_current_user_id(), ['id' => $id, 'revision' => absint($_POST['revision'] ?? 0), 'data' => $data], 10 * MINUTE_IN_SECONDS);
            self::redirect($error->getMessage(), ['edit' => $id]);
        }
        self::redirect('Google draft saved. Review and approve it separately from Meta.');
    }

    public static function action(): void {
        self::guard('action');
        $id = absint($_POST['id'] ?? 0); $revision = absint($_POST['revision'] ?? 0);
        $action = (string) ($_POST['google_action'] ?? '');
        try {
            $row = GoogleQueue::get($id);
            if (!$row || (int) $row['revision'] !== $revision) self::redirect('The Google draft changed. Reload before trying again.');
            if ($action === 'check') $saved = GoogleQueue::check_remote($row);
            elseif ($action === 'remove') $saved = GoogleQueue::remove($row);
            else {
                if ($action === 'review_absent' && empty($_POST['remote_reviewed'])) self::redirect('Check the Business Profile and confirm no matching Google post exists first.');
                $saved = GoogleQueue::action($id, $revision, $action);
            }
            self::redirect($saved ? 'Google post updated.' : 'No change was made. Reload and review the current Google status.');
        } catch (\Throwable $error) { self::redirect($error->getMessage()); }
    }

    public static function render(): void {
        if (!roxy_suite_user_can_access_admin()) return;
        $notice_key = 'roxy_social_google_notice_' . get_current_user_id();
        $notice = get_transient($notice_key); delete_transient($notice_key);
        if ($notice) echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
        echo '<h2>Google Business Profile</h2><p><strong>' . (Google::ready() ? 'Publishing enabled' : 'Publishing paused') . '</strong>';
        if (Google::option('location_label')) echo ' &middot; ' . esc_html(Google::option('location_label'));
        echo '</p>';
        if (get_option('roxy_social_google_schema') !== '2') { echo '<div class="notice notice-error"><p>The Google queue is unavailable. Its database setup needs attention.</p></div>'; return; }
        if (current_user_can('manage_options')) self::render_connection();
        $edit = GoogleQueue::get(absint($_GET['edit'] ?? 0));
        $input_key = 'roxy_social_google_input_' . get_current_user_id();
        $input = get_transient($input_key); delete_transient($input_key);
        if ($edit && is_array($input) && (int) $input['id'] === (int) $edit['id'] && (int) $input['revision'] === (int) $edit['revision']) $edit = array_merge($edit, $input['data']);
        if ($edit && in_array($edit['status'], ['draft','approved','failed'], true) && $edit['remote_name'] === '') self::render_editor($edit);
        echo '<h2>Google Posts</h2>';
        self::form('copy');
        echo '<label for="roxy-google-source">Social draft</label> <select id="roxy-google-source" name="source_id" style="max-width:100%" required><option value="">Select a draft</option>';
        foreach (array_reverse(Store::all_recent()) as $row) {
            if (in_array($row['status'], ['removed','publishing'], true)) continue;
            $label = '#' . $row['id'] . ' - ' . $row['scheduled_for'] . ' - ' . wp_trim_words($row['post_text'], 12);
            echo '<option value="' . (int) $row['id'] . '">' . esc_html($label) . '</option>';
        }
        echo '</select> <button class="button" type="submit">Prepare Google Draft</button></form>';
        echo '<div style="overflow-x:auto"><table class="widefat striped" style="min-width:760px"><thead><tr><th>Scheduled</th><th>Post</th><th>Flyer</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        foreach (GoogleQueue::all() as $row) {
            echo '<tr><td>' . esc_html($row['scheduled_for']) . '<br>' . esc_html(wp_timezone_string()) . '</td><td style="max-width:480px;white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html($row['post_text']);
            if ($row['topic_type'] === 'EVENT') echo '<p><strong>' . esc_html($row['event_title']) . '</strong><br>' . esc_html($row['event_start'] . ' - ' . $row['event_end']) . '</p>';
            echo '</td><td>';
            if ($row['photo_url']) echo '<img src="' . esc_url($row['photo_url']) . '" alt="Google post flyer" style="width:90px;height:110px;object-fit:contain">';
            echo '</td><td>' . esc_html(ucwords(str_replace('_', ' ', $row['status'])));
            if ($row['remote_state']) echo '<br>' . esc_html($row['remote_state']);
            if ($row['last_error']) echo '<p style="max-width:320px;color:#b32d2e">' . esc_html($row['last_error']) . '</p>';
            if ($row['search_url']) echo '<p><a href="' . esc_url($row['search_url']) . '" target="_blank" rel="noopener noreferrer">View on Google</a></p>';
            echo '</td><td>';
            if (in_array($row['status'], ['draft','approved','failed'], true) && $row['remote_name'] === '') {
                echo '<a class="button" href="' . esc_url(self::url(['edit' => $row['id']])) . '">Edit</a>';
                if ($row['status'] === 'approved') self::action_button($row, 'unapprove', 'Un-approve');
                else self::action_button($row, 'approve', 'Approve', !Google::ready());
                self::action_button($row, 'cancel', 'Cancel');
            }
            if ($row['remote_name'] !== '' && in_array($row['status'], ['posted','processing','rejected','needs_review'], true)) {
                self::action_button($row, 'check', 'Check Google status');
                if (in_array($row['status'], ['posted','processing','rejected'], true)) self::action_button($row, 'remove', 'Remove Google post');
            }
            if ($row['status'] === 'needs_review' && $row['remote_name'] === '') {
                self::form('action', ['id' => $row['id'], 'revision' => $row['revision'], 'google_action' => 'review_absent']);
                echo '<label><input type="checkbox" name="remote_reviewed" value="1" required> I checked Google; this post was not published.</label><p><button class="button" type="submit">Return to Draft After Review</button></p></form>';
            }
            if ($row['status'] === 'cancelled' && $row['remote_name'] === '') self::action_button($row, 'reopen', 'Reopen Draft');
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function action_button(array $row, string $action, string $label, bool $disabled = false): void {
        self::form('action', ['id' => $row['id'], 'revision' => $row['revision'], 'google_action' => $action]);
        echo '<button type="submit" class="button"' . ($disabled ? ' disabled' : '') . ($action === 'remove' ? ' onclick="return confirm(\'Remove this recorded Google post? Facebook and Instagram are not affected.\')"' : '') . '>' . esc_html($label) . '</button></form>';
    }

    public static function render_connection(): void {
        echo '<details><summary>Google Connection</summary><p>API project: <code>newport-roxy-publisher</code>, number <code>404791474644</code>. Access application case <code>5-7862000041326</code>.</p>';
        echo '<p>After approval, enable Google My Business API, My Business Account Management API, and My Business Business Information API in the Roxy Publisher project. Create a Web application OAuth client and use this redirect URI:</p><p><code>' . esc_html(Google::redirect_url()) . '</code></p>';
        self::form('settings');
        echo '<p><label>OAuth Client ID<br><input class="large-text" name="client_id" value="' . esc_attr(Google::option('client_id')) . '" autocomplete="off"></label></p><p><label>Client Secret<br><input class="regular-text" name="client_secret" type="password" value="" autocomplete="new-password"></label></p><button type="submit" class="button">Save Google Connection</button></form>';
        self::form('connect'); echo '<button class="button" type="submit">Connect Google</button></form>';
        self::form('discover'); echo '<button class="button" type="submit">Load Google Profiles</button></form>';
        $locations = get_transient('roxy_social_google_locations');
        if (is_array($locations) && $locations) {
            self::form('select'); echo '<label>Business Profile <select name="parent">';
            foreach ($locations as $parent => $location) echo '<option value="' . esc_attr($parent) . '"' . selected(Google::option('parent'), $parent, false) . '>' . esc_html($location['title'] . ' - ' . $location['address']) . '</option>';
            echo '</select></label> <button class="button" type="submit">Select and Verify Profile</button></form>';
        }
        self::form('enable'); echo '<label><input type="checkbox" name="enabled" value="1"' . checked((bool) Google::option('enabled', false), true, false) . '> Enable approved Google posts</label> <button class="button" type="submit">Save Publishing Setting</button></form>';
        self::form('disconnect'); echo '<button class="button" type="submit" onclick="return confirm(\'Disconnect Google and pause its queue? Existing posts will remain on Google.\')">Disconnect Google</button></form></details>';
    }

    private static function render_editor(array $row): void {
        echo '<h2>Edit Google Draft #' . (int) $row['id'] . '</h2>';
        self::form('save', ['id' => $row['id'], 'revision' => $row['revision']]);
        echo '<p><label>Post text<br><textarea name="post_text" class="large-text" rows="6" maxlength="1500" required>' . esc_textarea($row['post_text']) . '</textarea></label></p>';
        echo '<p><label>Post type <select name="topic_type"><option value="STANDARD"' . selected($row['topic_type'], 'STANDARD', false) . '>Update</option><option value="EVENT"' . selected($row['topic_type'], 'EVENT', false) . '>Event</option></select></label></p>';
        foreach (['photo_url' => 'Flyer URL (JPG or PNG)', 'link_url' => 'Ticket / schedule link', 'event_title' => 'Event title'] as $key => $label) {
            echo '<p><label>' . esc_html($label) . '<br><input class="large-text" name="' . esc_attr($key) . '" type="' . ($key === 'event_title' ? 'text' : 'url') . '" value="' . esc_attr($row[$key]) . '"' . ($key === 'event_title' ? ' maxlength="58"' : ' required') . '></label></p>';
        }
        echo '<p><button type="button" class="button" id="roxy-google-pick-photo">Choose Flyer</button></p>';
        foreach (['scheduled_for' => 'Publish at', 'event_start' => 'Event starts', 'event_end' => 'Event ends'] as $key => $label) {
            echo '<p><label>' . esc_html($label) . ' <input type="datetime-local" name="' . esc_attr($key) . '" value="' . esc_attr(str_replace(' ', 'T', substr((string) $row[$key], 0, 16))) . '"' . ($key === 'scheduled_for' ? ' required' : '') . '></label> ' . esc_html(wp_timezone_string()) . '</p>';
        }
        echo '<button type="submit" class="button button-primary">Save Google Draft</button></form>';
        echo '<script>(function(){var b=document.getElementById("roxy-google-pick-photo");if(!b)return;b.onclick=function(){if(!window.wp||!wp.media)return;var f=wp.media({title:"Choose Google flyer",button:{text:"Use flyer"},multiple:false,library:{type:"image"}});f.on("select",function(){var a=f.state().get("selection").first().toJSON();b.closest("form").querySelector("[name=photo_url]").value=a.url||"";});f.open();};})();</script>';
    }

    public static function notice(): void {
        $key = 'roxy_social_google_notice_' . get_current_user_id();
        $message = get_transient($key); delete_transient($key);
        if ($message) echo '<div class="notice notice-info"><p>' . esc_html($message) . '</p></div>';
    }

    public static function editor(array $row): void {
        $key = 'roxy_social_google_input_' . get_current_user_id();
        $input = get_transient($key); delete_transient($key);
        if (is_array($input) && (int) $input['id'] === (int) $row['id'] && (int) $input['revision'] === (int) $row['revision']) $row = array_merge($row, $input['data']);
        echo '<p><a href="' . esc_url(self::url()) . '">Back to drafts</a></p>';
        self::render_editor($row);
    }
}
