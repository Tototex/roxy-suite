<?php
namespace RoxySuite;
if (!defined('ABSPATH')) exit;

final class GiftPickup {
    const PRODUCT = 2725;
    const LABEL = 'Gift card pickup at The Roxy during regular open hours';
    const START = 'roxy_gift_start';
    private static $images = [];

    public static function init() {
        add_action('wp_dashboard_setup', function () {
            if (!roxy_suite_user_can_access_admin() || !function_exists('wc_get_orders')) return;
            wp_add_dashboard_widget('roxy_card_work','Roxy · Cards to prepare',function () {
                echo '<p>Prepare paid gift cards and new monthly and annual membership cards before guests arrive.</p><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=roxy-ticket-ops&tab=card-work')).'">Open employee work list</a>';
            });
        });
        add_action('init', function () {
            if (get_option(self::START, false) === false) add_option(self::START, time(), '', false);
        });
        add_filter('woocommerce_package_rates', [self::class,'rates'], 100, 2);
        add_filter('woocommerce_cart_shipping_packages', function ($packages) {
            foreach ($packages as &$package) {
                foreach ($package['contents'] as $row) {
                    if ((int)$row['product_id'] === self::PRODUCT) $package['roxy_gift_pickup'] = 1;
                }
            }
            return $packages;
        });
        add_action('woocommerce_before_add_to_cart_button', [self::class,'fields']);
        add_filter('woocommerce_add_cart_item_data', function ($data, $id) {
            if ((int)$id === self::PRODUCT) {
                foreach (['recipient'=>60, 'message'=>180] as $field=>$limit) {
                    $value = sanitize_text_field(wp_unslash($_POST['roxy_'.$field] ?? ''));
                    if ($value !== '') $data['roxy_'.$field] = mb_substr($value,0,$limit);
                }
            }
            return $data;
        },10,2);
        add_action('woocommerce_checkout_create_order_line_item', function ($item,$key,$data) {
            if ((int)$item->get_product_id() !== self::PRODUCT) return;
            foreach (['roxy_recipient','roxy_message'] as $field) {
                if (!empty($data[$field])) $item->add_meta_data('_'.$field,$data[$field],true);
            }
        },10,3);
        add_action('woocommerce_email_after_order_table', function ($order,$admin,$plain,$email) {
            if (!$admin && in_array($email->id ?? '', ['customer_processing_order','customer_completed_order','customer_invoice'],true)) {
                self::certificates($order,$plain,true);
            }
        },26,4);
        add_action('woocommerce_order_details_after_order_table', [self::class,'certificates']);
        add_action('phpmailer_init',[self::class,'embed'],6);
        add_action('wp_ajax_roxy_gift_print',[self::class,'print_card']);
        add_action('wp_ajax_nopriv_roxy_gift_print',[self::class,'print_card']);
        add_action('wp_ajax_roxy_gift_lookup',[self::class,'lookup']);
        add_action('wp_ajax_roxy_gift_action',[self::class,'action']);
    }

    public static function rates($rates,$package) {
        $gift = $other = false;
        foreach ($package['contents'] as $row) {
            if ((int)$row['product_id'] === self::PRODUCT) $gift = true;
            elseif ($row['data']->needs_shipping()) $other = true;
        }
        if (!$gift) return $rates;
        if (!$other && isset($rates['local_pickup:1'])) {
            $rates['local_pickup:1']->set_label(self::LABEL);
            return ['local_pickup:1'=>$rates['local_pickup:1']];
        }
        foreach ($rates as $rate) {
            if ($rate->get_method_id() === 'local_pickup') $rate->set_label('Free pickup at The Roxy during regular open hours');
            else $rate->set_label($rate->get_label().' (gift cards require theater pickup)');
        }
        return $rates;
    }

    public static function fields() {
        global $product;
        if (!$product || (int)$product->get_id() !== self::PRODUCT) return;
        echo '<p>After payment, we’ll email a printable pickup certificate for each card. Show it on your phone or bring a printout to collect your physical gift card at the ticket booth during regular open hours.</p>
        <p><label>Recipient (optional)<br><input type="text" name="roxy_recipient" maxlength="60"></label></p>
        <p><label>Gift message (optional)<br><textarea name="roxy_message" rows="2" maxlength="180"></textarea></label><br><small>Applies to each card in this selection.</small></p>';
    }

    // One stable identity per unit. Changes to quantity or face value invalidate old signatures.
    public static function cards($order) {
        $cards = [];
        if (!$order || $order->get_type() !== 'shop_order') return [];
        $created = $order->get_date_created();
        foreach ($order->get_items() as $id=>$item) {
            if ((int)$item->get_product_id() !== self::PRODUCT) continue;
            $qty = (int)$item->get_quantity();
            $cents = (int)round(100 * (float)$item->get_subtotal());
            $reason = '';
            if (!$created || $created->getTimestamp() < (int)get_option(self::START, PHP_INT_MAX)) $reason = 'Earlier order. Check previous handoff and Square records before issuing.';
            elseif (!$order->is_paid() || !$order->get_date_paid()) $reason = 'Payment unavailable or order cancelled.';
            elseif ($order->get_refunds()) $reason = 'Refund on order. Manager review required.';
            elseif ($qty < 1 || $cents <= 0 || $cents % $qty || $order->get_currency() !== 'USD' ||
                $cents !== (int)round(100 * (float)$item->get_total())) $reason = 'Check discount or amount with a manager.';
            $unit = intdiv($cents,max(1,$qty));
            for ($n=1; $n<=$qty; $n++) {
                $key = $order->get_id().'-'.$id.'-'.$n;
                $sig = substr(hash_hmac('sha256', "$key|$unit|$qty|".$order->get_order_key(),wp_salt('auth')),0,32);
                $cards[] = [
                    'key'=>$key,'token'=>"ROXYGC-$key-$sig",'reason'=>$reason,
                    'amount'=>'$'.number_format($unit/100,2),'order'=>$order->get_id(),
                    'label'=>"Card $n of $qty · Item $id",
                    'recipient'=>$item->get_meta('_roxy_recipient'),'message'=>$item->get_meta('_roxy_message'),
                    'buyer'=>$order->get_formatted_billing_full_name(),
                ];
            }
        }
        return $cards;
    }

    private static function jobs($order) {
        $cards = self::cards($order);
        if (!$order || !$order->is_paid() || !$order->get_date_paid() || !$order->get_date_created() ||
            $order->get_date_created()->getTimestamp() < (int)get_option(self::START, PHP_INT_MAX) ||
            !function_exists('wcs_get_subscriptions_for_order')) return $cards;
        foreach (wcs_get_subscriptions_for_order($order,['order_type'=>'parent']) as $sub) {
            if ((int)$sub->get_parent_id() !== (int)$order->get_id() || !$sub->has_status('active')) continue;
            foreach ($sub->get_items() as $id=>$item) {
                if (!in_array((int)$item->get_product_id(),[617,21484],true)) continue;
                for ($n=1; $n<=$item->get_quantity(); $n++) {
                    $key = $order->get_id().'-sub-'.$sub->get_id().'-'.$id.'-'.$n;
                    $cards[] = ['key'=>$key,'token'=>'ROXYSUB-'.$key.'-'.substr(hash_hmac('sha256',$key,wp_salt('auth')),0,32),
                        'amount'=>'Membership #'.$sub->get_id(),'order'=>$order->get_id(),'member'=>true,
                        'label'=>$item->get_name().' · '.$n.' of '.$item->get_quantity(),
                        'buyer'=>$sub->get_formatted_billing_full_name(),'recipient'=>'',
                        'reason'=>$order->get_refunds()?'Refund on order. Manager review required.':''];
                }
            }
        }
        return $cards;
    }

    public static function work() {
        global $wpdb;
        $start = (int)get_option(self::START,time());
        $since = wp_date('Y-m-d H:i:s',$start);
        $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT order_id FROM {$wpdb->prefix}wc_order_product_lookup
            WHERE product_id IN (2725,617,21484) AND date_created >= %s ORDER BY order_id ASC",wp_date('Y-m-d H:i:s',$start-DAY_IN_SECONDS)));
        if ($wpdb->last_error) wp_die('Card list unavailable. Check WooCommerce orders.');
        echo '<div class="wrap" style="max-width:760px"><h2>Cards to Prepare</h2>
        <p>New paid orders since '.esc_html($since).' · Oldest first. Label each envelope with the order and card details. Store prepared cards securely until pickup.</p>';
        $groups = ['To prepare'=>[], 'In progress'=>[], 'Ready for pickup'=>[], 'Review'=>[]];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if (!$order || !$order->is_paid() || !$order->get_date_created() || $order->get_date_created()->getTimestamp() < $start) continue;
            foreach (self::jobs($order) as $c) {
                $s = self::state($c);
                if (isset($s['issued'])) continue;
                $group = ($c['reason'] || isset($s['error'])) ? 'Review' : (isset($s['ready']) && !isset($s['handoff']) ? 'Ready for pickup' : ($s?'In progress':'To prepare'));
                $groups[$group][] = $c;
            }
        }
        foreach ($groups as $title=>$items) {
            echo '<h3>'.esc_html($title).' ('.count($items).')</h3>';
            foreach ($items as $c) echo self::panel($c);
        }
        echo '</div>';
    }

    private static function find($token) {
        if (preg_match('/^ROXYSUB-(\d+)-sub-\d+-\d+-\d+-[a-f0-9]{32}$/D',$token,$match)) {
            foreach (self::jobs(wc_get_order((int)$match[1])) as $job) {
                if (hash_equals($job['token'],$token)) return $job;
            }
            return null;
        }
        if (!preg_match('/^ROXYGC-(\d+)-\d+-\d+-[a-f0-9]{32}$/D',$token,$m)) return null;
        foreach (self::cards(wc_get_order((int)$m[1])) as $card) {
            if (hash_equals($card['token'],$token)) return $card;
        }
        return null;
    }

    private static function png($token) {
        if (!class_exists('\QRCode')) require_once ROXY_SUITE_PATH.'includes/modules/show-tickets/includes/lib/psyon/qrcode.php';
        ob_start();
        try {
            $qr = new \QRCode($token,['w'=>360,'h'=>360,'wq'=>4,'p'=>0,'md'=>1]);
            imagepng($qr->render_image());
            return ob_get_contents();
        } finally { ob_end_clean(); }
    }

    public static function embed($mail) {
        foreach (self::$images as $cid=>$token) {
            if (strpos($mail->Body,'cid:'.$cid) === false) continue;
            try {
                $mail->addStringEmbeddedImage(self::png($token),$cid,'Pickup.png','base64','image/png');
            } catch (\Throwable $e) { /* The print link is independently usable. */ }
        }
    }

    private static function design($c,$src) {
        return '<div style="max-width:480px;margin:18px auto;padding:24px;border:4px double #966715;background:#fffdf6;color:#171820;text-align:center;font:16px/1.45 Arial,sans-serif;overflow-wrap:anywhere;break-inside:avoid">
        <div style="font: bold 24px Georgia,serif;letter-spacing:2px">NEWPORT ROXY</div>
        <div style="font-size:13px;letter-spacing:1px">GIFT CARD PICKUP CERTIFICATE</div>
        <div style="font:bold 44px Georgia,serif;margin:12px">'.esc_html($c['amount']).'</div>'.
        ($c['recipient']!==''?'<strong>For '.esc_html($c['recipient']).'</strong><br>':'').
        esc_html($c['message']).'<img style="display:block;margin:12px auto;width:200px;max-width:100%" width="200" src="'.esc_attr($src).'" alt="Pickup QR code">
        <strong>Order #'.(int)$c['order'].'</strong><br><small>'.esc_html($c['label']).'</small>
        <div style="margin-top:14px">Show this on your phone or in print at The Roxy ticket booth during regular open hours to collect your physical gift card.</div>
        <div style="margin-top:10px;font-size:13px">Valid for one pickup only. Keep this code private. Use the physical card for purchases.</div></div>';
    }

    public static function certificates($order,$plain=false,$email=false) {
        if (!$email && !($order->get_customer_id() && (int)$order->get_customer_id()===get_current_user_id()) &&
            (!$order->get_order_key() || !hash_equals($order->get_order_key(),sanitize_text_field(wp_unslash($_GET['key']??''))))) return;
        foreach (self::cards($order) as $c) {
            if ($c['reason'] || isset(self::state($c)['issued'])) continue;
            $url = add_query_arg(['action'=>'roxy_gift_print','code'=>$c['token']],admin_url('admin-ajax.php'));
            if ($plain) {
                echo "\nGift card pickup at The Roxy during open hours. Print or show on your phone: ".esc_url_raw($url)."\n";
                continue;
            }
            $cid = 'gift-'.md5($c['token']).'@newportroxy.com';
            if ($email) self::$images[$cid] = $c['token'];
            echo self::design($c,$email?'cid:'.$cid:'data:image/png;base64,'.base64_encode(self::png($c['token'])));
            echo '<div style="text-align:center;margin-bottom:24px"><a target="_blank" rel="noopener noreferrer" href="'.esc_url($url).'">Open or print this pickup certificate</a></div>';
        }
    }

    public static function print_card() {
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        $c = self::find(sanitize_text_field(wp_unslash($_GET['code'] ?? '')));
        if (!$c || !empty($c['member']) || $c['reason'] || isset(self::state($c)['issued'])) wp_die('Pickup certificate unavailable or already claimed. Please contact The Roxy with your order number.','',['response'=>403]);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Roxy gift card pickup</title><style>@media print{button{display:none}}body{text-align:center}button{padding:12px 24px;background:#171820;color:white;border-radius:6px}</style><body>';
        echo self::design($c,'data:image/png;base64,'.base64_encode(self::png($c['token'])));
        echo '<button onclick="window.print()">Print certificate</button></body></html>';
        exit;
    }

    // Direct reads and conditional writes avoid stale object caches and duplicate claims.
    private static function state($c) {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",'roxy_gc_'.$c['key']));
        if ($wpdb->last_error) return ['error'=>true];
        return $raw === null ? [] : (json_decode($raw,true) ?: ['error'=>true]);
    }

    public static function transition($c,$op,$claim) {
        global $wpdb;
        if (!$c || $c['reason']) return false;
        $name = 'roxy_gc_'.$c['key'];
        $user = get_current_user_id();
        $time = current_time('mysql');
        if ($op === 'claim') {
            $record = ['user'=>$user,'time'=>$time,'claim'=>wp_generate_uuid4(),'amount'=>$c['amount'],'signature'=>hash('sha256',$c['token'])];
            return 1 === $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",$name,wp_json_encode($record)));
        }
        $state = self::state($c);
        if (empty($state['claim']) || isset($state['issued']) ||
            $state['claim'] !== $claim || $state['signature'] !== hash('sha256',$c['token'])) return false;
        $where = ['option_name'=>$name,'option_value'=>wp_json_encode($state)];
        if (isset($state['ready']) && !isset($state['handoff'])) {
            if ($op !== 'collect') return false;
            $state['handoff'] = $time;
            $state['user'] = $user;
            $state['claim'] = wp_generate_uuid4();
            return 1 === $wpdb->update($wpdb->options,['option_value'=>wp_json_encode($state)],$where);
        }
        if ($state['user'] !== $user) return false;
        if (isset($state['handoff']) && $op !== 'issue') return false;
        if ($op === 'ready') {
            $state['ready'] = $time;
            $state['prepared_by'] = $user;
            $state['claim'] = wp_generate_uuid4();
            return 1 === $wpdb->update($wpdb->options,['option_value'=>wp_json_encode($state)],$where);
        }
        if ($op === 'release') return 1 === $wpdb->delete($wpdb->options,$where);
        if ($op !== 'issue') return false;
        $state['issued'] = $time;
        return 1 === $wpdb->update($wpdb->options,['option_value'=>wp_json_encode($state)],$where);
    }

    private static function panel($c) {
        $s = self::state($c);
        $member = !empty($c['member']);
        $title = $member ? 'Member card' : 'Gift card pickup';
        $html = '<section class="roxy-gift-panel" style="padding:16px;background:white;color:#161821;border:1px solid #bbb;margin:10px 0;border-radius:8px"><strong style="font-size:20px">'.esc_html($title.' · '.$c['amount']).'</strong><br>Order #'.$c['order'].' · '.esc_html($c['label']).'<br>Buyer — '.esc_html($c['buyer']).
            ($c['recipient'] ? '<br>For '.esc_html($c['recipient']) : '');
        $button = function ($op,$text) use ($c,$s) {
            return '<button type="button" class="button button-primary" data-gift="'.esc_attr($op).'" data-code="'.esc_attr($c['token']).'" data-claim="'.esc_attr($s['claim'] ?? '').'">'.esc_html($text).'</button> ';
        };
        if (!empty($s['user'])) {
            $staff = get_userdata($s['user']);
            $status = isset($s['issued'])?'Already issued — do not make another':(isset($s['handoff'])?'Collecting prepared card':(isset($s['ready'])?'Ready for pickup':'Preparation in progress'));
            $html .= '<br><b>'.esc_html($status).'</b> · '.esc_html(($staff->display_name ?? '#'.$s['user']).' · '.($s['issued'] ?? $s['handoff'] ?? $s['ready'] ?? $s['time']).' · '.$s['amount']);
        }
        if ($c['reason'] || !empty($s['error']) || ($s && ($s['signature']??'')!==hash('sha256',$c['token']))) {
            $html .= '<p>'.esc_html($c['reason'] ?: 'Stop and ask a manager to verify the record.').'</p>';
        } elseif (!$s) {
            $html .= '<p>Paid · Awaiting preparation. Start here before making the card.</p>'.$button('claim','Start preparation');
        } elseif (!isset($s['issued'])) {
            if (isset($s['ready'])) {
                $html .= '<p>Retrieve the prepared card. Do not make another. Verify '.($member?'member ID':'certificate or purchaser ID').' before handoff.</p>';
                if (!isset($s['handoff'])) $html .= $button('collect','Start handoff');
                elseif ($s['user']===get_current_user_id()) $html .= $button('issue','Confirm card issued');
            } elseif ($s['user']===get_current_user_id()) {
                $html .= '<p>'.($member?'Prepare the membership card for the subscription above.':'Check Square for a previous load first. Load the physical card once using the prepaid procedure. Do not charge the customer again.').'</p>'.
                    $button('ready','Mark prepared').$button('release','Cancel unused preparation');
            }
        }
        return $html.'</section>';
    }

    private static function request() {
        if (!roxy_suite_user_can_access_admin()) wp_send_json_error([],403);
        check_ajax_referer('roxy_st_door_mode','nonce');
        $c = self::find(sanitize_text_field(wp_unslash($_POST['code'] ?? '')));
        if (!$c) wp_send_json_error(['message'=>'Invalid or changed certificate. Check the order in Ticket Ops.']);
        return $c;
    }

    public static function lookup() {
        wp_send_json_success(self::panel(self::request()));
    }

    public static function action() {
        $c = self::request();
        $op = sanitize_key($_POST['op'] ?? '');
        if (!self::transition($c,$op,sanitize_text_field($_POST['claim'] ?? ''))) {
            wp_send_json_error(['message'=>'Pickup changed or unavailable. Check Square and refresh before proceeding.']);
        }
        $order = wc_get_order($c['order']);
        $order->add_order_note('Card pickup '.$op.' · '.$c['label'].' · '.$c['amount'].' · staff #'.get_current_user_id(),false,true);
        wp_send_json_success(self::panel($c));
    }

    public static function page() {
        $q = sanitize_text_field(wp_unslash($_GET['gift_search'] ?? ''));
        echo '<div class="wrap" style="max-width:720px"><h2>Gift Card Pickup</h2>
        <form method="get"><input type="hidden" name="page" value="roxy-ticket-ops"><input type="hidden" name="tab" value="gift-pickup">
        <label>Order number, buyer email or last name<br><input name="gift_search" type="search" class="regular-text" value="'.esc_attr($q).'"></label> <button class="button">Search</button></form>';
        $args = ['limit'=>50,'type'=>'shop_order','orderby'=>'date','order'=>'DESC'];
        if ($q === '') {
            global $wpdb;
            $ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT order_id FROM {$wpdb->prefix}wc_order_product_lookup WHERE product_id=%d ORDER BY order_id DESC LIMIT 50",self::PRODUCT));
            echo '<p>Recent gift orders. For older purchases, search by order number.</p>';
        } elseif (ctype_digit(ltrim($q,'#'))) $ids = [(int)ltrim($q,'#')];
        elseif (is_email($q)) $args['billing_email'] = $q;
        else $args['billing_last_name'] = $q;
        $count = 0;
        $orders = isset($ids) ? array_filter(array_map('wc_get_order',$ids)) : wc_get_orders($args);
        foreach ($orders as $order) {
            foreach (self::cards($order) as $c) {
                echo self::panel($c);
                $count++;
            }
        }
        if (!$count) echo '<p>No matching cards in the last 50 matching orders. Try the exact order number.</p>';
        echo '</div>';
    }

    public static function scripts() {
        if (!in_array($_GET['page']??'', ['roxy-ticket-ops','roxy-show-tickets'],true) || !roxy_suite_user_can_access_admin()) return;
        wp_enqueue_script('roxy-gift', ROXY_SUITE_URL.'assets/gift-pickup.js',[],filemtime(ROXY_SUITE_PATH.'assets/gift-pickup.js'),true);
        wp_localize_script('roxy-gift','RoxyGift',['nonce'=>wp_create_nonce('roxy_st_door_mode'),'url'=>admin_url('admin-ajax.php')]);
    }
}
GiftPickup::init();
add_action('admin_enqueue_scripts',[GiftPickup::class,'scripts']);
