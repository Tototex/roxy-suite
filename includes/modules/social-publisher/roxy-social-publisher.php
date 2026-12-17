<?php
/**
 * Social Publisher — creates reviewable drafts and publishes approved posts.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/includes/class-roxy-social-secrets.php';
require_once __DIR__ . '/includes/class-roxy-social-store.php';
require_once __DIR__ . '/includes/class-roxy-social-campaigns.php';
require_once __DIR__ . '/includes/class-roxy-social-admin.php';
require_once __DIR__ . '/includes/class-roxy-social-hangar.php';
require_once __DIR__ . '/includes/class-roxy-social-meta.php';
require_once __DIR__ . '/includes/class-roxy-social-publisher.php';
require_once __DIR__ . '/includes/class-roxy-social-facebook-stories.php';
require_once __DIR__ . '/includes/class-roxy-social-ai.php';
require_once __DIR__ . '/includes/class-roxy-social-google.php';
require_once __DIR__ . '/includes/class-roxy-social-google-queue.php';
require_once __DIR__ . '/includes/class-roxy-social-google-admin.php';
require_once __DIR__ . '/includes/class-roxy-social-unified.php';
require_once __DIR__ . '/includes/class-roxy-social-tracking.php';
require_once __DIR__ . '/includes/class-roxy-social-insights.php';
add_action('admin_init',['\\RoxySocial\\Secrets','migrate_legacy_options'],1);

add_action('plugins_loaded', function () {
    if (get_option('roxy_social_schema_version') !== '2.2') {
        if (!\RoxySocial\Store::install_schema()) {
            error_log('Roxy Social schema migration to 2.2 failed verification; schema version was not advanced.');
        } else {
            update_option('roxy_social_schema_version', '2.2');
            if (get_option('roxy_social_schema_version') !== '2.2') error_log('Roxy Social schema migration completed but version marker did not persist.');
        }
    }
    \RoxySocial\Campaigns::init();
    \RoxySocial\Admin::init();
    \RoxySocial\GoogleAdmin::init();
    \RoxySocial\Tracking::init();
    \RoxySocial\Insights::init();
    \RoxySocial\AI::init();
    add_filter('pre_delete_attachment', ['\\RoxySocial\\Hangar', 'preserve_video_thumbnail_before_delete'], 10, 3);
    add_action('roxy_social_cleanup_video_poster', ['\\RoxySocial\\Hangar', 'retry_video_thumbnail_cleanup'], 10, 2);
    add_action('roxy_social_cleanup', ['\\RoxySocial\\Store', 'cleanup_expired']);
    add_action('roxy_social_cleanup', ['\\RoxySocial\\Hangar', 'cleanup_video_thumbnail_queue']);
    add_action('roxy_social_cleanup_page', ['\\RoxySocial\\Store', 'cleanup_expired'], 10, 2);
    add_action('roxy_social_cleanup_media_page', ['\\RoxySocial\\Store', 'cleanup_detached_media_page'], 10, 2);
    if (!wp_next_scheduled('roxy_social_cleanup')) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'roxy_social_cleanup');
    add_filter('cron_schedules', static function (array $schedules): array { $schedules['roxy_five_minutes'] = ['interval' => 300, 'display' => 'Every five minutes']; return $schedules; });
    add_action('roxy_social_publish_due', ['\\RoxySocial\\Publisher', 'publish_due']);
    add_action('roxy_social_publish_single', ['\\RoxySocial\\Publisher', 'process_queued'], 10, 4);
    add_action('roxy_social_facebook_story_retry', ['\\RoxySocial\\Publisher', 'process_facebook_story_retry'], 10, 2);
    add_action('roxy_social_video_status_retry', ['\\RoxySocial\\Publisher', 'queue_video_status_retry'], 10, 2);
    if (!wp_next_scheduled('roxy_social_publish_due')) wp_schedule_event(time() + 300, 'roxy_five_minutes', 'roxy_social_publish_due');
});

function roxy_social_install_schema(): void {
    \RoxySocial\Store::install_schema();
}
