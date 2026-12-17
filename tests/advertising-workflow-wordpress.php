<?php
/**
 * Installed WordPress integration checks for the advertising workflow.
 * Run with wp eval-file after the advertising module and WooCommerce are loaded.
 * All fixtures are private, mail is intercepted, and only fixture records are removed.
 */
if (!defined('WP_CLI') || !WP_CLI) exit(1);

if (!class_exists('RoxyAdvertising\\Module') || !class_exists('WooCommerce')) {
    throw new RuntimeException('Load the advertising module and WooCommerce before this fixture.');
}

$admins = get_users(['role'=>'administrator','number'=>1,'orderby'=>'ID','order'=>'ASC','fields'=>'ID']);
if (!$admins) throw new RuntimeException('An existing administrator account is required.');
$admin_id = (int)$admins[0];
$other_users = get_users(['exclude'=>[$admin_id],'number'=>1,'orderby'=>'ID','order'=>'ASC','fields'=>'ID']);
$other_user_id = $other_users ? (int)$other_users[0] : 0;
$previous_user = get_current_user_id();
wp_set_current_user($admin_id);
if (!current_user_can('manage_options')) {
    wp_set_current_user($previous_user);
    throw new RuntimeException('The first administrator account must manage options.');
}

$store = 'RoxyAdvertising\\Store';
$module = 'RoxyAdvertising\\Module';
$billing = 'RoxyAdvertising\\Billing';
$portal = 'RoxyAdvertising\\Portal';
$admin = 'RoxyAdvertising\\Admin';
if (!post_type_exists('roxy_advertiser') || !post_type_exists('roxy_ad_campaign')
    || !post_type_exists('roxy_ad_agreement') || !post_type_exists('roxy_ad_activity')) {
    $store::register();
}
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    ++$checks;
};
$throws = static function (callable $call, string $label) use ($assert): void {
    try { $call(); } catch (Throwable $e) { $assert(true,$label); return; }
    $assert(false,$label);
};

$created_posts = [];
$post_types = ['roxy_advertiser','roxy_ad_campaign','roxy_ad_agreement','roxy_ad_activity'];
$post_hooks = [];
foreach ($post_types as $type) {
    $hook = static function ($post_id, $post, $update) use (&$created_posts, $type): void {
        if (!$update && $post instanceof WP_Post && $post->post_type === $type) $created_posts[(int)$post_id] = true;
    };
    $post_hooks[$type] = $hook;
    add_action('save_post_'.$type,$hook,10,3);
}

$mail_calls = [];
$mail_filter = static function ($pre, $atts) use (&$mail_calls) {
    $mail_calls[] = ['to'=>$atts['to']??'','subject'=>$atts['subject']??''];
    return true;
};
add_filter('pre_wp_mail',$mail_filter,PHP_INT_MAX,2);

$settings_key = 'roxy_advertising_settings';
$local_settings = $module::settings();
$settings_filter = static function ($pre) use (&$local_settings) { return $local_settings; };
add_filter('pre_option_'.$settings_key,$settings_filter,10,1);
$had_tab = array_key_exists('tab',$_GET);
$old_tab = $_GET['tab'] ?? null;
$fixture_ids = ['advertisers'=>[],'campaigns'=>[],'agreements'=>[]];
$fixture_token = 'wp-test-'.strtolower(wp_generate_uuid4());
$month_start = current_datetime()->modify('first day of this month')->format('Y-m-01');
$month_end = current_datetime()->modify('last day of this month')->format('Y-m-t');
$next_month = current_datetime()->modify('first day of next month')->format('Y-m-01');
$due_date = current_datetime()->modify('+20 days')->format('Y-m-d');

