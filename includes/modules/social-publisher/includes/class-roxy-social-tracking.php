<?php
namespace RoxySocial;
if (!defined('ABSPATH')) exit;

/** Tracking is applied to outbound copies, never the approved draft snapshot. */
final class Tracking {
    public static function caption(string $text, string $platform, int $id): string {
        $copy = preg_replace_callback('~https?://[^\s<>]+~i', static function ($match) use ($platform, $id) {
            $url = rtrim($match[0], '.,!;)');
            return self::url($url, $platform, $id) . substr($match[0], strlen($url));
        }, $text);
        $length = function_exists('mb_strlen') ? mb_strlen($copy) : strlen($copy);
        return $platform === 'instagram' && $length > 2200 ? $text : $copy;
    }

    public static function url(string $url, string $platform, int $id): string {
        if ($id < 1 || !in_array($platform, ['facebook','instagram','google'], true)
            || strtolower((string) wp_parse_url($url, PHP_URL_HOST)) !== strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST))) return $url;
        // Keep fragments, existing query arguments, and external URLs intact.
        return add_query_arg(['utm_source' => $platform, 'utm_medium' => 'social',
            'utm_campaign' => 'roxy-publisher', 'utm_content' => 'roxy_post_' . $id], $url);
    }

    public static function init(): void {
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'order_source'], 100, 2);
        add_action('woocommerce_store_api_checkout_order_processed', [__CLASS__, 'block_order_source'], 100);
        add_action('woocommerce_order_save_attribution_data', [__CLASS__, 'block_order_source'], 100);
        add_action('woocommerce_admin_order_data_after_order_details', [__CLASS__, 'render_order_source']);
    }

    public static function order_source($order, $data = []): void {
        // Use WooCommerce's consent-aware attribution rather than a second tracking cookie.
        $source = (string) $order->get_meta('_wc_order_attribution_utm_source');
        $campaign = (string) $order->get_meta('_wc_order_attribution_utm_campaign');
        $content = (string) $order->get_meta('_wc_order_attribution_utm_content');
        if ($campaign !== 'roxy-publisher' || !in_array($source, ['facebook','instagram','google'], true)
            || !preg_match('/^roxy_post_([1-9][0-9]*)$/D', $content, $match) || !Store::find((int) $match[1])) return;
        $order->update_meta_data('_roxy_social_source', $source);
        $order->update_meta_data('_roxy_social_post_id', (int) $match[1]);
    }

    public static function block_order_source($order): void {
        self::order_source($order);
        $order->save();
    }

    public static function render_order_source($order): void {
        $source = (string) $order->get_meta('_roxy_social_source');
        $id = (int) $order->get_meta('_roxy_social_post_id');
        if (!$id || !in_array($source, ['facebook','instagram','google'], true)) return;
        echo '<p><strong>Roxy advertising source:</strong> ' . esc_html(ucfirst($source)) . ' <a href="' . esc_url(admin_url('admin.php?page=roxy-social-posts&status=all#roxy-post-' . $id)) . '">Post #' . $id . '</a></p>';
    }
}
