<?php
namespace RoxyAdvertising;
if (!defined('ABSPATH')) exit;

final class Billing {
    private static function authorize(): void {
        if (!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) throw new \RuntimeException('Store management access is required for billing.');
        if (!function_exists('wc_create_order')) throw new \RuntimeException('WooCommerce must be enabled.');
    }

    public static function orders(int $advertiser_id=0): array {
        if (!function_exists('wc_get_orders')) return [];
        $meta=[['key'=>'_roxy_advertiser_id','compare'=>'EXISTS']];
        if ($advertiser_id) $meta=[['key'=>'_roxy_advertiser_id','value'=>(string)$advertiser_id]];
        return self::query($meta);
    }

    /** WooCommerce's legacy datastore ignores meta_query; translate only this scoped query. */
    private static function query(array $meta, int $limit=100, string $return='objects'): array {
        $args=['limit'=>$limit,'orderby'=>'date','order'=>'DESC','return'=>$return];
        if (class_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            return wc_get_orders(array_merge($args,['meta_query'=>$meta]));
        }
        $token=wp_generate_uuid4();
        $filter=static function (array $wp_args,array $query_vars) use ($meta,$token): array {
            if (($query_vars['roxy_advertising_query']??'')===$token) $wp_args['meta_query']=array_merge($wp_args['meta_query']??[],$meta);
            return $wp_args;
        };
        add_filter('woocommerce_order_data_store_cpt_get_orders_query',$filter,10,2);
        try { return wc_get_orders(array_merge($args,['roxy_advertising_query'=>$token])); }
        finally { remove_filter('woocommerce_order_data_store_cpt_get_orders_query',$filter,10); }
    }

    public static function create(int $campaign_id,string $period,string $amount,string $label,string $due_date): int {
        self::authorize(); Store::date($period); Store::date($due_date);
        if (!$period || !$due_date) throw new \RuntimeException('Choose billing period and due date.');
        $amount=Store::money($amount);
        if ((float)$amount<=0) throw new \RuntimeException('Invoice amount must be greater than zero.');
        $campaign=Store::get($campaign_id,'campaign');
        if (!$campaign || ($campaign['billing_type']??'')!=='cash' || !empty($campaign['review_required'])) throw new \RuntimeException('Review this cash campaign before invoicing.');
        if (in_array($campaign['status'],['needs_review','draft','cancelled'],true)) throw new \RuntimeException('Approve or schedule this campaign before invoicing.');
        if ((empty($campaign['ongoing']) && (!$campaign['start_date'] || !$campaign['end_date'])) || ($campaign['start_date'] && $period<$campaign['start_date']) || ($campaign['end_date'] && $period>$campaign['end_date'])) throw new \RuntimeException('Billing period must fall within campaign dates.');
        $advertiser=Store::get((int)$campaign['advertiser_id'],'advertiser');
        if (!$advertiser || !is_email($advertiser['email']??'')) throw new \RuntimeException('Add the advertiser billing email first.');
        $key=self::period_key($campaign,$period);
        return Store::locked('invoice:'.$key,static function () use ($campaign,$advertiser,$key,$amount,$label,$due_date,$period): int {
            $fresh=Store::get((int)$campaign['id'],'campaign');
            if (!$fresh || $fresh['modified']!==$campaign['modified']) throw new \RuntimeException('Campaign changed. Reload it before creating an invoice.');
            self::assert_unpaid_period($fresh,$period);
            $prior=self::query([['key'=>'_roxy_ad_invoice_key','value'=>$key]],1,'ids');
            if ($prior) throw new \RuntimeException('An invoice already exists for this billing period: #'.(int)$prior[0].'. Review or edit that invoice.');
            $order=wc_create_order(['customer_id'=>(int)($advertiser['user_id']??0),'created_via'=>'roxy-advertising']);
            if (is_wp_error($order)) throw new \RuntimeException($order->get_error_message());
            try {
                $item=new \WC_Order_Item_Fee();
                $item->set_name(sanitize_text_field($label?:$campaign['name'].' advertising - '.$period));
                $item->set_amount($amount); $item->set_total($amount); $item->set_tax_status('none'); $item->set_taxes(['total'=>[]]);
                $order->add_item($item);
                $order->set_billing_email($advertiser['email']); $order->set_billing_company($advertiser['name']);
                $order->set_billing_first_name($advertiser['contact']?:$advertiser['name']);
                $order->update_meta_data('_roxy_advertiser_id',$advertiser['id']);
                $order->update_meta_data('_roxy_ad_campaign_id',$campaign['id']);
                $order->update_meta_data('_roxy_ad_invoice_key',$key);
                $order->update_meta_data('_roxy_ad_due_date',$due_date);
                $order->update_meta_data('_roxy_ad_period',$period);
                $order->set_status('pending'); $order->calculate_totals(false); $order->save();
                Store::log($campaign['id'],'invoice_created','WooCommerce invoice #'.$order->get_id().' created for review.');
                return (int)$order->get_id();
            } catch (\Throwable $e) {
                $order->update_meta_data('_roxy_ad_invoice_key',$key); $order->set_status('failed'); $order->save();
                throw $e;
            }
        });
    }