try {
    $report_args = [(int)substr($month_start,0,4),(int)substr($month_start,5,2),(int)substr($month_end,0,4),(int)substr($month_end,5,2)];
    $local_settings['report_source']='managed';
    $local_settings['report_copy_emails']='';
    $baseline_recipients=$module::report_recipients([],...$report_args);
    $local_settings['report_source']='legacy';
    $manager_email = 'advertising-manager-'.$fixture_token.'@example.invalid';
    $primary_id = $store::save('advertiser',[
        'name'=>'WP Advertising Fixture '.$fixture_token,'stage'=>'active','contact'=>'Fixture Contact',
        'email'=>'advertiser-'.$fixture_token.'@example.invalid','email_cc'=>'copy-'.$fixture_token.'@example.invalid',
        'user_id'=>$admin_id,'report_enabled'=>1,'source_key'=>$fixture_token.'-primary',
    ]);
    $fixture_ids['advertisers'][] = $primary_id;
    $campaign_id = $store::save('campaign',[
        'name'=>'WP Advertising Campaign '.$fixture_token,'advertiser_id'=>$primary_id,'status'=>'active',
        'start_date'=>$month_start,'end_date'=>$month_end,'seconds'=>15,'total'=>'125.50','billing_type'=>'cash',
        'cadence'=>'monthly','installment'=>'125.50','placement'=>'pre-show','frequency'=>'daily',
        'creative_status'=>'approved','review_required'=>0,
    ]);
    $fixture_ids['campaigns'][] = $campaign_id;

    $saved_campaign = $store::get($campaign_id,'campaign');
    $assert($saved_campaign['total']==='125.50' && $saved_campaign['start_date']===$month_start && $saved_campaign['end_date']===$month_end,
        'campaign save normalizes money and preserves whole valid dates');
    $throws(static fn()=>$store::save('campaign',[
        'name'=>'Bad date '.$fixture_token,'advertiser_id'=>$primary_id,'status'=>'draft','start_date'=>'2026-02-30','end_date'=>'2026-03-01',
    ]),'campaign save rejects impossible calendar dates');
    $throws(static fn()=>$store::save('campaign',[
        'name'=>'Negative money '.$fixture_token,'advertiser_id'=>$primary_id,'status'=>'draft','total'=>'-1.00',
    ]),'campaign save rejects negative money');
    $throws(static fn()=>$store::save('campaign',array_merge($saved_campaign,['name'=>'Stale '.$fixture_token,'expected_modified'=>'stale-version']),$campaign_id),
        'campaign save rejects a stale optimistic version');

    $import_payload = ['advertisers'=>[[
        'name'=>'Imported '.$fixture_token,'email'=>'import-'.$fixture_token.'@example.invalid','source_key'=>$fixture_token.'-import-advertiser',
        'campaigns'=>[[
            'source_key'=>$fixture_token.'-import-campaign','name'=>'Imported campaign '.$fixture_token,'start_date'=>$month_start,
            'end_date'=>$month_end,'total'=>'20.00','billing_type'=>'cash','cadence'=>'one_time',
        ]],
    ]]];
    $first_import = $store::import($import_payload);
    $second_import = $store::import($import_payload);
    $assert($first_import['advertisers']===1 && $first_import['campaigns']===1 && $second_import['advertisers']===0 && $second_import['campaigns']===0,
        'source import is idempotent for advertiser and campaign keys');

    $report_args = [(int)substr($month_start,0,4),(int)substr($month_start,5,2),(int)substr($month_end,0,4),(int)substr($month_end,5,2)];
    $legacy_recipients = ['legacy@example.invalid','legacy-copy@example.invalid'];
    $assert($module::report_recipients($legacy_recipients,...$report_args)===$legacy_recipients,
        'legacy report source returns the legacy recipient list unchanged');
    $local_settings['report_source']='managed';
    $local_settings['manager_email']=$manager_email;
    $eligible = $module::report_recipients(['legacy@example.invalid'],...$report_args);
    $assert(count(array_diff($eligible,$baseline_recipients))===2 && in_array('advertiser-'.$fixture_token.'@example.invalid',$eligible,true),
        'managed report recipients include opt-in advertisers with overlapping campaign dates');
    $copy_email='internal-'.$fixture_token.'@example.invalid';
    $local_settings['report_copy_emails']=$copy_email.', '.strtoupper($copy_email).', advertiser-'.$fixture_token.'@example.invalid';
    $with_copies=$module::report_recipients([],...$report_args);
    $assert(count(array_diff($with_copies,$baseline_recipients))===3 && in_array($copy_email,$with_copies,true),'monthly copies remain separate and are deduplicated across copy/client lists');
    $local_settings['report_copy_emails']='';

    $inactive_id = $store::save('advertiser',['name'=>'Inactive '.$fixture_token,'email'=>'inactive-'.$fixture_token.'@example.invalid','stage'=>'inactive','report_enabled'=>1]);
    $fixture_ids['advertisers'][]=$inactive_id;
    $store::save('campaign',['name'=>'Inactive campaign '.$fixture_token,'advertiser_id'=>$inactive_id,'status'=>'active','start_date'=>$month_start,'end_date'=>$month_end,'billing_type'=>'cash']);
    $no_optin_id = $store::save('advertiser',['name'=>'Opt-out '.$fixture_token,'email'=>'optout-'.$fixture_token.'@example.invalid','stage'=>'active','report_enabled'=>0]);
    $fixture_ids['advertisers'][]=$no_optin_id;
    $store::save('campaign',['name'=>'Opt-out campaign '.$fixture_token,'advertiser_id'=>$no_optin_id,'status'=>'active','start_date'=>$month_start,'end_date'=>$month_end,'billing_type'=>'cash']);
    $outside_id = $store::save('advertiser',['name'=>'Outside dates '.$fixture_token,'email'=>'outside-'.$fixture_token.'@example.invalid','stage'=>'active','report_enabled'=>1]);
    $fixture_ids['advertisers'][]=$outside_id;
    $outside_start = current_datetime()->modify('first day of last month')->format('Y-m-01');
    $outside_end = current_datetime()->modify('last day of last month')->format('Y-m-t');
    $store::save('campaign',['name'=>'Outside dates campaign '.$fixture_token,'advertiser_id'=>$outside_id,'status'=>'ended','start_date'=>$outside_start,'end_date'=>$outside_end,'billing_type'=>'cash']);
    $review_ad_id = $store::save('advertiser',['name'=>'Review '.$fixture_token,'email'=>'review-'.$fixture_token.'@example.invalid','stage'=>'active','report_enabled'=>1]);
    $fixture_ids['advertisers'][]=$review_ad_id;
    $review_campaign_id = $store::save('campaign',['name'=>'Review campaign '.$fixture_token,'advertiser_id'=>$review_ad_id,'status'=>'draft','start_date'=>$month_start,'end_date'=>$month_end,'billing_type'=>'cash']);
    $store::transition($review_campaign_id,['status'=>'active','review_required'=>1]);
    $fixture_ids['campaigns'][]=$review_campaign_id;
    $eligible_after_exclusions = $module::report_recipients([], (int)substr($month_start,0,4),(int)substr($month_start,5,2),(int)substr($month_end,0,4),(int)substr($month_end,5,2));
    $assert(count(array_diff($eligible_after_exclusions,$baseline_recipients))===2 && !in_array('inactive-'.$fixture_token.'@example.invalid',$eligible_after_exclusions,true)
        && !in_array('optout-'.$fixture_token.'@example.invalid',$eligible_after_exclusions,true)
        && !in_array('review-'.$fixture_token.'@example.invalid',$eligible_after_exclusions,true)
        && !in_array('outside-'.$fixture_token.'@example.invalid',$eligible_after_exclusions,true),
        'managed reports exclude inactive, non-opt-in, review-required, and date-nonoverlapping advertisers');
    $ongoing_id=$store::save('campaign',['name'=>'Ongoing trade '.$fixture_token,'advertiser_id'=>$primary_id,'status'=>'active','ongoing'=>1,'ongoing_confirmed_on'=>$month_start,'billing_type'=>'trade']);
    $fixture_ids['campaigns'][]=$ongoing_id;
    $ongoing=$store::get($ongoing_id,'campaign');
    $assert($ongoing['status']==='active' && !$ongoing['start_date'] && !$ongoing['end_date'],'ongoing trade is active without a contract or invented dates');
    $assert($module::campaign_in_period($ongoing,$month_start,$month_end),'ongoing ad is eligible from its confirmation month');
    $historical=(new DateTimeImmutable($month_start))->modify('-1 month');
    $assert(!$module::campaign_in_period($ongoing,$historical->format('Y-m-01'),$historical->format('Y-m-t')),'undated trade does not invent historical report activity');
    $assert(!$module::campaign_in_period(array_merge($ongoing,['status'=>'ended']),$month_start,$month_end),'ended ongoing ad is excluded');
    $throws(static fn()=>$store::save('campaign',array_merge($ongoing,['end_date'=>$month_end]),$ongoing_id),'ongoing and a fixed end date cannot conflict');
    $throws(static fn()=>$store::save('campaign',['name'=>'Missing dates '.$fixture_token,'advertiser_id'=>$primary_id,'status'=>'active']),'ordinary active campaigns still require dates');

    $unlinked_id = $store::save('advertiser',['name'=>'Second account '.$fixture_token,'email'=>'second-'.$fixture_token.'@example.invalid','user_id'=>$other_user_id]);
    $fixture_ids['advertisers'][]=$unlinked_id;
    $assert(!$portal::owns($unlinked_id,$admin_id),'second advertiser is isolated from the administrator account');
    $throws(static fn()=>$store::save('agreement',[
        'name'=>'Mismatched agreement '.$fixture_token,'advertiser_id'=>$unlinked_id,'campaign_id'=>$campaign_id,'terms'=>'Wrong advertiser.',
    ]),'agreement save rejects a campaign belonging to another advertiser');

    $before_offer=$store::get($campaign_id,'campaign');
    $store::save('campaign',array_merge($before_offer,['status'=>'draft','expected_modified'=>$before_offer['modified']]),$campaign_id);
    $agreement_id = $store::save('agreement',[
        'name'=>'Agreement '.$fixture_token,'advertiser_id'=>$primary_id,'campaign_id'=>$campaign_id,
        'terms'=>'Fixture terms are preserved. '.$fixture_token,
    ]);
    $fixture_ids['agreements'][]=$agreement_id;
    $module::offer($agreement_id);
    $offered = $store::get($agreement_id,'agreement');
    $assert($offered['status']==='offered' && isset($offered['snapshot_hash']) && $offered['snapshot']['campaign']['total']==='125.50',
        'offering an agreement stores a locked campaign and terms snapshot');
    ob_start(); $portal::render(); $portal_html=ob_get_clean();
    $assert(str_contains($portal_html,'Fixture terms are preserved.') && str_contains($portal_html,'Accept agreement'),
        'customer portal renders the offered agreement and acceptance form');
    $assert(!str_contains($portal_html,'Second account '.$fixture_token), 'portal does not render another advertiser account');
    $document=$portal::agreement_document($offered);
    $assert(str_contains($document,$offered['snapshot_hash']) && str_contains($document,'125.50'),
        'printable agreement includes the offered terms, price and snapshot reference');
    $throws(static fn()=>$store::save('agreement',array_merge($offered,['terms'=>'tampered']),$agreement_id),
        'offered agreement cannot be edited');
    $throws(static fn()=>$module::accept($agreement_id,$other_user_id,'Wrong Customer'),
        'agreement acceptance rejects an account without advertiser ownership');
    $module::accept($agreement_id,$admin_id,'Fixture Signer');
    $assert($store::get($agreement_id,'agreement')['status']==='accepted' && $store::get($campaign_id,'campaign')['status']==='pending_approval',
        'valid acceptance waits for staff approval without activating the campaign');
    $accepted = $store::get($agreement_id,'agreement');
    $throws(static fn()=>$store::save('agreement',array_merge($accepted,['terms'=>'changed after acceptance']),$agreement_id),
        'accepted agreement cannot be edited');
    $noted=$store::get($campaign_id,'campaign');
    $store::save('campaign',array_merge($noted,['notes'=>'Internal note does not change agreed terms.','expected_modified'=>$noted['modified']]),$campaign_id);
    $module::approve($agreement_id);
    $assert($store::get($agreement_id,'agreement')['status']==='approved' && $store::get($campaign_id,'campaign')['status']==='scheduled',
        'staff approval schedules the campaign');
    $throws(static fn()=>$module::approve($agreement_id),'duplicate agreement approval is rejected');

    $snapshot_campaign_id = $store::save('campaign',['name'=>'Snapshot change campaign '.$fixture_token,'advertiser_id'=>$primary_id,
        'status'=>'active','start_date'=>$month_start,'end_date'=>$month_end,'billing_type'=>'cash','cadence'=>'one_time','total'=>'30.00']);
    $fixture_ids['campaigns'][]=$snapshot_campaign_id;
    $snapshot_agreement_id = $store::save('agreement',['name'=>'Snapshot change agreement '.$fixture_token,'advertiser_id'=>$primary_id,
        'campaign_id'=>$snapshot_campaign_id,'terms'=>'Terms for snapshot verification.']);
    $fixture_ids['agreements'][]=$snapshot_agreement_id;
    $module::offer($snapshot_agreement_id);
    $module::accept($snapshot_agreement_id,$admin_id,'Fixture Signer');
    $snapshot_campaign = $store::get($snapshot_campaign_id,'campaign');
    $store::save('campaign',array_merge($snapshot_campaign,['total'=>'31.00','expected_modified'=>$snapshot_campaign['modified']]),$snapshot_campaign_id);
    $throws(static fn()=>$module::approve($snapshot_agreement_id),'approval rejects a price changed after agreement acceptance');

    $assert($portal::owns($primary_id,$admin_id) && !$portal::owns($primary_id,0) && !$portal::owns($primary_id,$other_user_id),
        'customer portal ownership is isolated by advertiser account');

    // Exercise legacy WooCommerce order queries against installed data before creating an invoice.
    $global_orders_before = $billing::orders();
    $scoped_orders_before = $billing::orders($primary_id);
    $scoped_before_valid = true;
    foreach ($scoped_orders_before as $existing_order) {
        if ((int)$existing_order->get_meta('_roxy_advertiser_id') !== $primary_id) $scoped_before_valid=false;
    }
    $global_before_valid = true;
    foreach ($global_orders_before as $existing_order) {
        if ((int)$existing_order->get_meta('_roxy_advertiser_id') < 1) $global_before_valid=false;
    }
    $assert($scoped_before_valid,'advertiser-scoped billing query returns only orders with matching advertiser metadata');
    $assert($global_before_valid,'global billing query excludes orders without advertising advertiser metadata');

    $emails_before_create=count($mail_calls);
    $order_id=$billing::create($campaign_id,$month_start,'125.50','Fixture advertising invoice '.$fixture_token,$due_date);
    $order=wc_get_order($order_id);
    $items=$order?$order->get_items('fee'):[];
    $fee=$items?reset($items):null;
    $assert($order && $order->get_status()==='pending' && $order->get_total()==='125.50' && $fee && $fee->get_tax_status()==='none'
        && count($mail_calls)===$emails_before_create,'billing creates a pending no-tax invoice without sending email');
    $scoped_after_create = $billing::orders($primary_id);
    $scoped_after_valid = true;
    $fixture_invoice_found = false;
    foreach ($scoped_after_create as $listed_order) {
        if ((int)$listed_order->get_meta('_roxy_advertiser_id') !== $primary_id) $scoped_after_valid=false;
        if ((int)$listed_order->get_id() === $order_id) $fixture_invoice_found=true;
    }
    $global_after_create_valid = true;
    foreach ($billing::orders() as $listed_order) {
        if ((int)$listed_order->get_meta('_roxy_advertiser_id') < 1) $global_after_create_valid=false;
    }
    $assert($fixture_invoice_found && $scoped_after_valid,'advertiser-scoped billing query finds the fixture invoice and matches its advertiser metadata');
    $assert($global_after_create_valid,'global billing query continues to exclude unrelated orders after invoice creation');
    $same_month_date = (new DateTimeImmutable($month_start))->modify('+10 days')->format('Y-m-d');
    $throws(static fn()=>$billing::create($campaign_id,$same_month_date,'125.50','Duplicate period '.$fixture_token,$due_date),
        'monthly invoice duplicate guard treats different dates in the same month as one period');
    // Monthly billing keys advance at the first day of the next calendar month.
    $monthly_campaign = $store::get($campaign_id,'campaign');
    $assert($billing::period_key($monthly_campaign,$month_end)!==$billing::period_key($monthly_campaign,$next_month),
        'monthly billing period key changes across the month boundary');
    $assert($billing::period_key(array_merge($saved_campaign,['id'=>$campaign_id,'cadence'=>'one_time']),$month_start)
        ===$billing::period_key(array_merge($saved_campaign,['id'=>$campaign_id,'cadence'=>'one_time']),$next_month),
        'one-time billing period keys stay constant across dates');
    $trade_id=$store::save('campaign',['name'=>'Trade campaign '.$fixture_token,'advertiser_id'=>$primary_id,'status'=>'active',
        'start_date'=>$month_start,'end_date'=>$month_end,'billing_type'=>'trade','cadence'=>'monthly','total'=>'50.00']);
    $fixture_ids['campaigns'][]=$trade_id;
    $throws(static fn()=>$billing::create($trade_id,$month_start,'50.00','Trade invoice '.$fixture_token,$due_date),
        'trade campaign cannot create a cash invoice');
    $paid=$store::get($campaign_id,'campaign');
    $store::save('campaign',array_merge($paid,['paid_through'=>$month_end,'expected_modified'=>$paid['modified']]),$campaign_id);
    try { $billing::create($campaign_id,$month_start,'125.50','Already paid',$due_date); $assert(false,'paid-through invoice must be rejected'); }
    catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'paid through'),'confirmed paid-through balance blocks duplicate billing before invoice creation'); }
    $paid=$store::get($campaign_id,'campaign');
    $store::save('campaign',array_merge($paid,['paid_through'=>'','billing_current_as_of'=>$month_start,'expected_modified'=>$paid['modified']]),$campaign_id);
    try { $billing::create($campaign_id,$month_start,'125.50','Current month paid',$due_date); $assert(false,'current month must be rejected'); }
    catch (RuntimeException $e) { $assert(str_contains($e->getMessage(),'up to date'),'current monthly payment confirmation blocks rebilling the same month'); }
    $billing::assert_unpaid_period($store::get($campaign_id,'campaign'),$next_month);
    $assert(true,'next unpaid monthly period remains eligible');
    $billing::send($order_id);
    $assert(count($mail_calls)===$emails_before_create+1,'invoice send reaches WordPress mail exactly once');
    $throws(static fn()=>$billing::send($order_id),'repeat invoice send is blocked after the first attempt');
    $assert(count($mail_calls)===$emails_before_create+1,'blocked repeat invoice send does not call mail again');

    foreach (['dashboard','advertisers','campaigns','agreements','billing','outreach','settings'] as $tab) {
        $_GET['tab']=$tab;
        ob_start();
        set_error_handler(static function ($severity,$message,$file,$line) {
            if (!(error_reporting() & $severity)) return false;
            throw new ErrorException($message,0,$severity,$file,$line);
        });
        try { $admin::render(); $html=ob_get_contents(); }
        finally { restore_error_handler(); ob_end_clean(); }
        $assert(is_string($html) && str_contains($html,'Roxy Advertising') && str_contains($html,'nav-tab-wrapper'),
            'admin '.$tab.' tab renders without PHP warnings');
    }

} finally {
    foreach ($post_types as $type) remove_action('save_post_'.$type,$post_hooks[$type],10);
    if ($had_tab) $_GET['tab']=$old_tab; else unset($_GET['tab']);

    $cleanup_errors = [];
    try {
        // Use the module query and verify both identifiers before deleting any order.
        foreach ($fixture_ids['advertisers'] as $advertiser_id) {
            try {
                foreach ($billing::orders($advertiser_id) as $order) {
                    $order_advertiser=(int)$order->get_meta('_roxy_advertiser_id');
                    $order_campaign=(int)$order->get_meta('_roxy_ad_campaign_id');
                    if ($order_advertiser===$advertiser_id && in_array($order_campaign,$fixture_ids['campaigns'],true)) $order->delete(true);
                }
            } catch (Throwable $e) { $cleanup_errors[]='invoice lookup for advertiser '.$advertiser_id.': '.$e->getMessage(); }
        }
        foreach (array_keys($created_posts) as $id) {
            try {
                $post=get_post($id);
                if ($post && in_array($post->post_type,$post_types,true)) wp_delete_post((int)$id,true);
            } catch (Throwable $e) { $cleanup_errors[]='post '.$id.': '.$e->getMessage(); }
        }
    } finally {
        remove_filter('pre_option_'.$settings_key,$settings_filter,10);
        wp_set_current_user($previous_user);
        // Keep all email delivery intercepted through fixture teardown.
        remove_filter('pre_wp_mail',$mail_filter,PHP_INT_MAX);
    }
    if ($cleanup_errors) throw new RuntimeException('Fixture cleanup failed: '.implode('; ',$cleanup_errors));
}
echo wp_json_encode(['result'=>'ok','checks'=>$checks,'emails_intercepted'=>count($mail_calls)]).PHP_EOL;
