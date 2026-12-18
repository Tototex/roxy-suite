<?php
use RoxyGrosses\{Square, Settings, Store, Reporter};

if (!defined('ABSPATH')) exit;

final class Roxy_EB_Square {
    const LINKS = 'roxy_grosses_rental_invoice_links';
    const HOOK = 'roxy_grosses_check_rental_invoice';

    private static function check($condition, string $message): void {
        if (!$condition) throw new RuntimeException($message);
    }

    public static function linked(int $id): ?array {
        foreach (get_option(self::LINKS, []) as $key => $link) {
            if ($link['booking'] === "booking:$id") return ['order'=>$key] + $link;
        }
        return null;
    }

    public static function visible(array $b): bool {
        return class_exists(Square::class) && current_user_can('manage_woocommerce')
            && ($b['payment_method'] ?? '') === 'invoice' && empty($b['woo_order_id'])
            && empty($b['woo_adjustment_order_ids']) && $b['status'] !== 'cancelled';
    }

    public static function changed(array $a, array $b): bool {
        foreach (['customer_email','customer_first_name','customer_last_name','business_name','reserved_start_at',
            'reserved_end_at','payment_method','invoice_status','total_price','base_price','extra_price','pizza_total',
            'bulk_concessions_total','special_charge_total','woo_order_id','woo_adjustment_order_ids','status'] as $field) {
            if ((string)($a[$field] ?? '') !== (string)($b[$field] ?? '')) return true;
        }
        return false;
    }

    private static function location(): string {
        $ids = Settings::line_list(Settings::get_all()['square_location_ids'] ?? '');
        self::check(count($ids) === 1, 'Select one Square location in Grosses.');
        return reset($ids);
    }