    public static function period_key(array $campaign,string $period): string {
        Store::date($period);
        $cadence=$campaign['cadence']??'one_time';
        $suffix=$cadence==='monthly'?substr($period,0,7):($cadence==='annual'?substr($period,0,4):'once');
        return $campaign['id'].':'.$suffix;
    }

    public static function assert_unpaid_period(array $campaign,string $period): void {
        $paid=(string)($campaign['paid_through']??'');
        if ($paid!=='' && $period<=$paid) throw new \RuntimeException('This campaign is recorded as paid through '.$paid.'. Do not create a duplicate invoice for a paid period.');
        $current=(string)($campaign['billing_current_as_of']??'');
        if (($campaign['cadence']??'')==='monthly' && $current!=='' && substr($period,0,7)<=substr($current,0,7)) throw new \RuntimeException('Monthly billing was confirmed up to date as of '.$current.'. Choose the next unpaid month or review that confirmation first.');
    }

    public static function send(int $id): void {
        self::authorize();
        Store::locked('invoice-send:'.$id,static function () use ($id): void {
            $order=wc_get_order($id);
            if (!$order || !$order->get_meta('_roxy_advertiser_id')) throw new \RuntimeException('Advertising invoice not found.');
            if (!$order->needs_payment()) throw new \RuntimeException('This invoice no longer needs payment.');
            if ($order->get_meta('_roxy_ad_invoice_send_attempt')) throw new \RuntimeException('This invoice email was already attempted. Review its order notes before resending through WooCommerce.');
            if (!is_email($order->get_billing_email())) throw new \RuntimeException('Invoice needs a valid billing email.');
            $order->update_meta_data('_roxy_ad_invoice_send_attempt',current_time('mysql',true)); $order->save();
            $emails=WC()->mailer()->get_emails();
            if (empty($emails['WC_Email_Customer_Invoice'])) throw new \RuntimeException('WooCommerce customer invoice email is unavailable.');
            $emails['WC_Email_Customer_Invoice']->trigger($id,$order);
            $order->add_order_note('Advertising invoice email requested by staff. See WooCommerce email logs for delivery.');
            Store::log((int)$order->get_meta('_roxy_ad_campaign_id'),'invoice_email_requested','WooCommerce invoice #'.$id.' email requested.');
        });
    }

    public static function status_changed(int $id,string $from,string $to,$order): void {
        if (!$order || !$order->get_meta('_roxy_advertiser_id')) return;
        Store::log((int)$order->get_meta('_roxy_ad_campaign_id'),'invoice_status','WooCommerce invoice #'.$id.': '.$from.' to '.$to.'.');
    }
}
