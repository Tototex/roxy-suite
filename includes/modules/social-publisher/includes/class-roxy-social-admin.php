<?php
namespace RoxySocial;

if (!defined('ABSPATH')) exit;

final class Admin {
    public static function init(): void {
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_filter('wp_prepare_attachment_for_js', [__CLASS__, 'prepare_attachment_for_js'], 10, 3);
        add_action('admin_post_roxy_social_status', [__CLASS__, 'handle_status']);
        add_action('admin_post_roxy_social_hangar_settings', [__CLASS__, 'save_hangar_settings']);
        add_action('admin_post_roxy_social_video_settings', [__CLASS__, 'save_video_settings']);
        add_action('admin_post_roxy_social_meta_settings', ['\\RoxySocial\\Meta', 'save_settings']);
        add_action('admin_post_roxy_social_meta_callback', ['\\RoxySocial\\Meta', 'handle_callback']);
        add_action('admin_post_roxy_social_meta_verify', ['\\RoxySocial\\Meta', 'verify_connection']);
        add_action('admin_post_roxy_social_update_draft', [__CLASS__, 'update_draft']);
        add_action('wp_ajax_roxy_social_update_draft', [__CLASS__, 'update_draft']);
        add_action('admin_post_roxy_social_delete_draft', [__CLASS__, 'delete_draft']);
        add_action('admin_post_roxy_social_publish_now', [__CLASS__, 'publish_now']);
        add_action('admin_post_roxy_social_retry_facebook_story', [__CLASS__, 'retry_facebook_story']);
        add_action('admin_post_roxy_social_remove_published', [__CLASS__, 'remove_published']);
        add_action('admin_post_roxy_social_confirm_remote_removal', [__CLASS__, 'confirm_remote_removal']);
        add_action('admin_post_roxy_social_create_manual', [__CLASS__, 'create_manual']);
        add_action('admin_post_roxy_social_remove_media', [__CLASS__, 'remove_media']);
        add_action('admin_post_roxy_social_auto_approve', [__CLASS__, 'save_auto_approve']);
        add_action('admin_post_roxy_social_retry_ai', [__CLASS__, 'retry_ai']);
        add_action('wp_ajax_roxy_social_hangar_search', [__CLASS__, 'ajax_hangar_search']);
        add_action('wp_ajax_roxy_social_hangar_assign', [__CLASS__, 'ajax_hangar_assign']);
        add_action('wp_ajax_roxy_social_hangar_import_featured', [__CLASS__, 'ajax_hangar_import_featured']);
        add_action('wp_ajax_roxy_social_hangar_thumbnail', [__CLASS__, 'ajax_hangar_thumbnail']);
    }

    public static function enqueue_assets(string $hook): void {
        if ($hook === 'roxy-suite_page_roxy-social-posts') wp_enqueue_media();
    }

    public static function prepare_attachment_for_js(array $response, $attachment, $meta = null): array {
        $attachment_id = is_object($attachment) ? (int) ($attachment->ID ?? 0) : (int) ($attachment['ID'] ?? 0);
        $poster = (string) get_post_meta($attachment_id, '_roxy_social_video_poster_url', true);
        if ($poster !== '' && (($response['type'] ?? '') === 'video' || ($response['mime'] ?? '') === 'video/mp4')) {
            $response['thumbnail'] = $poster;
            $response['icon'] = $poster;
        }
        return $response;
    }

    public static function render_showing_media_picker(int $post_id): void {
        if ($post_id <= 0 || !Hangar::has_credentials()) {
            echo '<div class="roxy-help" style="margin-top:8px">Connect Hangar under <a href="' . esc_url(admin_url('admin.php?page=roxy-social-posts&tab=hangar')) . '">Roxy Suite → Social Posts → Hangar Assets</a> to import a poster here.</div>';
            return;
        }
        echo '<div class="roxy-help" style="margin-top:8px"><strong>Hangar Poster</strong></div><div style="grid-column:1/-1;max-width:860px"><input id="roxy-showing-hangar-search" type="search" placeholder="Search Hangar by movie title" style="width:70%"> <button type="button" class="button" id="roxy-showing-hangar-search-button">Search</button><div id="roxy-showing-hangar-results" style="margin-top:8px"></div></div>';
        echo '<script>(function(){var b=document.getElementById("roxy-showing-hangar-search-button"),q=document.getElementById("roxy-showing-hangar-search"),o=document.getElementById("roxy-showing-hangar-results");if(!b)return;var titleValue=function(){if(window.wp&&wp.data)return (wp.data.select("core/editor").getEditedPostAttribute("title")||"").trim();var f=document.querySelector("#title, textarea.editor-post-title__input, input.editor-post-title__input");return f?(f.value||"").trim():"";};var syncTitle=function(){if(!q.value||q.dataset.roxyManual!=="1")q.value=titleValue();};if(q)q.addEventListener("input",function(){q.dataset.roxyManual="1";});syncTitle();if(window.wp&&wp.data)wp.data.subscribe(syncTitle);window.roxyImportFeatured=function(id,name){var d=new URLSearchParams({action:"roxy_social_hangar_import_featured",nonce:"' . esc_js(wp_create_nonce('roxy_social_hangar_import_featured')) . '",post_id:"' . (int) $post_id . '",asset_id:id,filename:name});o.innerHTML="Importing poster...";fetch(ajaxurl,{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:d}).then(function(r){return r.json()}).then(function(r){o.innerHTML=r.success?"Poster imported and set as the featured image.":"Could not import that poster.";if(r.success&&window.wp&&wp.data&&r.data&&r.data.attachment_id){wp.data.dispatch("core/editor").editPost({featured_media:Number(r.data.attachment_id)});}}).catch(function(){o.innerHTML="Poster import failed.";});};b.onclick=function(){o.innerHTML="Searching...";var d=new URLSearchParams({action:"roxy_social_hangar_search",nonce:"' . esc_js(wp_create_nonce('roxy_social_hangar_search')) . '",term:q.value});fetch(ajaxurl,{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:d}).then(function(r){return r.json()}).then(function(r){if(!r.success){o.innerHTML="Search failed.";return;}var images=r.data.filter(function(a){return /\.(jpe?g|png|webp)$/i.test(a.filename);});if(!images.length){o.innerHTML="No poster images found.";return;}o.innerHTML="<table class=\"widefat striped\"><thead><tr><th>Preview</th><th>Asset</th><th>Details</th><th>Action</th></tr></thead><tbody>"+images.map(function(a){var thumb=ajaxurl+"?action=roxy_social_hangar_thumbnail&nonce=' . esc_js(wp_create_nonce('roxy_social_hangar_thumbnail')) . '&asset_id="+Number(a.asset_id);return "<tr><td><img src=\""+thumb+"\" alt=\"\" style=\"width:72px;height:96px;object-fit:contain;background:#f0f0f1\"></td><td>"+esc(a.filename)+"</td><td>"+esc(a.asset_category)+"<br>"+esc(a.runtime)+"</td><td><button type=\"button\" class=\"button\" data-id=\""+Number(a.asset_id)+"\" data-name=\""+esc(a.filename)+"\" onclick=\"roxyImportFeatured(Number(this.dataset.id),this.dataset.name)\">Use as Featured Image</button></td></tr>"}).join("")+"</tbody></table>";}).catch(function(){o.innerHTML="Search failed.";});};function esc(v){return String(v||"").replace(/[&<>\"\x27]/g,function(c){return ({"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\x27":"&#039;"})[c];});}})();</script>';
    }