    private static function catalog(): array {
        $location = self::location();
        $key = 'roxy_eb_menu_v2_' . md5($location);
        $menu = get_transient($key);
        if (is_array($menu)) return $menu;
        $menu = [];
        $cursor = '';
        do {
            $page = Square::request('GET','/v2/catalog/list?types=ITEM' . ($cursor ? '&cursor='.rawurlencode($cursor) : ''));
            foreach ($page['objects'] ?? [] as $obj) {
                $item = $obj['item_data'] ?? [];
                if (!$item || !empty($item['is_archived']) || !empty($obj['is_deleted'])) continue;
                foreach ($item['variations'] ?? [] as $var) {
                    $v = $var['item_variation_data'];
                    $price = $v['price_money']['amount'] ?? 0;
                    if (!$price || !empty($var['is_deleted']) || in_array($location,$var['absent_at_location_ids'] ?? [],true)
                        || (empty($var['present_at_all_locations']) && !in_array($location,$var['present_at_location_ids'] ?? [],true))) continue;
                    $menu[$var['id']] = ['name'=>$item['name'].' / '.$v['name'],'price'=>$price,'taxes'=>$item['tax_ids'] ?? []];
                }
            }
            $cursor = $page['cursor'] ?? '';
        } while ($cursor);
        $categories = Square::concession_reporting_categories(array_keys($menu));
        foreach ($menu as $id => $item) {
            if ($item['name'] !== 'Bulk Item / Regular' && !Square::is_in_store_purchase_item($id,$categories)) unset($menu[$id]);
        }
        uasort($menu, static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
        self::check($menu, 'No active Square concession items found.');
        set_transient($key,$menu,600);
        return $menu;
    }

    private static function draft(array $b, array $input): array {
        $date = substr($b['reserved_start_at'],0,10);
        $due = $input['due'] ?? '';
        self::check(is_email($b['customer_email']) && preg_match('/^\d{4}-\d\d-\d\d$/D',$due)
            && $due >= current_time('Y-m-d') && date_create_immutable($due)?->format('Y-m-d') === $due, 'Check the email and due date.');
        $lines = $taxes = [];
        $waive = !empty($input['waive']);
        $fee = $waive ? 0 : (int)round(100*($b['base_price']+$b['extra_price']));
        $charge = (int)round(100*$b['special_charge_total']);
        self::check($charge >= 0, 'Review negative charges in Square.');
        foreach (['Theater rental'=>$fee,'Booking charge'=>$charge] as $name=>$amount) {
            if ($amount) $lines[] = ['name'=>$name,'quantity'=>'1','base_price_money'=>['amount'=>$amount,'currency'=>'USD']];
        }
        $menu = self::catalog();
        $qty = $input['qty'] ?? [];
        if ($b['pizza_total']) {
            $pizza = array_keys(array_filter($menu,static fn($v)=>$v['name']==='Food / Pizza'));
            self::check(count($pizza)===1 && $menu[$pizza[0]]['price']*$b['pizza_quantity'] == 100*$b['pizza_total'], 'Check booking and Square pizza prices.');
            $qty[$pizza[0]] = (int)$b['pizza_quantity'];
        }
        if ($b['bulk_concessions_total'] && empty($input['replace'])) {
            $bulk = array_keys(array_filter($menu,static fn($v)=>$v['name']==='Bulk Item / Regular'));
            $count = (int)$b['bulk_popcorn_qty']+(int)$b['bulk_soda_qty'];
            self::check(count($bulk)===1 && $menu[$bulk[0]]['price']*$count == 100*$b['bulk_concessions_total'], 'Replace the bulk estimate with actual items.');
            $qty[$bulk[0]] = $count;
        }
        foreach ($qty as $id=>$count) {
            if ($count === '' || (string)$count === '0') continue;
            self::check(isset($menu[$id]) && preg_match('/^[1-9]\d{0,2}$/D',(string)$count),'Invalid concession or quantity.');
            $line = ['catalog_object_id'=>$id,'quantity'=>(string)$count];
            foreach ($menu[$id]['taxes'] as $tax) {
                $taxes[$tax] = ['uid'=>$tax,'catalog_object_id'=>$tax,'scope'=>'LINE_ITEM'];
                $line['applied_taxes'][] = ['tax_uid'=>$tax];
            }
            $lines[] = $line;
        }
        self::check($lines,'Select at least one charge.');
        $key = wp_generate_uuid4();
        $order = ['location_id'=>self::location(),'reference_id'=>'eb-'.$b['id'].'-'.substr($key,0,12),'line_items'=>$lines];
        if ($taxes) $order['taxes'] = array_values($taxes);
        $quote = Square::request('POST','/v2/orders/calculate',['order'=>$order])['order'];
        $total = $quote['total_money']['amount'];
        $net = $total - $quote['total_tax_money']['amount'] - $fee - $charge;
        self::check($total > 0 && $net >= 0 && $quote['total_money']['currency']==='USD','Review Square pricing.');
        $replace = !empty($input['replace']);
        return compact('key','date','due','order','total','net','quote','waive','replace') + ['rental'=>$fee+$charge,'booking'=>$b];
    }

    private static function customer(array $b, string $key): string {
        $email = $b['customer_email'];
        $found = Square::request('POST','/v2/customers/search',['query'=>['filter'=>['email_address'=>['exact'=>$email]]]]);
        $matches = $found['customers'] ?? [];
        self::check(count($matches)<=1 && empty($found['cursor']), 'Multiple Square customers match this email. Merge them before sending.');
        $c = $matches[0] ?? Square::request('POST','/v2/customers',['idempotency_key'=>$key.'-c','given_name'=>$b['customer_first_name'],
            'family_name'=>$b['customer_last_name'],'email_address'=>$email] + (!empty($b['business_name']) ? ['company_name'=>$b['business_name']] : []))['customer'];
        self::check(!empty($c['id']) && strcasecmp($c['email_address'] ?? '',$email)===0,'Verify the Square customer.');
        return $c['id'];
    }

    private static function save(string $key, array $value): void {
        update_option($key,$value,false);
        self::check(get_option($key)===$value,'Could not verify local invoice storage. Refresh before retrying.');
    }

    private static function rental(array $b, string $date): int {
        global $wpdb;
        $table = Store::rental_entries_table_name();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,is_locked,report_date FROM $table WHERE source_type=%s AND source_ref=%s",'event_booking','booking:'.$b['id']),ARRAY_A);
        self::check(count($rows)===1 && !$rows[0]['is_locked'] && $rows[0]['report_date']===$date,'Check the Grosses rental date and lock before invoicing.');
        return (int)$rows[0]['id'];
    }

    private static function send(array $b, array $d, string $draftKey): string {
        $key = $d['key'];
        $order = $d['order'];
        self::check(!self::changed($d['booking'],$b) && $order['location_id']===self::location()
            && $d['due']>=current_time('Y-m-d'),'Booking or due date changed. Review a new draft.');
        $date = $d['date'];
        Store::sync_event_bookings_to_rentals($date,$date);
        $entry = self::rental($b,$date);
        $customer = self::customer($b,$key);
        $order['customer_id'] = $customer;
        // Persist each step before proceeding so a timeout retries the same Square operation.
        $d['started'] = true;
        self::save($draftKey,$d);
        $o = isset($d['order_id']) ? Square::retrieve_orders([$d['order_id']])[0]
            : Square::request('POST','/v2/orders',['order'=>$order,'idempotency_key'=>$key.'-o'])['order'];
        $id = $o['id'];
        $d['order_id'] = $id;
        self::save($draftKey,$d);
        self::check($o['total_money']===$d['quote']['total_money'] && $o['total_tax_money']===$d['quote']['total_tax_money']
            && $o['reference_id']===$order['reference_id'] && $o['state']==='OPEN','Square pricing or order changed. Review in Square before proceeding.');
        $invoice = ['location_id'=>$order['location_id'],'order_id'=>$id,'primary_recipient'=>['customer_id'=>$customer],
            'title'=>'Newport Roxy Theater | Rental #'.$b['id'],'description'=>($d['waive']?'Complimentary theater rental. ':'').'Event date: '.$date,
            'sale_or_service_date'=>$date,'delivery_method'=>'EMAIL','accepted_payment_methods'=>['card'=>true],
            'payment_requests'=>[['request_type'=>'BALANCE','due_date'=>$d['due'],'automatic_payment_source'=>'NONE']]];
        $v = Square::request('POST','/v2/invoices',['idempotency_key'=>$key.'-i','invoice'=>$invoice])['invoice'];
        self::check(!empty($v['id']) && $v['status']==='DRAFT' && $v['order_id']===$id && strcasecmp($v['primary_recipient']['email_address'],$b['customer_email'])===0
            && $v['payment_requests'][0]['computed_amount_money']['amount']===$d['total'],'Verify the unsent Square draft and recipient.');
        $links = get_option(self::LINKS,[]);
        $links[$id] = ['invoice_id'=>$v['id'],'number'=>$v['invoice_number'],'entry_id'=>$entry,'booking'=>'booking:'.$b['id'],
            'date'=>$date,'reference'=>$order['reference_id'],'total_cents'=>$d['total'],'net_cents'=>$d['net'],'rental_cents'=>$d['rental'],
            'label'=>'Draft','status'=>'DRAFT','version'=>$v['version'],'key'=>$key,'email'=>$b['customer_email'],
            'replace'=>$d['replace'],'waive'=>$d['waive']];
        self::save(self::LINKS,$links);
        return $id;
    }

    private static function publish(string $id,array $b,array $d): void {
        $link = get_option(self::LINKS)[$id];
        self::check($link['key']===$d['key'] && !self::changed($d['booking'],$b),'Booking changed. Review the Square draft.');
        self::watch($id);
        $path = '/v2/invoices/'.rawurlencode($link['invoice_id']);
        $v = Square::request('GET',$path)['invoice'];
        if ($v['status']==='DRAFT') {
            self::check($v['version']===$link['version'] && $v['order_id']===$id && $v['delivery_method']==='EMAIL'
                && $v['payment_requests'][0]['computed_amount_money']['amount']===$link['total_cents']
                && strcasecmp($v['primary_recipient']['email_address'],$link['email'])===0,'Square draft changed. Review it directly in Square.');
            Square::request('POST',$path.'/publish',['version'=>$v['version'],'idempotency_key'=>$link['key'].'-p']);
        }
    }

    private static function watch(string $id): void {
        self::check(wp_next_scheduled(self::HOOK,[$id]) || wp_schedule_event(time()+900,'hourly',self::HOOK,[$id]),'Unable to schedule payment checks.');
    }

    private static function locked(callable $operation) {
        global $wpdb;
        $name = 'roxy_square_' . md5($wpdb->prefix);
        self::check((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$name))===1,'Square sync busy. Try again shortly.');
        try { return $operation(); }
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name)); }
    }

    public static function refresh(string $id): void {
        self::locked(static function() use ($id) {
            $links = get_option(self::LINKS,[]);
            $link = $links[$id];
            $bid = (int)substr($link['booking'],8);
            $b = roxy_eb_repo_get_booking($bid);
            $v = Square::request('GET','/v2/invoices/'.rawurlencode($link['invoice_id']))['invoice'];
            self::check($b && $v['order_id']===$id && $v['location_id']===self::location()
                && $v['sale_or_service_date']===$link['date'] && $v['payment_requests'][0]['computed_amount_money']['amount']===$link['total_cents']
                && count($v['payment_requests'])===1 && strcasecmp($v['primary_recipient']['email_address'],$b['customer_email'])===0
                && self::rental($b,$link['date'])===$link['entry_id'] && $b['status']!=='cancelled','Linked invoice or booking changed. Review in Square.');
            $state = $v['status'];
            if ($state==='DRAFT') return;
            $paid = $state==='PAID';
            $void = $state==='CANCELED';
            self::check($paid || $void || in_array($state,['UNPAID','PARTIALLY_PAID','PAYMENT_PENDING','SCHEDULED'],true),'Square invoice requires manual review: '.$state);
            $link['status'] = $state;
            $link['label'] = $paid ? 'Paid' : ($void ? 'Void' : ($state==='PARTIALLY_PAID'?'Partial':'Sent'));
            $links[$id] = $link;
            self::save(self::LINKS,$links);
            $updates = ['invoice_status'=>$paid?'paid':($void?'void':'sent')];
            if ($paid && $b['status']==='pending_invoice') $updates['status']='confirmed';
            if (isset($link['rental_cents']) && !$void && $b['invoice_status'] === 'pending') {
                if ($link['waive']) {
                    $updates['base_price']=0;
                    $updates['extra_price']=0;
                }
                if ($link['replace']) {
                    $updates += ['bulk_concessions_requested'=>0,'bulk_popcorn_qty'=>0,'bulk_soda_qty'=>0,'bulk_concessions_total'=>0];
                }
                $updates['total_price'] = (int)($link['rental_cents']/100)+(int)$b['pizza_total']
                    + ($link['replace'] ? 0 : (int)$b['bulk_concessions_total']);
            }
            if (array_diff_assoc($updates,$b)) {
                $updates['_roxy_expected_revision']=roxy_eb_booking_revision($b);
                $result=roxy_eb_repo_update_booking($bid,$updates);
                if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
            }
            Store::sync_event_bookings_to_rentals($link['date'],$link['date']);
            if ($paid && $link['net_cents']) {
                self::check(Square::retrieve_orders([$id])[0]['state']==='COMPLETED','Waiting for Square order completion.');
                Reporter::rebalance_concessions_for_date($link['date']);
            }
            if ($paid || $void) wp_clear_scheduled_hook(self::HOOK,[$id]);
            else self::watch($id);
        });
    }

    public static function handle(): void {
        $id = absint($_POST['booking_id'] ?? 0);
        if (!$id || !roxy_suite_user_can_access_admin() || !current_user_can('manage_woocommerce')) wp_die('Access denied.');
        check_admin_referer('roxy_square_'.$id);
        $args = ['page'=>'roxy-event-booking','roxy_eb_action'=>'edit','booking_id'=>$id,'square'=>1];
        if (!empty($_POST['show_archived'])) $args['show_archived']=1;
        try {
            $refresh = self::locked(static function() use ($id) {
                $b = roxy_eb_repo_get_booking($id);
                self::check($b && self::visible($b),'This booking is not eligible for Square billing.');
                $link = self::linked($id);
                $action = $_POST['operation'] ?? '';
                if ($action==='refresh' && $link) return $link['order'];
                $key = 'roxy_square_preview_'.$id;
                $d = get_option($key,[]);
                self::check(!$link || ($action==='send' && ($link['status'] ?? '')==='DRAFT' && isset($link['key'])),'Invoice already linked.');
                self::check(!in_array($b['invoice_status'],['paid','sent','void'],true)
                    && in_array($b['status'],['confirmed','pending_invoice'],true),'Check payment status before invoicing.');
                if ($action==='preview' || $action==='discard') {
                    self::check(empty($d['started']),'An invoice request has already started.');
                    if ($action==='preview') {
                        self::check(hash_equals(roxy_eb_booking_revision($b),$_POST['revision']??''),'Booking changed. Reload first.');
                        self::save($key,self::draft($b,wp_unslash($_POST)));
                    } else delete_option($key);
                    return null;
                }
                self::check($action==='send' && $d && hash_equals($d['key'],$_POST['preview']??''),'Refresh the invoice preview.');
                $order = $link['order'] ?? self::send($b,$d,$key);
                self::publish($order,roxy_eb_repo_get_booking($id),$d);
                delete_option($key);
                return $order;
            });
            if ($refresh) self::refresh($refresh);
        } catch (Throwable $e) {
            set_transient('roxy_sq_error_'.get_current_user_id().'_'.$id,$e->getMessage(),120);
        }
        wp_safe_redirect(add_query_arg($args,admin_url('admin.php')).'#square-invoice');
        exit;
    }

    public static function panel(array $b): void {
        if (!self::visible($b)) return;
        $id = (int)$b['id'];
        $link = self::linked($id);
        $draft = get_option('roxy_square_preview_'.$id,[]);
        $errKey = 'roxy_sq_error_'.get_current_user_id().'_'.$id;
        $error = get_transient($errKey);
        if ($error) delete_transient($errKey);
        $money = static fn($c)=>'$'.number_format($c/100,2);
        $url = add_query_arg('square',1).'#square-invoice';
        ?>
        <section id="square-invoice" class="card" style="max-width:980px;padding:16px;scroll-margin-top:45px">
          <h2>Square invoice <?php echo $link ? '#'.esc_html($link['number']) : ''; ?></h2>
          <?php if ($error): ?><p class="notice notice-error"><?php echo esc_html($error); ?></p><?php endif; ?>
          <p><?php echo esc_html(trim($b['customer_first_name'].' '.$b['customer_last_name']).' | '.$b['customer_email'].' | '.substr($b['reserved_start_at'],0,10)); ?></p>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <?php wp_nonce_field('roxy_square_'.$id); ?>
          <input type="hidden" name="action" value="roxy_eb_square_invoice">
          <input type="hidden" name="booking_id" value="<?php echo $id; ?>">
          <input type="hidden" name="show_archived" value="<?php echo (int)!empty($_GET['show_archived']); ?>">
          <?php if ($link && (!$draft || ($link['status']??'')!=='DRAFT')): ?>
            <p><strong><?php echo esc_html(($link['label']??'Linked').' | '.$money($link['total_cents'])); ?></strong>
            <?php if (wp_next_scheduled(self::HOOK,[$link['order']])) echo ' | Automatic payment checks active'; ?></p>
            <button class="button" name="operation" value="refresh">Refresh from Square</button>
          <?php elseif (in_array($b['invoice_status'],['paid','sent','void'],true)): ?>
            <p>Existing invoice: <?php echo esc_html($b['invoice_status']); ?></p>
          <?php elseif ($draft): ?>
            <p>Draft | Due <?php echo esc_html($draft['due']); ?><?php if ($draft['waive']) echo ' | Complimentary rental'; ?></p>
            <table class="widefat striped"><thead><tr><th>Item</th><th>Quantity</th><th>Amount</th></tr></thead><tbody>
            <?php foreach ($draft['quote']['line_items'] as $line): ?>
              <tr><td><?php echo esc_html(trim($line['name'].' '.($line['variation_name']??''))); ?></td><td><?php echo esc_html($line['quantity']); ?></td><td><?php echo esc_html($money($line['total_money']['amount'])); ?></td></tr>
            <?php endforeach; ?></tbody></table>
            <p><strong>Total <?php echo esc_html($money($draft['total'])); ?></strong> including <?php echo esc_html($money($draft['quote']['total_tax_money']['amount'])); ?> tax</p>
            <input type="hidden" name="preview" value="<?php echo esc_attr($draft['key']); ?>">
            <button class="button button-primary" name="operation" value="send" onclick="return confirm('Send this invoice through Square?')">Send Square invoice</button>
            <?php if (empty($draft['started'])): ?><button class="button" name="operation" value="discard">Discard draft</button><?php endif; ?>
          <?php elseif (empty($_GET['square'])): ?>
            <a class="button" href="<?php echo esc_url($url); ?>">Prepare Square invoice</a>
          <?php else: ?>
            <input type="hidden" name="revision" value="<?php echo esc_attr(roxy_eb_booking_revision($b)); ?>">
            <p>Rental: <?php echo esc_html($money(($b['base_price']+$b['extra_price'])*100)); ?> &nbsp;
            <label><input type="checkbox" name="waive" value="1"> Complimentary rental</label></p>
            <p>Pizza: <?php echo esc_html($money($b['pizza_total']*100)); ?> | Other charges: <?php echo esc_html($money($b['special_charge_total']*100)); ?></p>
            <?php if ($b['bulk_concessions_total']): ?><p><label><input type="checkbox" name="replace" value="1"> Replace <?php echo esc_html($money($b['bulk_concessions_total']*100)); ?> bulk estimate with actual items</label></p><?php endif; ?>
            <p><label>Due date <input type="date" name="due" required min="<?php echo esc_attr(current_time('Y-m-d')); ?>" value="<?php echo esc_attr(max(current_time('Y-m-d'),substr($b['reserved_start_at'],0,10))); ?>"></label></p>
            <?php try { $menu=self::catalog(); ?>
            <h3>Concessions</h3>
            <input type="search" placeholder="Find item" aria-label="Find item" oninput="for (const el of this.nextElementSibling.children) el.hidden=!el.textContent.toLowerCase().includes(this.value.toLowerCase())">
            <div style="max-height:260px;overflow:auto;margin:10px 0">
            <?php foreach ($menu as $code=>$item):
                if (($b['pizza_total'] && $item['name']==='Food / Pizza') || ($b['bulk_concessions_total'] && $item['name']==='Bulk Item / Regular')) continue; ?>
            <div style="padding:4px"><label><input style="width:78px" type="number" name="qty[<?php echo esc_attr($code); ?>]" min="0" max="999" placeholder="0"> <?php echo esc_html($item['name'].' | '.$money($item['price'])); ?></label></div>
            <?php endforeach; ?></div>
            <button class="button button-primary" name="operation" value="preview">Create draft</button>
            <?php } catch (Throwable $e) { echo '<p>'.esc_html($e->getMessage()).'</p>'; } ?>
          <?php endif; ?>
          </form>
        </section>
        <?php
    }
}
add_action('admin_post_roxy_eb_square_invoice',[Roxy_EB_Square::class,'handle']);