    public static function render_page(): void {
        if (!roxy_suite_user_can_access_admin()) return;
        $tab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : 'drafts';
        $section = sanitize_key((string) ($_GET['section'] ?? 'publishing'));
        if (in_array($tab, ['meta','ai','video'], true)) { $section = $tab; $tab = 'settings'; }
        if ($tab === 'google') { $section = 'google'; $tab = isset($_GET['edit']) ? 'drafts' : 'settings'; }
        echo '<div class="wrap"><h1>Social Posts</h1><nav class="nav-tab-wrapper">';
        echo '<a class="nav-tab' . ($tab === 'drafts' ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=roxy-social-posts')) . '">Drafts</a>';
        foreach (['calendar' => 'Calendar', 'health' => 'Publishing Health'] as $key => $label) echo '<a class="nav-tab' . ($tab === $key ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=roxy-social-posts&tab=' . $key)) . '">' . esc_html($label) . '</a>';
        echo '<a class="nav-tab' . ($tab === 'hangar' ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=roxy-social-posts&tab=hangar')) . '">Hangar Assets</a>';
        echo '<a class="nav-tab' . ($tab === 'settings' ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=roxy-social-posts&tab=settings')) . '">Settings</a></nav>';
        if ($tab === 'settings') { self::render_settings($section); echo '</div>'; return; }
        if ($tab === 'calendar') { Insights::render_calendar(); echo '</div>'; return; }
        if ($tab === 'health') { Insights::render_health(); echo '</div>'; return; }
        if ($tab === 'hangar') { self::render_hangar_page(false, true); echo '</div>'; return; }
        echo '<style>.roxy-unified-table{min-width:1260px;table-layout:fixed}.roxy-unified-table td{overflow-wrap:anywhere;vertical-align:top}.roxy-unified-table textarea{min-width:0!important}.roxy-destinations label{display:block;margin-bottom:6px}.roxy-google-version{border-top:1px solid #dcdcde;margin-top:12px;padding-top:6px}.roxy-google-version form{display:inline-block;margin:4px 4px 4px 0!important}.roxy-google-version details{margin:8px 0}.roxy-settings-nav{display:flex;gap:16px;flex-wrap:wrap;margin:20px 0}.roxy-orphan-posts{max-width:680px}</style>';
        echo '<p><strong>Google:</strong> ' . (Google::ready() ? 'Publishing enabled' : 'Publishing paused') . ' &middot; ' . esc_html(wp_timezone_string()) . '</p>';
        GoogleAdmin::notice();
        $google_edit = GoogleQueue::get(absint($_GET['google_edit'] ?? $_GET['edit'] ?? 0));
        if ($google_edit && in_array($google_edit['status'], ['draft','approved','failed'], true) && $google_edit['remote_name'] === '') GoogleAdmin::editor($google_edit);
        self::render_drafts();
    }

    private static function render_auto_approve(): void {
        $auto_approve = (bool) get_option('roxy_social_auto_approve', false);
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:16px 0 18px;padding:12px 14px;border:1px solid #c3c4c7;background:#fff;max-width:900px">';
        echo '<input type="hidden" name="action" value="roxy_social_auto_approve">' . wp_nonce_field('roxy_social_auto_approve', '_wpnonce', true, false);
        echo '<label style="display:flex;align-items:center;gap:8px"><input type="checkbox" name="auto_approve" value="1"' . checked($auto_approve, true, false) . '> <strong>Auto-approve new showing drafts</strong></label>';
        echo '<p class="description" style="margin:6px 0 0 24px">When enabled, newly generated showing drafts are approved after their Hangar media is assigned. Manual posts and existing drafts are not changed.</p>';
        echo '<p style="margin:10px 0 0 24px"><button type="submit" class="button">Save auto-approve setting</button></p></form>';
    }

    private static function render_settings(string $section): void {
        echo '<nav class="roxy-settings-nav" style="display:flex;gap:16px;flex-wrap:wrap;margin:20px 0" aria-label="Publisher settings">';
        foreach (['publishing'=>'Publishing', 'meta'=>'Facebook & Instagram', 'google'=>'Google', 'hangar'=>'Hangar', 'ai'=>'AI Content', 'video'=>'Video Tools'] as $key => $label) {
            echo '<a' . ($section === $key ? ' aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=roxy-social-posts&tab=settings&section=' . $key)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        if (!current_user_can('manage_options')) { echo '<p>Connection settings require an administrator.</p>'; return; }
        if ($section === 'meta') self::render_meta_page();
        elseif ($section === 'google') { GoogleAdmin::notice(); echo '<h2>Google</h2><p><strong>' . (Google::ready() ? 'Publishing enabled' : 'Publishing paused') . '</strong> &middot; ' . esc_html((string) Google::option('location_label')) . '</p>'; GoogleAdmin::render_connection(); }
        elseif ($section === 'hangar') self::render_hangar_page(true, false);
        elseif ($section === 'ai') self::render_ai_page();
        elseif ($section === 'video') self::render_video_page();
        else self::render_auto_approve();
    }

    private static function render_drafts(): void {
        self::render_manual_form();
        $rows = Store::all_recent();
        $filter = self::list_filter((string) ($_GET['status'] ?? 'upcoming'));
        if ($filter !== 'all') $rows = array_values(array_filter($rows, static function ($row) use ($filter) { return Unified::matches($row, $filter); }));
        if ($filter === 'posted') $rows = array_reverse($rows);
        echo '<p>Review showing-based drafts here. Only approved posts publish when their scheduled time arrives.</p>';
        if (isset($_GET['removed_live'])) {
            $removed = (string) $_GET['removed_live'] === '1';
            echo '<div class="notice ' . ($removed ? 'notice-success' : 'notice-error') . '"><p>' . ($removed ? 'The recorded live posts were removed.' : 'Removal was not confirmed. Review the draft error and the remote accounts before retrying; unconfirmed IDs have been retained.') . '</p></div>';
        }
        if (isset($_GET['remote_removal_confirmed'])) {
            $confirmed = (string) $_GET['remote_removal_confirmed'] === '1';
            echo '<div class="notice ' . ($confirmed ? 'notice-success' : 'notice-error') . '"><p>' . ($confirmed ? 'The post was marked removed after your confirmation. Recorded provider IDs were retained for audit.' : 'Removal was not confirmed. Reload the row and review the remaining provider IDs.') . '</p></div>';
        }
        if (isset($_GET['story_retry'])) {
            $queued = (string) $_GET['story_retry'] === '1';
            echo '<div class="notice ' . ($queued ? 'notice-success' : 'notice-error') . '"><p>' . ($queued ? 'The Facebook Story-only retry was queued. Existing feed posts will not be repeated.' : 'The Story retry could not be queued. Reload and review the draft state before trying again.') . '</p></div>';
        }
        if (isset($_GET['updated'])) {
            $saved = (string) $_GET['updated'] === '1';
            echo '<div class="notice ' . ($saved ? 'notice-success' : 'notice-error') . '"><p>' . ($saved ? 'Draft saved. Changes require approval again before publishing.' : 'The draft changed or is being published. Your changes were not saved. Reload and review the current draft.') . '</p></div>';
        }
        if (isset($_GET['unified_approved'])) echo '<div class="notice notice-success"><p>Selected platforms approved.</p></div>';
        if (isset($_GET['status_changed']) && (string) $_GET['status_changed'] === '0') echo '<div class="notice notice-error"><p>The draft changed or is being published. Its status was not changed. Reload and review it.</p></div>';
        echo '<p><strong>After publishing:</strong> View, edit, or delete live posts in <a href="https://business.facebook.com/latest/posts/published_posts/?asset_id=297533574006330&amp;ir_qe_exposed=1&amp;business_id=624729991216395" target="_blank" rel="noopener noreferrer">Meta Business Suite</a>.</p>';
        echo '<p><strong>Show:</strong> ';
        foreach (['upcoming' => 'Upcoming', 'draft' => 'Drafts', 'approved' => 'Approved', 'publishing' => 'Publishing', 'posted' => 'Posted', 'needs_review' => 'Needs Review', 'failed' => 'Failed', 'all' => 'All'] as $key => $label) echo '<a class="button' . ($filter === $key ? ' button-primary' : '') . '" style="margin-right:5px" href="' . esc_url(add_query_arg(['page' => 'roxy-social-posts', 'status' => $key], admin_url('admin.php'))) . '">' . esc_html($label) . '</a>';
        echo '</p>';
        if (!$rows) {
            echo '<p>No posts in this view.</p>'; Unified::render_orphans($filter); echo '</div>';
            return;
        }
        echo '<p><button type="button" class="button button-primary roxy-social-save-all">Save All</button> ' . ($filter === 'draft' ? '<button type="button" class="button button-primary roxy-social-approve-all">Approve All</button> ' : '') . '<span class="roxy-social-save-message" role="status" aria-live="polite"></span></p>';
        echo '<div style="overflow-x:auto"><table class="widefat striped roxy-unified-table"><colgroup><col style="width:165px"><col style="width:140px"><col style="width:25%"><col style="width:130px"><col style="width:155px"><col style="width:160px"><col style="width:260px"></colgroup><thead><tr><th>Scheduled</th><th>Campaign</th><th>Shared Post</th><th>Media</th><th>Status</th><th>Actions</th><th>Platforms</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            $removal_review = Publisher::requires_removal_review($row);
            $scheduled = date_create((string) $row['scheduled_for'], wp_timezone());
            $local_value = $scheduled ? $scheduled->format('Y-m-d\\TH:i') : (string) $row['scheduled_for'];
            echo '<tr id="roxy-post-' . (int) $row['id'] . '" data-bulk-approve="' . ($status === 'draft' && Unified::editable($row) ? '1' : '0') . '"><td><input form="roxy-social-draft-' . (int) $row['id'] . '" type="datetime-local" name="scheduled_for" value="' . esc_attr($local_value) . '" style="width:155px"></td>';
            echo '<td>' . esc_html(ucwords(str_replace('-', ' ', (string) $row['campaign_key']))) . '</td>';
            echo '<td><textarea form="roxy-social-draft-' . (int) $row['id'] . '" name="post_text" rows="5" style="width:100%;min-width:320px">' . esc_textarea($row['post_text']) . '</textarea></td>';
            $media_label = $row['media_type'] === 'video' ? 'Video' : 'Poster';
            $row_media_urls = json_decode((string) ($row['media_urls'] ?? ''), true);
            if (!is_array($row_media_urls) || !$row_media_urls) $row_media_urls = !empty($row['media_url']) && $row['media_type'] === 'image' ? [(string) $row['media_url']] : [];
            echo '<td>';
            if ($row['media_type'] === 'video' && $row['media_url']) echo '<a href="' . esc_url($row['media_url']) . '" target="_blank"><span style="display:block;width:72px;height:48px;background:#1d2327;color:#fff;text-align:center;padding-top:24px">Video</span>Video</a>';
            elseif ($row_media_urls) { foreach (array_slice($row_media_urls, 0, 10) as $image_url) echo '<a href="' . esc_url($image_url) . '" target="_blank" style="display:inline-block;margin:0 4px 4px 0"><img src="' . esc_url($image_url) . '" alt="Post image" style="width:60px;height:72px;object-fit:contain;display:block"></a>'; echo '<br><span class="description">' . count($row_media_urls) . ' image(s)</span>'; }
            else echo '&mdash;';
            if ($row['trailer_url']) echo '<br><a href="' . esc_url($row['trailer_url']) . '" target="_blank">Trailer</a>';
            if (!empty($row['hangar_filename'])) echo '<br><strong>Hangar:</strong> ' . esc_html($row['hangar_filename']);
            if ($row['media_type'] === 'video') {
                $dimensions = self::video_dimensions((string) $row['media_url']);
                if ($dimensions && ($dimensions[0] / max(1, $dimensions[1]) < 0.50 || $dimensions[0] / max(1, $dimensions[1]) > 0.65)) echo '<p class="description" style="color:#996800"><strong>Instagram note:</strong> ' . (int) $dimensions[0] . 'x' . (int) $dimensions[1] . ' is not a vertical 9:16 video. Review before approving.</p>';
            }
            if ($status === 'draft') {
                echo '<p style="margin-top:6px"><button type="button" class="button roxy-social-media-button" data-form="roxy-social-draft-' . (int) $row['id'] . '">Choose new media</button></p>';
                if ($row['media_url']) echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:6px"><input type="hidden" name="action" value="roxy_social_remove_media"><input type="hidden" name="id" value="' . (int) $row['id'] . '">' . wp_nonce_field('roxy_social_remove_media_' . (int) $row['id'], '_wpnonce', true, false) . '<button class="button" type="submit" onclick="return confirm(\'Remove the selected media from this draft?\')">Remove media</button></form>';
            }
            $facebook_state = !empty($row['facebook_post_id']) ? 'Posted' : (($status === 'publishing') ? 'Publishing' : (($status === 'approved') ? 'Scheduled' : (($status === 'failed' && strpos((string) $row['last_error'], 'Facebook:') !== false) ? 'Failed' : 'Not posted')));
            $story_data = json_decode((string) ($row['facebook_story_state'] ?? ''), true);
            if ($row['media_type'] === 'video' && (string) ($row['platform'] ?? 'both') !== 'instagram') {
                $story_count = is_array($story_data) && is_array($story_data['ids'] ?? null) ? count(array_filter($story_data['ids'])) : 0;
                $story_expected = is_array($story_data) ? (int) ($story_data['expected'] ?? 0) : 0;
                $facebook_story_state = $story_expected > 0 && $story_count >= $story_expected ? 'Posted (' . $story_count . ' segments)' : (($story_count > 0) ? 'Partial (' . $story_count . '/' . max(1, $story_expected) . ')' : (empty($row['publish_facebook_story']) ? 'Not selected' : (($status === 'publishing') ? 'Publishing' : (($status === 'approved') ? 'Scheduled' : (($status === 'failed' || $status === 'needs_review') && !empty($row['last_error']) ? 'Review' : 'Not posted')))));
            } else $facebook_story_state = '';
            $instagram_state = !empty($row['instagram_media_id']) ? 'Posted' : (($status === 'publishing') ? 'Publishing' : (($status === 'approved') ? 'Scheduled' : (($status === 'failed' && Publisher::instagram_is_processing((string) $row['last_error'])) ? 'Processing' : (($status === 'failed' && strpos((string) $row['last_error'], 'Instagram:') !== false) ? 'Failed' : 'Not posted'))));
            if ($removal_review) { $facebook_state = 'Review'; if ($facebook_story_state !== '') $facebook_story_state = 'Review'; $instagram_state = 'Review'; }
            if (!in_array($row['platform'] ?? 'both', ['facebook','both'], true)) $facebook_state = 'Not selected';
            if (!in_array($row['platform'] ?? 'both', ['instagram','both'], true)) $instagram_state = 'Not selected';
            echo '</td><td><strong>' . esc_html($removal_review ? 'Needs Review' : ucwords(str_replace('_', ' ', $status))) . '</strong><br><span class="description">Facebook: ' . esc_html($facebook_state) . ($facebook_story_state !== '' ? '<br>Facebook Story: ' . esc_html($facebook_story_state) : '') . '<br>Instagram: ' . esc_html($instagram_state) . '</span>'; Unified::render_status($row); echo '</td><td><form id="roxy-social-draft-' . (int) $row['id'] . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_update_draft"><input type="hidden" name="return_status" value="' . esc_attr($filter) . '"><input type="hidden" name="id" value="' . (int) $row['id'] . '"><input type="hidden" name="media_url" value="' . esc_attr((string) $row['media_url']) . '"><input type="hidden" name="media_urls" value="' . esc_attr((string) ($row['media_urls'] ?? '[]')) . '"><input type="hidden" name="media_type" value="' . esc_attr((string) $row['media_type']) . '"><input type="hidden" name="media_changed" value="0"><input type="hidden" name="draft_revision" value="' . esc_attr(Store::draft_revision($row)) . '">' . wp_nonce_field('roxy_social_update_draft_' . (int) $row['id'], '_wpnonce', true, false) . '<button class="button" type="submit" hidden style="display:none!important"' . ((!in_array($status, ['draft', 'approved', 'needs_review', 'failed'], true) || $removal_review || !empty($row['facebook_post_id']) || !empty($row['instagram_media_id']) || !empty($row['instagram_container_id'])) ? ' disabled' : '') . '>Save</button></form>';
            Unified::render_actions($row);
            if ($row['media_type'] === 'video' && (string) ($row['platform'] ?? 'both') !== 'instagram') echo '<p><label><input form="roxy-social-draft-' . (int) $row['id'] . '" type="checkbox" name="publish_facebook_story" value="1"' . checked(!empty($row['publish_facebook_story']), true, false) . ((!in_array($status, ['draft', 'approved', 'needs_review', 'failed'], true) || $removal_review || !empty($row['facebook_post_id']) || !empty($row['instagram_media_id']) || !empty($row['instagram_container_id'])) ? ' disabled' : '') . '> Also publish as a separate Facebook Story video</label></p><p class="description">Direct video Story publishing is separate from the regular Facebook video post.</p>';
            $has_story_ids = is_array($story_data) && (!empty($story_data['ids']) || !empty($story_data['pending_id']));
            $has_published_ids = !empty($row['facebook_post_id']) || !empty($row['instagram_media_id']) || $has_story_ids;
            if ($status === 'needs_review' && ($row['ai_status'] ?? '') === 'pending' && !$has_published_ids && empty($row['instagram_container_id'])) {
                $retry_url = wp_nonce_url(add_query_arg(['action' => 'roxy_social_retry_ai', 'id' => (int) $row['id'], 'draft_revision' => Store::draft_revision($row)], admin_url('admin-post.php')), 'roxy_social_retry_ai_' . (int) $row['id']);
                echo '<a class="button" href="' . esc_url($retry_url) . '">Retry AI</a> ';
            }
            if (!Unified::editable($row) && in_array($status, ['draft', 'needs_review', 'failed'], true) && !$removal_review && !($status === 'failed' && $has_published_ids)) self::action_link((int) $row['id'], 'approved', $status === 'needs_review' ? 'Approve after remote review' : 'Approve', $status === 'needs_review', Store::draft_revision($row));
            if ($status === 'approved' && !$removal_review && !Unified::editable($row)) self::action_link((int) $row['id'], 'draft', 'Un-approve Meta', false, Store::draft_revision($row));
            if ($status === 'approved' && !$removal_review) {
                $publish_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_publish_now&id=' . (int) $row['id']), 'roxy_social_publish_now_' . (int) $row['id']);
                echo ' <a class="button button-primary" href="' . esc_url($publish_url) . '" onclick="return confirm(\'Post to the selected Facebook / Instagram accounts now? Google keeps its own schedule.\')">Post to Meta now</a>';
            }
            if ($status === 'failed' && !$removal_review && $has_published_ids && (empty($row['facebook_post_id']) || empty($row['instagram_media_id']))) {
                $publish_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_publish_now&id=' . (int) $row['id']), 'roxy_social_publish_now_' . (int) $row['id']);
                echo ' <a class="button button-primary" href="' . esc_url($publish_url) . '" onclick="return confirm(\'Retry publishing the missing social account?\')">Retry publish</a>';
            }
            $story_retry_platform = (string) ($row['platform'] ?? 'both');
            $story_retry_state = json_decode((string) ($row['facebook_story_state'] ?? ''), true);
            $story_retry_safe = !$removal_review && $status === 'failed' && !empty($row['publish_facebook_story'])
                && (string) ($row['media_type'] ?? '') === 'video'
                && is_array($story_retry_state) && empty($story_retry_state['pending_id'])
                && in_array($story_retry_platform, ['facebook', 'instagram', 'both'], true)
                && str_starts_with((string) ($row['last_error'] ?? ''), 'Facebook Story: ')
                && ($story_retry_platform === 'instagram' || !empty($row['facebook_post_id']))
                && ($story_retry_platform === 'facebook' || !empty($row['instagram_media_id']))
                && empty($row['instagram_container_id']);
            if ($story_retry_safe) {
                $story_retry_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_retry_facebook_story&id=' . (int) $row['id']), 'roxy_social_retry_facebook_story_' . (int) $row['id']);
                echo ' <a class="button button-primary" href="' . esc_url($story_retry_url) . '" onclick="return confirm(\'Retry only the unfinished Facebook Story? The normal Facebook and Instagram posts will not be repeated.\')">Retry Facebook Story</a>';
            }
            if ($removal_review || (in_array($status, ['failed', 'needs_review'], true) && $has_published_ids)) {
                if (Publisher::requires_removal_review($row)) {
                    echo '<p class="description">Meta did not return a conclusive removal result. Check every remaining recorded item in Meta Business Suite, remove any that are still live, then confirm below. No retry will be sent from this screen.</p>';
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_confirm_remote_removal"><input type="hidden" name="id" value="' . (int) $row['id'] . '">';
                    wp_nonce_field('roxy_social_confirm_remote_removal_' . (int) $row['id']);
                    echo '<button type="submit" class="button" onclick="return confirm(\'Have you checked every remaining Facebook, Story, and Instagram item and confirmed none are still live?\')">Confirm all remaining posts are gone</button></form>';
                } else {
                    $remove_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_remove_published&id=' . (int) $row['id']), 'roxy_social_remove_published_' . (int) $row['id']);
                    echo '<a class="button" style="margin-top:6px" href="' . esc_url($remove_url) . '" onclick="return confirm(\'Remove this post from Facebook and Instagram?\')">Retry remove</a>';
                    $delete_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_delete_draft&id=' . (int) $row['id']), 'roxy_social_delete_draft_' . (int) $row['id']);
                    echo ' <a class="button" href="' . esc_url($delete_url) . '" onclick="return confirm(\'Delete this local draft? Any remaining social post must be removed in Meta Business Suite.\')">Delete</a>';
                }
            } elseif ($status === 'posted' && !$removal_review) {
                $remove_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_remove_published&id=' . (int) $row['id']), 'roxy_social_remove_published_' . (int) $row['id']);
                echo '<a class="button" href="' . esc_url($remove_url) . '" onclick="return confirm(\'Remove the recorded live posts?\')">Remove live post</a>';
                $delete_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_delete_draft&id=' . (int) $row['id']), 'roxy_social_delete_draft_' . (int) $row['id']);
                echo ' <a class="button" href="' . esc_url($delete_url) . '" onclick="return confirm(\'Delete this local draft? The live Facebook and Instagram posts will remain in Meta Business Suite.\')">Delete</a>';
            } elseif (!in_array($status, ['publishing', 'posted', 'removed'], true)) {
                $delete_url = wp_nonce_url(admin_url('admin-post.php?action=roxy_social_delete_draft&id=' . (int) $row['id']), 'roxy_social_delete_draft_' . (int) $row['id']);
                echo ' <a class="button" href="' . esc_url($delete_url) . '" onclick="return confirm(\'Delete this unposted draft and its temporary media?\')">Delete</a>';
            }
            if (!empty($row['last_error'])) echo '<p class="description" style="color:#b32d2e">' . esc_html($row['last_error']) . '</p>';
            $schedule_warning = Campaigns::caption_schedule_warning($row);
            if ($schedule_warning !== '') echo '<p class="description" style="color:#996800"><strong>Schedule check:</strong> ' . esc_html($schedule_warning) . '</p>';
            echo '</td><td>'; Unified::render_destinations($row); echo '</td></tr>';
        }
        echo '</tbody></table></div><p><button type="button" class="button button-primary roxy-social-save-all">Save All</button> <span class="roxy-social-save-message" role="status" aria-live="polite"></span></p>'; Unified::render_orphans($filter); echo '</div>';
        echo '<script src="' . esc_url(content_url('plugins/roxy-suite/includes/modules/social-publisher/assets/draft-bulk-editor.js?ver=' . filemtime(dirname(__DIR__) . '/assets/draft-bulk-editor.js'))) . '"></script>';
        $picker_version=(string) filemtime(dirname(__DIR__) . '/assets/draft-media-picker.js');
        echo '<script>window.roxySocialPicker=' . wp_json_encode(['ajaxurl' => admin_url('admin-ajax.php'), 'searchNonce' => wp_create_nonce('roxy_social_hangar_search'), 'assignNonce' => wp_create_nonce('roxy_social_hangar_assign')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script><script src="' . esc_url(content_url('plugins/roxy-suite/includes/modules/social-publisher/assets/draft-media-picker.js?ver=' . $picker_version)) . '"></script>';
    }

    private static function video_dimensions(string $url): ?array {
        $attachment_id = $url !== '' ? attachment_url_to_postid($url) : 0;
        if (!$attachment_id) return null;
        $metadata = wp_get_attachment_metadata($attachment_id);
        $width = (int) ($metadata['width'] ?? 0);
        $height = (int) ($metadata['height'] ?? 0);
        return $width > 0 && $height > 0 ? [$width, $height] : null;
    }

    public static function update_draft(): void {
        if (!empty($_POST['unified'])) { Unified::handle(); return; }
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        check_admin_referer('roxy_social_update_draft_' . $id);
        $current = $id > 0 ? Store::find($id) : null;
        $removal_review = is_array($current) && Publisher::requires_removal_review($current);
        $text = sanitize_textarea_field(wp_unslash((string) ($_POST['post_text'] ?? '')));
        $scheduled = sanitize_text_field(wp_unslash((string) ($_POST['scheduled_for'] ?? '')));
        $parsed = date_create($scheduled, wp_timezone());
        $media_url = isset($_POST['media_url']) ? esc_url_raw((string) $_POST['media_url']) : null;
        $media_type = isset($_POST['media_type']) ? sanitize_key((string) $_POST['media_type']) : null;
        $media_changed = isset($_POST['media_changed']) && (string) $_POST['media_changed'] === '1';
        $media_urls = $media_changed ? Store::sanitize_media_urls((array) json_decode(wp_unslash((string) ($_POST['media_urls'] ?? '[]')), true)) : null;
        if (!$media_changed) $media_url = null;
        $publish_facebook_story = isset($_POST['publish_facebook_story']) && (string) $_POST['publish_facebook_story'] === '1';
        $saved = !$removal_review && $id > 0 && $text !== '' && $parsed && Store::update_draft($id, $text, $parsed->format('Y-m-d H:i:s'), $media_url, $media_type, (string) ($_POST['draft_revision'] ?? ''), $media_urls, $publish_facebook_story);
        if (wp_doing_ajax()) {
            if (!$saved) wp_send_json_error(['message' => 'This post changed or could not be saved. Your edits are still on this page.'], 409);
            wp_send_json_success(['revision' => Store::draft_revision(Store::find($id))]);
        }
        wp_safe_redirect(self::drafts_url(['updated' => ($saved ? '1' : '0')]));
        exit;
    }

    private static function list_filter(string $filter): string {
        $filter = sanitize_key($filter);
        return in_array($filter, ['upcoming', 'draft', 'approved', 'publishing', 'posted', 'needs_review', 'failed', 'all'], true) ? $filter : 'draft';
    }

    public static function retry_ai(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = (int) ($_GET['id'] ?? 0);
        check_admin_referer('roxy_social_retry_ai_' . $id);
        $row = Store::find($id);
        if ($row && AI::enabled() && hash_equals(Store::draft_revision($row), (string) ($_GET['draft_revision'] ?? ''))) {
            $args = [$id, (string) $row['campaign_key']];
            if (Store::retry_ai_snapshot($row)) {
                if (!wp_next_scheduled('roxy_social_generate_ai_text', $args) && !wp_schedule_single_event(time() + 1, 'roxy_social_generate_ai_text', $args)) {
                    Store::review_snapshot(Store::find($id), 'AI retry could not be queued. Please try again.');
                }
            }
        }
        wp_safe_redirect(self::drafts_url());
        exit;
    }

    private static function drafts_url(array $args = []): string {
        $filter = (string) ($_REQUEST['return_status'] ?? '');
        if ($filter === '') {
            $query = [];
            parse_str((string) wp_parse_url(wp_get_referer() ?: '', PHP_URL_QUERY), $query);
            if (($query['page'] ?? '') === 'roxy-social-posts') $filter = (string) ($query['status'] ?? 'draft');
        }
        return add_query_arg(array_merge(['page' => 'roxy-social-posts', 'status' => self::list_filter($filter)], $args), admin_url('admin.php'));
    }

    public static function create_manual(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        check_admin_referer('roxy_social_create_manual');
        $text = sanitize_textarea_field((string) ($_POST['post_text'] ?? ''));
        $scheduled = date_create(sanitize_text_field((string) ($_POST['scheduled_for'] ?? '')), wp_timezone());
        $media_urls = Store::sanitize_media_urls((array) json_decode(wp_unslash((string) ($_POST['media_urls'] ?? '[]')), true));
        $media_url = $media_urls[0] ?? esc_url_raw((string) ($_POST['media_url'] ?? ''));
        $media_type = count($media_urls) > 1 ? 'image' : self::media_type_from_url($media_url);
        $platform = isset($_POST['destinations_present']) ? Unified::platform(isset($_POST['send_facebook']), isset($_POST['send_instagram'])) : sanitize_key((string) ($_POST['platform'] ?? 'both'));
        if ($text === '' || !$scheduled || ($platform === 'none' && empty($_POST['send_google']))) wp_safe_redirect(self::drafts_url(['manual_error' => 'missing']));
        else {
            $created = Store::create_manual(['post_text' => $text, 'scheduled_for' => $scheduled->format('Y-m-d H:i:s'), 'platform' => $platform, 'media_url' => $media_url, 'media_urls' => $media_urls, 'media_type' => $media_type, 'publish_facebook_story' => isset($_POST['publish_facebook_story'])]);
            if ($created && isset($_POST['destinations_present']) && empty($_POST['send_google'])) {
                $google = Unified::google_for($created);
                if ($google) GoogleQueue::action((int) $google['id'], (int) $google['revision'], 'cancel');
            }
            wp_safe_redirect(self::drafts_url($created > 0 ? ['manual_created' => '1'] : ['manual_error' => 'media']));
        }
        exit;
    }

    private static function render_manual_form(): void {
        $default_time = wp_date('Y-m-d\\TH:i', current_time('timestamp') + 600, wp_timezone());
        if (isset($_GET['manual_created'])) echo '<div class="notice notice-success is-dismissible"><p>Manual post draft created. Review it below, then approve it when ready.</p></div>';
        if (isset($_GET['manual_error'])) echo '<div class="notice notice-error is-dismissible"><p>' . esc_html(sanitize_key((string) $_GET['manual_error']) === 'media' ? 'The selected media is no longer available or could not be safely saved. Choose it again and retry.' : 'Enter post text and a valid scheduled time.') . '</p></div>';
        echo '<details style="margin:16px 0 22px;max-width:900px"><summary class="button button-primary">Create Manual Post</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:14px;padding:14px;border:1px solid #c3c4c7;background:#fff">';
        echo '<input type="hidden" name="action" value="roxy_social_create_manual">' . wp_nonce_field('roxy_social_create_manual', '_wpnonce', true, false);
        echo '<p><label><strong>Post text</strong><br><textarea name="post_text" rows="5" style="width:100%;max-width:760px" required placeholder="Write the post caption..."></textarea></label></p>';
        echo '<p><label><strong>Scheduled for</strong><br><input type="datetime-local" name="scheduled_for" value="' . esc_attr($default_time) . '" required></label></p><input type="hidden" name="destinations_present" value="1"><fieldset><legend><strong>Platforms</strong></legend><label><input type="checkbox" name="send_facebook" value="1" checked> Facebook</label> <label><input type="checkbox" name="send_instagram" value="1" checked> Instagram</label> <label><input type="checkbox" name="send_google" value="1" checked> Google</label></fieldset>';
        echo '<p><label><strong>Media URL</strong><br><input id="roxy-manual-media-url" type="url" name="media_url" style="width:100%;max-width:760px" placeholder="Optional for Facebook-only text posts or video"></label></p><input type="hidden" id="roxy-manual-media-urls" name="media_urls" value="[]"><p><strong>Images</strong><br><span id="roxy-manual-media-list" class="description">No images selected.</span><br><button type="button" class="button" id="roxy-manual-media-button">Choose images from Media Library</button></p>';
        echo '<p><label><input type="checkbox" name="publish_facebook_story" value="1" checked> Also publish video as a separate Facebook Story</label><br><span class="description">Enabled by default for video. This publishes a separate video Story alongside the regular Facebook post.</span></p><p class="description">Choose up to 10 images. Multiple images publish as an album on Facebook and a carousel on Instagram. Manual posts use the same approval and scheduling process as showing posts. Instagram posts require media.</p><p><button type="submit" class="button button-primary">Save Manual Draft</button></p></form></details>';
        echo '<script>(function(){var b=document.getElementById("roxy-manual-media-button"),v=document.getElementById("roxy-manual-media-urls"),u=document.getElementById("roxy-manual-media-url"),list=document.getElementById("roxy-manual-media-list"),tries=0;function bind(){if(!b||!v||!u)return;if(!window.wp||!wp.media){if(tries++<100)window.setTimeout(bind,100);return;}function show(items){var images=items.filter(function(a){return /\\.(jpe?g|png|webp)(?:[?#]|$)/i.test(a.url||"")}),limited=images.slice(0,10);v.value=JSON.stringify(limited.map(function(a){return a.url||""}));if(limited.length){u.value=limited[0].url||"";list.textContent=limited.length+" image(s) selected"+(images.length>10?" (only the first 10 will be used)":"")+": "+limited.map(function(a){return a.filename||a.url.split("/").pop()}).join(", ");}else list.textContent="No images selected. Use Media URL for video.";}u.addEventListener("input",function(){if(v.value!=="[]"){v.value="[]";list.textContent="No library images selected. Media URL will be used.";}});b.onclick=function(){var frame=wp.media({title:"Choose post images",button:{text:"Use selected images"},multiple:true,library:{type:"image"}});frame.on("select",function(){show(frame.state().get("selection").toJSON());});frame.open();};}bind();})();</script>';
    }

    private static function media_type_from_url(string $url): string {
        return preg_match('/\.(mp4|mov|m4v|webm|avi|mkv)(?:[?#]|$)/i', $url) ? 'video' : 'image';
    }

    public static function remove_media(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        check_admin_referer('roxy_social_remove_media_' . $id);
        $temporary_id = $id > 0 ? Store::clear_media($id) : null;
        if ($temporary_id) wp_delete_attachment($temporary_id, true);
        wp_safe_redirect(self::drafts_url(['removed_media' => '1']));
        exit;
    }

    public static function delete_draft(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        check_admin_referer('roxy_social_delete_draft_' . $id);
        try { if ($id > 0) Unified::delete_local($id); }
        catch (\Throwable $error) { wp_die(esc_html($error->getMessage())); }
        wp_safe_redirect(self::drafts_url(['deleted_draft' => '1']));
        exit;
    }

    public static function publish_now(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        check_admin_referer('roxy_social_publish_now_' . $id);
        \RoxySocial\Publisher::queue_publish_now($id);
        wp_safe_redirect(self::drafts_url(['published_now' => '1']));
        exit;
    }

    public static function retry_facebook_story(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        check_admin_referer('roxy_social_retry_facebook_story_' . $id);
        $queued = Publisher::queue_facebook_story_retry($id);
        wp_safe_redirect(self::drafts_url(['story_retry' => ($queued ? '1' : '0')]));
        exit;
    }

    public static function remove_published(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        check_admin_referer('roxy_social_remove_published_' . $id);
        $removed = Publisher::remove_published($id);
        wp_safe_redirect(self::drafts_url(['removed_live' => ($removed ? '1' : '0')]));
        exit;
    }

    public static function confirm_remote_removal(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') wp_die('A confirmation form is required.');
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer('roxy_social_confirm_remote_removal_' . $id);
        $confirmed = Publisher::confirm_remote_removal($id);
        wp_safe_redirect(self::drafts_url(['remote_removal_confirmed' => ($confirmed ? '1' : '0')]));
        exit;
    }

    private static function render_hangar_page(bool $connection = true, bool $assets = true): void {
        if ($connection) {
        echo '<h2>Hangar Connection</h2><p>Connect your Hangar account to search approved campaign assets. Credentials are encrypted before storage.</p>';
        if ((string)get_option('roxy_social_hangar_pass','')!=='' && !Hangar::has_credentials()) echo '<div class="notice notice-error"><p>The saved Hangar credentials could not be read. Re-enter the connection details. The saved password has not been erased.</p></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:560px">';
        echo '<input type="hidden" name="action" value="roxy_social_hangar_settings">';
        wp_nonce_field('roxy_social_hangar_settings');
        echo '<table class="form-table"><tr><th><label for="roxy-hangar-user">Username</label></th><td><input class="regular-text" id="roxy-hangar-user" name="hangar_user" type="text" value="' . esc_attr((string) get_option('roxy_social_hangar_user', '')) . '"></td></tr>';
        echo '<tr><th><label for="roxy-hangar-pass">Password</label></th><td><input class="regular-text" id="roxy-hangar-pass" name="hangar_pass" type="password" value="" autocomplete="new-password"><p class="description">Leave blank to keep the saved password.</p></td></tr></table>';
        submit_button('Save Hangar Connection'); echo '</form>';
        }
        if (!$assets) return;
        $drafts = Store::all_recent();
        echo '<hr><h2>Search Assets</h2><p><label for="roxy-hangar-target"><strong>Assign to draft</strong></label> <select id="roxy-hangar-target"><option value="0">Choose a draft</option>';
        foreach ($drafts as $draft) { $scheduled = date_create((string) $draft['scheduled_for'], wp_timezone()); $label = ($scheduled ? wp_date('M j', $scheduled->getTimestamp(), wp_timezone()) : (string) $draft['scheduled_for']) . ' — ' . $draft['campaign_key']; if (!empty($draft['hangar_asset_id'])) $label .= ' [Hangar assigned]'; echo '<option value="' . (int) $draft['id'] . '" data-revision="' . esc_attr(Store::draft_revision($draft)) . '">' . esc_html($label) . '</option>'; }
        echo '</select> <label for="roxy-hangar-type"><strong>Type</strong></label> <select id="roxy-hangar-type"><option value="">All types</option><option>Social Media Graphic</option><option>Social Media Video</option><option>Digital Lobby Poster</option><option>Production Still</option><option>Web Banners - Static</option></select></p><p><input id="roxy-hangar-search" type="search" class="regular-text" placeholder="Movie title"><button type="button" class="button button-primary" id="roxy-hangar-search-button">Search</button></p><p class="description">Click a column heading to sort. Click it again to reverse the order. Type filters the results already loaded.</p><div id="roxy-hangar-results"></div>';
        echo '<script>(function(){var b=document.getElementById("roxy-hangar-search-button"),q=document.getElementById("roxy-hangar-search"),o=document.getElementById("roxy-hangar-results"),t=document.getElementById("roxy-hangar-target"),typeFilter=document.getElementById("roxy-hangar-type");if(!b)return;var sortKey="",sortDir=1;function esc(v){return String(v||"").replace(/[&<>"\x27]/g,function(c){return ({"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\x27":"&#039;"})[c];});}function renderRows(){var table=o.querySelector("table"),body=table&&table.querySelector("tbody");if(!body)return;var rows=Array.from(body.querySelectorAll("tr"));rows.forEach(function(row){row.style.display=!typeFilter.value||row.dataset.type===typeFilter.value?"":"none";});rows.sort(function(a,b){var av=a.dataset[sortKey]||"",bv=b.dataset[sortKey]||"";if(sortKey==="date"){av=Date.parse(av)||0;bv=Date.parse(bv)||0;}else{av=av.toLowerCase();bv=bv.toLowerCase();}return av<bv?-1*sortDir:av>bv?1*sortDir:0;});rows.forEach(function(row){body.appendChild(row);});}window.roxyAssignHangar=function(id,name,button){if(!t||!t.value){alert("Choose a draft first.");return;}button.disabled=true;button.textContent="Downloading...";var d=new URLSearchParams({action:"roxy_social_hangar_assign",nonce:"' . esc_js(wp_create_nonce('roxy_social_hangar_assign')) . '",post_id:t.value,asset_id:id,filename:name});fetch(ajaxurl,{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:d}).then(function(r){return r.json()}).then(function(r){button.textContent=r.success?"Assigned":"Try again";if(!r.success)button.disabled=false;}).catch(function(){button.textContent="Try again";button.disabled=false;});};b.onclick=function(){o.innerHTML="Searching...";var d=new URLSearchParams({action:"roxy_social_hangar_search",nonce:"' . esc_js(wp_create_nonce('roxy_social_hangar_search')) . '",term:q.value});fetch(ajaxurl,{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:d}).then(function(r){return r.json()}).then(function(r){if(!r.success){o.innerHTML="<p>Search failed. Check the Hangar connection.</p>";return;}try{localStorage.setItem("roxy_social_hangar_results",JSON.stringify({version:2,term:q.value,assets:r.data}));}catch(e){}if(!r.data.length){o.innerHTML="<p>No assets found.</p>";return;}o.innerHTML="<table class=\"widefat striped\"><thead><tr><th><button type=\"button\" class=\"button-link\" data-sort=\"name\">Asset</button></th><th><button type=\"button\" class=\"button-link\" data-sort=\"type\">Type</button></th><th><button type=\"button\" class=\"button-link\" data-sort=\"date\">Date</button></th><th>Details</th><th>Action</th></tr></thead><tbody>"+r.data.map(function(a){var thumb=ajaxurl+"?action=roxy_social_hangar_thumbnail&nonce=' . esc_js(wp_create_nonce('roxy_social_hangar_thumbnail')) . '&asset_id="+Number(a.asset_id);return "<tr data-name=\""+esc(a.asset_name||a.filename)+"\" data-type=\""+esc(a.asset_category||a.file_type)+"\" data-date=\""+esc(a.start_date)+"\"><td><img src=\""+thumb+"\" alt=\"\" style=\"width:72px;height:96px;object-fit:contain;background:#f0f0f1;vertical-align:middle;margin-right:8px\"><strong>"+esc(a.asset_name)+"</strong><br>"+esc(a.filename)+"</td><td>"+esc(a.asset_category||a.file_type)+"</td><td>"+esc(a.start_date)+"</td><td>"+esc(a.runtime)+"<br>"+esc(a.description)+"</td><td><button type=\"button\" class=\"button\" data-id=\""+Number(a.asset_id)+"\" data-name=\""+esc(a.filename)+"\" onclick=\"roxyAssignHangar(Number(this.dataset.id),this.dataset.name,this)\">Use for Draft</button></td></tr>"}).join("")+"</tbody></table>";o.querySelectorAll("[data-sort]").forEach(function(button){button.onclick=function(){if(sortKey===button.dataset.sort)sortDir*=-1;else{sortKey=button.dataset.sort;sortDir=1;}renderRows();};});renderRows();}).catch(function(){o.innerHTML="<p>Search failed.</p>";});};if(typeFilter)typeFilter.onchange=renderRows;if(q)q.onkeydown=function(event){if(event.key==="Enter"){event.preventDefault();b.click();}};function esc(v){return String(v||"").replace(/[&<>\"\x27]/g,function(c){return ({"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\x27":"&#039;"})[c];});}})();</script>';
        echo '<script>(function(){var target=document.getElementById("roxy-hangar-target");window.roxyAssignHangar=function(id,name,button){if(!target||!target.value){alert("Choose a draft first.");return;}var selected=target.options[target.selectedIndex],prior=button.parentNode.querySelector("[data-hangar-error]");if(prior)prior.remove();button.disabled=true;button.textContent="Downloading...";var data=new URLSearchParams({action:"roxy_social_hangar_assign",nonce:"' . esc_js(wp_create_nonce('roxy_social_hangar_assign')) . '",post_id:target.value,draft_revision:selected.dataset.revision||"",asset_id:id,filename:name});fetch(ajaxurl,{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:data}).then(function(response){return response.json();}).then(function(result){if(result.success){selected.dataset.revision=result.data.draft_revision;button.textContent="Assigned";return;}button.disabled=false;button.textContent="Try again";var message=result.data&&result.data.message?result.data.message:(typeof result.data==="string"?result.data:"The media import failed. Retry, or check the site error log.");var error=document.createElement("p");error.dataset.hangarError="1";error.setAttribute("role","alert");error.style.color="#b32d2e";error.textContent=message;button.parentNode.appendChild(error);}).catch(function(){button.disabled=false;button.textContent="Try again";var error=document.createElement("p");error.dataset.hangarError="1";error.setAttribute("role","alert");error.style.color="#b32d2e";error.textContent="Could not reach the site while importing. Check your connection and retry.";button.parentNode.appendChild(error);});};})();</script>';
        $assigned_assets = [];
        foreach ($drafts as $draft) if (!empty($draft['hangar_asset_id'])) $assigned_assets[] = (int) $draft['hangar_asset_id'];
        echo '<script>(function(){var assigned=' . wp_json_encode(array_values(array_unique($assigned_assets))) . ';var root=document.getElementById("roxy-hangar-results");if(!root)return;var update=function(){root.querySelectorAll("button[data-id]").forEach(function(button){if(assigned.indexOf(Number(button.dataset.id))!==-1){button.disabled=true;button.textContent="Assigned";}});};update();setInterval(update,1000);})();</script>';
    }

    private static function render_ai_page(): void {
        $enabled = (bool) get_option('roxy_social_ai_enabled', false);
        $endpoint = AI::endpoint();
        $model = AI::model();
        $style = AI::style_prompt();
        $examples = AI::style_examples();
        echo '<h2>AI Post Content</h2><p>Use your own Ollama service to create richer captions for new showing drafts. Local Ollama calls are free; the computer or server hosting Ollama must be reachable from this WordPress site.</p>';
        if (isset($_GET['saved'])) echo '<div class="notice notice-success"><p>AI content settings saved.</p></div>';
        if (isset($_GET['tested'])) { $status = get_transient('roxy_social_ai_test_status'); echo '<div class="notice ' . (strpos((string) $status, 'Connected') === 0 ? 'notice-success' : 'notice-error') . '"><p>' . esc_html((string) $status) . '</p></div>'; }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_ai_settings">' . wp_nonce_field('roxy_social_ai_settings', '_wpnonce', true, false) . '<table class="form-table">';
        echo '<tr><th><label for="roxy-ai-enabled">Enable AI captions</label></th><td><label><input id="roxy-ai-enabled" type="checkbox" name="ai_enabled" value="1"' . checked($enabled, true, false) . '> Generate caption drafts automatically for new showing campaigns</label></td></tr>';
        echo '<tr><th><label for="roxy-ai-endpoint">Ollama endpoint</label></th><td><input class="regular-text" id="roxy-ai-endpoint" name="ai_endpoint" value="' . esc_attr($endpoint) . '"><p class="description">Use a reachable address, such as a secured home-server URL. <code>127.0.0.1</code> works only when Ollama is on the same server as WordPress.</p></td></tr>';
        echo '<tr><th><label for="roxy-ai-model">Model</label></th><td><input class="regular-text" id="roxy-ai-model" name="ai_model" value="' . esc_attr($model) . '"><p class="description">The model name installed in Ollama, for example <code>llama3.2:latest</code>.</p></td></tr>';
        echo '<tr><th><label for="roxy-ai-style">Writing style</label></th><td><textarea class="large-text" rows="4" id="roxy-ai-style" name="ai_style">' . esc_textarea($style) . '</textarea><p class="description">Describe the Roxy voice and any boundaries you want the captions to follow.</p></td></tr></table>';
        echo '<table class="form-table"><tr><th><label for="roxy-ai-examples">Style examples and patterns</label></th><td><textarea class="large-text" rows="10" id="roxy-ai-examples" name="ai_examples">' . esc_textarea(trim($examples)) . '</textarea><p class="description">These examples guide the tone and structure of every caption. Schedule accuracy and the ticket footer remain enforced by the application.</p></td></tr></table>';
        echo '<h3>Film References</h3><input type="hidden" name="film_references_present" value="1"><div style="overflow-x:auto"><table class="widefat striped"><colgroup><col style="width:16%"><col style="width:90px"><col style="width:14%"><col style="width:40%"><col style="width:20%"></colgroup><thead><tr><th>Film</th><th>Release Year</th><th>Genre</th><th>Synopsis</th><th>Source</th></tr></thead><tbody>';
        $references = array_values((array) get_option('roxy_social_film_references', []));
        $references[] = ['title' => '', 'release_year' => '', 'genre' => '', 'synopsis' => '', 'source_url' => ''];
        foreach ($references as $index => $reference) {
            if (!is_array($reference)) continue;
            echo '<tr>';
            foreach (['title', 'release_year', 'genre', 'synopsis', 'source_url'] as $field) {
                $name = 'film_references[' . $index . '][' . $field . ']';
                $label = ($reference['title'] ?? '') . ' ' . str_replace('_', ' ', $field);
                echo '<td>';
                if ($field === 'synopsis') echo '<textarea rows="5" style="width:100%;min-width:260px" name="' . esc_attr($name) . '" aria-label="' . esc_attr($label) . '">' . esc_textarea((string) ($reference[$field] ?? '')) . '</textarea>';
                else echo '<input type="' . ($field === 'release_year' ? 'number' : ($field === 'source_url' ? 'url' : 'text')) . '" style="width:100%;min-width:' . ($field === 'release_year' ? '80' : '140') . 'px" name="' . esc_attr($name) . '" aria-label="' . esc_attr($label) . '" value="' . esc_attr((string) ($reference[$field] ?? '')) . '">';
                echo '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        submit_button('Save AI Settings');
        echo '</form><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:12px"><input type="hidden" name="action" value="roxy_social_ai_test">' . wp_nonce_field('roxy_social_ai_test', '_wpnonce', true, false) . '<button type="submit" class="button">Test Ollama connection</button></form>';
    }

    private static function render_video_page(): void {
        $path = (string) get_option('roxy_social_ffmpeg_path', '');
        $ready = FacebookStories::tools_available();
        echo '<h2>Video Tools</h2><p>Facebook video Stories require server-side FFmpeg and its companion ffprobe. This setting lets you point the publisher to their installed locations. It does not affect regular Facebook posts, Instagram Reels, or Meta’s automatic photo-to-Story behavior.</p>';
        if (isset($_GET['video_saved'])) echo '<div class="notice notice-success"><p>Video tool settings saved.</p></div>';
        if (isset($_GET['video_error'])) echo '<div class="notice notice-error"><p>The path was not saved. Enter an absolute executable FFmpeg path with an executable ffprobe beside it, or leave it blank to use automatic discovery.</p></div>';
        echo '<p><strong>Status:</strong> ' . ($ready ? 'Ready — FFmpeg and ffprobe are executable.' : 'Not verified — Facebook video Story publishing will report unavailable until the tools are found.') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:760px"><input type="hidden" name="action" value="roxy_social_video_settings">';
        wp_nonce_field('roxy_social_video_settings');
        echo '<table class="form-table"><tr><th><label for="roxy-social-ffmpeg">FFmpeg absolute path</label></th><td><input class="regular-text code" id="roxy-social-ffmpeg" name="ffmpeg_path" value="' . esc_attr($path) . '" placeholder="/path/to/bin/ffmpeg"><p class="description">ffprobe must be executable in the same directory. Leave blank to use automatic discovery.</p></td></tr></table>';
        submit_button('Save Video Tool Settings');
        echo '</form>';
    }

    public static function save_video_settings(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        check_admin_referer('roxy_social_video_settings');
        $path = trim((string) wp_unslash($_POST['ffmpeg_path'] ?? ''));
        if ($path !== '' && (!str_starts_with($path, '/') || !is_executable($path) || !is_executable(dirname($path) . '/ffprobe'))) {
            wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&tab=video&video_error=1'));
            exit;
        }
        update_option('roxy_social_ffmpeg_path', $path, false);
        wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&tab=video&video_saved=1'));
        exit;
    }

    private static function render_meta_page(): void {
        if (Meta::credentials_unreadable()) echo '<div class="notice notice-error"><p>Saved Meta credentials could not be read. Reconnect or re-enter the credentials. Existing values have not been erased.</p></div>';
        $guide_url = content_url('plugins/roxy-suite/docs/meta-social-connection-setup.txt');
        echo '<h2>Meta Connection</h2><p>Connect the Facebook Page and Instagram professional account used for Roxy social posts. Nothing will publish until a draft is approved. <a href="' . esc_url($guide_url) . '" target="_blank" rel="noopener">Meta setup instructions</a></p>';
        if (isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>Meta connection settings saved.</p></div>';
        if (isset($_GET['meta_connected'])) echo '<div class="notice notice-success is-dismissible"><p>Meta authorization completed. The account connection is ready for verification.</p></div>';
        if (isset($_GET['meta_error'])) echo '<div class="notice notice-error is-dismissible"><p>Meta authorization could not be completed. Please try again.</p></div>';
        $verified = sanitize_key((string) ($_GET['meta_verified'] ?? ''));
        if ($verified === 'success') echo '<div class="notice notice-success is-dismissible"><p>Meta connection verified for ' . esc_html(Meta::page_name()) . ' and Instagram @' . esc_html(Meta::instagram_username()) . '.</p></div>';
        elseif ($verified === 'no_instagram') echo '<div class="notice notice-warning is-dismissible"><p>Facebook Page verified, but no linked Instagram professional account was found.</p></div>';
        elseif ($verified === 'missing') echo '<div class="notice notice-error is-dismissible"><p>Authorize Meta first, then verify the connection.</p></div>';
        elseif ($verified === 'select_page') echo '<div class="notice notice-error is-dismissible"><p>Enter and save the Facebook Page ID you intend to use, then verify it. No account was selected automatically.</p></div>';
        elseif ($verified === 'page_missing') echo '<div class="notice notice-error is-dismissible"><p>The configured Facebook Page was not returned for this authorization. Check its ID and permissions. Existing account settings were not replaced.</p></div>';
        elseif ($verified === 'instagram_mismatch') echo '<div class="notice notice-error is-dismissible"><p>The configured Instagram account does not match the account returned for this Facebook Page. Review the IDs and permissions. Existing account settings were not replaced.</p></div>';
        elseif ($verified === 'failed') echo '<div class="notice notice-error is-dismissible"><p>Meta could not return any Pages for this authorization. Check the Page permissions and try again.</p></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="max-width:720px">';
        echo '<input type="hidden" name="action" value="roxy_social_meta_settings">';
        wp_nonce_field('roxy_social_meta_settings');
        echo '<table class="form-table"><tr><th><label for="roxy-meta-app-id">Meta App ID</label></th><td><input class="regular-text" id="roxy-meta-app-id" name="meta_app_id" value="' . esc_attr(Meta::app_id()) . '"><p class="description">The App ID from Meta for Developers.</p></td></tr>';
        echo '<tr><th><label for="roxy-meta-app-secret">Meta App Secret</label></th><td><input class="regular-text" id="roxy-meta-app-secret" name="meta_app_secret" type="password" autocomplete="new-password"><p class="description">Leave blank to keep the saved secret.</p></td></tr>';
        echo '<tr><th><label for="roxy-meta-page-id">Facebook Page ID</label></th><td><input class="regular-text" id="roxy-meta-page-id" name="meta_page_id" value="' . esc_attr(Meta::page_id()) . '"><input type="hidden" name="meta_page_name" value="' . esc_attr(Meta::page_name()) . '"></td></tr>';
        echo '<tr><th><label for="roxy-meta-instagram-id">Instagram User ID</label></th><td><input class="regular-text" id="roxy-meta-instagram-id" name="meta_instagram_user_id" value="' . esc_attr(Meta::instagram_user_id()) . '"><input type="hidden" name="meta_instagram_username" value="' . esc_attr(Meta::instagram_username()) . '"><p class="description">Use the connected Instagram professional account ID.</p></td></tr>';
        echo '<tr><th><label for="roxy-meta-access-token">Access Token</label></th><td><input class="regular-text" id="roxy-meta-access-token" name="meta_access_token" type="password" autocomplete="new-password"><p class="description">Leave blank to keep the saved token. It is encrypted before storage.</p></td></tr></table>';
        submit_button('Save Meta Connection');
        if (Meta::app_id() !== '' && Meta::app_secret_saved()) echo '<p><a class="button button-primary" href="' . esc_url(Meta::connect_url()) . '">Connect Facebook and Instagram</a></p><p class="description">Meta will ask you to authorize the connected Page and Instagram account.</p><p class="description">Callback URL: <code>' . esc_html(Meta::redirect_url()) . '</code></p>';
        echo '</form><hr><h3>Connection status</h3><p><strong>' . (Meta::configured() ? 'Credentials saved' : 'Not configured') . '</strong></p><p>The next step will verify the Page and Instagram account permissions before enabling publishing.</p>';
        if (Meta::access_token() !== '') echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="roxy_social_meta_verify">' . wp_nonce_field('roxy_social_meta_verify', '_wpnonce', true, false) . '<p><button type="submit" class="button">Verify connected accounts</button></p></form>';
    }

    public static function save_hangar_settings(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        check_admin_referer('roxy_social_hangar_settings');
        $user = sanitize_text_field((string) ($_POST['hangar_user'] ?? ''));
        $pass = (string) ($_POST['hangar_pass'] ?? '');
        if ($pass !== '') {
            if (!Hangar::save_credentials($user ?: (string) get_option('roxy_social_hangar_user', ''), (string)wp_unslash($pass))) wp_die('Secure credential storage failed. The existing password was not cleared. Please retry or contact the administrator.');
        } elseif ($user !== '') update_option('roxy_social_hangar_user', $user, false);
        if (Hangar::has_credentials()) foreach (Store::all_recent() as $draft) {
            $showing_ids = array_filter(array_map('absint', explode(',', (string) $draft['showing_ids'])));
            $title = $showing_ids ? trim((string) get_the_title((int) reset($showing_ids))) : '';
            if ($title !== '' && !empty($draft['campaign_key']) && in_array((string) $draft['status'], ['draft', 'needs_review'], true) && !wp_next_scheduled('roxy_social_auto_assign_media', [(string) $draft['campaign_key'], $title, (int) reset($showing_ids)])) wp_schedule_single_event(time() + 5, 'roxy_social_auto_assign_media', [(string) $draft['campaign_key'], $title, (int) reset($showing_ids)]);
        }
        wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&tab=hangar&saved=1'));
        exit;
    }

    public static function save_auto_approve(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        check_admin_referer('roxy_social_auto_approve');
        update_option('roxy_social_auto_approve', !empty($_POST['auto_approve']), false);
        wp_safe_redirect(admin_url('admin.php?page=roxy-social-posts&tab=settings&section=publishing&auto_approve_saved=1'));
        exit;
    }

    public static function ajax_hangar_search(): void {
        check_ajax_referer('roxy_social_hangar_search', 'nonce');
        if (!roxy_suite_user_can_access_admin()) wp_send_json_error('Insufficient permissions', 403);
        if (!Hangar::has_credentials()) wp_send_json_error('Hangar is not connected', 400);
        $assigned = [];
        foreach (Store::all_recent() as $draft) if (!empty($draft['hangar_asset_id'])) $assigned[(int) $draft['hangar_asset_id']] = true;
        $results = Hangar::search(sanitize_text_field((string) ($_POST['term'] ?? '')));
        foreach ($results as &$result) { $result['download_url'] = Hangar::download_url((int) $result['asset_id']); $result['assigned'] = !empty($assigned[(int) $result['asset_id']]); }
        wp_send_json_success($results);
    }

    public static function ajax_hangar_assign(): void {
        check_ajax_referer('roxy_social_hangar_assign', 'nonce');
        if (!roxy_suite_user_can_access_admin()) wp_send_json_error('Insufficient permissions', 403);
        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $asset_id = isset($_POST['asset_id']) ? (int) $_POST['asset_id'] : 0;
        $filename = sanitize_text_field((string) ($_POST['filename'] ?? ''));
        if ($post_id <= 0 || $asset_id <= 0 || $filename === '') wp_send_json_error('Invalid asset assignment', 400);
        $draft = Store::find($post_id);
        $revision = (string) ($_POST['draft_revision'] ?? '');
        if (!$draft || $revision === '' || !hash_equals(Store::draft_revision($draft), $revision)) wp_send_json_error('The draft changed. Reload before assigning media.', 409);
        $showing_ids = $draft ? explode(',', (string) $draft['showing_ids']) : [];
        $showing_id = !empty($showing_ids[0]) ? (int) $showing_ids[0] : 0;
        $failure = null;
        $attachment_id = Hangar::import_social_asset($asset_id, $filename, $showing_id, $post_id, $failure);
        if (!$attachment_id) {
            $failure = is_array($failure) ? $failure : ['code' => 'import_failed', 'message' => 'The media import failed. Retry, or check the site error log.'];
            wp_send_json_error($failure, 500);
        }
        wp_send_json_success(['draft_revision' => Store::draft_revision(Store::find($post_id)), 'post_id' => $post_id, 'asset_id' => $asset_id, 'attachment_id' => $attachment_id, 'url' => wp_get_attachment_url($attachment_id) ?: '', 'media_type' => in_array(strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)), ['mp4', 'mov', 'm4v'], true) ? 'video' : 'image']);
    }

    public static function ajax_hangar_import_featured(): void {
        check_ajax_referer('roxy_social_hangar_import_featured', 'nonce');
        if (!roxy_suite_user_can_access_admin()) wp_send_json_error('Insufficient permissions', 403);
        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $asset_id = isset($_POST['asset_id']) ? (int) $_POST['asset_id'] : 0;
        $filename = sanitize_text_field((string) ($_POST['filename'] ?? ''));
        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) wp_send_json_error('Invalid showing', 400);
        $attachment_id = Hangar::import_featured_image($asset_id, $filename, $post_id);
        if ($attachment_id <= 0) wp_send_json_error('Poster import failed', 500);
        wp_send_json_success(['attachment_id' => $attachment_id]);
    }

    public static function ajax_hangar_thumbnail(): void {
        check_ajax_referer('roxy_social_hangar_thumbnail', 'nonce');
        if (!roxy_suite_user_can_access_admin()) {
            status_header(403);
            exit;
        }
        Hangar::thumbnail_response(isset($_GET['asset_id']) ? (int) $_GET['asset_id'] : 0);
    }

    private static function action_link(int $id, string $status, string $label, bool $remote_review = false, string $revision = ''): void {
        if ($revision === '') return;
        if ($remote_review) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:0 4px 4px 0"><input type="hidden" name="action" value="roxy_social_status"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="' . esc_attr($status) . '"><input type="hidden" name="draft_revision" value="' . esc_attr($revision) . '"><input type="hidden" name="remote_review_confirmed" value="1">' . wp_nonce_field('roxy_social_status_' . $id, '_wpnonce', true, false) . '<button class="button" type="submit" onclick="return confirm(\'Have you checked the remote accounts and confirmed that retrying will not duplicate a post?\')">' . esc_html($label) . '</button></form>';
            return;
        }
        $url = wp_nonce_url(add_query_arg(['action' => 'roxy_social_status', 'id' => $id, 'status' => $status, 'draft_revision' => $revision], admin_url('admin-post.php')), 'roxy_social_status_' . $id);
        echo '<a class="button" style="margin:0 4px 4px 0" href="' . esc_url($url) . '"' . ($remote_review ? ' onclick="return confirm(\'Have you checked the remote accounts and confirmed that retrying will not duplicate a post?\')"' : '') . '>' . esc_html($label) . '</a>';
    }

    public static function handle_status(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Insufficient permissions.');
        $is_post = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $request = $is_post ? $_POST : $_GET;
        $id = isset($request['id']) ? (int) $request['id'] : 0;
        check_admin_referer('roxy_social_status_' . $id);
        $status = sanitize_key((string) ($request['status'] ?? ''));
        $row = Store::find($id);
        $review_required = $row && $row['status'] === 'needs_review' && $status === 'approved';
        $review_confirmed = $is_post && (string) ($request['remote_review_confirmed'] ?? '') === '1';
        $changed = (!$review_required || $review_confirmed) && Store::update_status($id, $status, (string) ($request['draft_revision'] ?? ''));
        wp_safe_redirect(self::drafts_url(['status_changed' => ($changed ? '1' : '0')]));
        exit;
    }
}
