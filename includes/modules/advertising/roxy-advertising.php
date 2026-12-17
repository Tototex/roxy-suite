<?php
namespace RoxyAdvertising;
if (!defined('ABSPATH')) exit;
foreach (['store','billing','portal','admin','email','agreement-pdf'] as $file) require_once __DIR__.'/includes/class-roxy-advertising-'.$file.'.php';

final class Module {
    public static function init(): void {
        add_action('init',[Store::class,'register']);
        add_action('admin_post_roxy_advertising_action',[self::class,'handle_action']);
        add_action('admin_post_roxy_advertising_pdf_preview',[AgreementPdf::class,'preview']);
        add_action('roxy_advertising_daily',[self::class,'daily']);
        add_filter('roxy_grosses_advertiser_recipients',[self::class,'report_recipients'],10,5);
        add_action('roxy_grosses_advertiser_sent',[self::class,'report_sent'],10,3);
        add_action('woocommerce_order_status_changed',[Billing::class,'status_changed'],10,4);
        add_action('init',static function (): void {
            if (!wp_next_scheduled('roxy_advertising_daily')) wp_schedule_event(time()+300,'daily','roxy_advertising_daily');
        });
        Admin::init(); Portal::init(); Email::init();
    }

    public static function settings(): array {
        $saved=get_option('roxy_advertising_settings',[]);
        return array_merge(['report_source'=>'legacy','manager_email'=>get_option('admin_email'),
            'reminder_days'=>'60,30,14','outreach_enabled'=>0,'contract_template'=>'','public_page_id'=>0,'report_copy_emails'=>'',
            'sender_email'=>'','sender_name'=>'','reply_to_email'=>'','sender_enabled'=>0], is_array($saved)?$saved:[]);
    }

    public static function handle_action(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Staff access required.', '', ['response'=>403]);
        check_admin_referer('roxy_advertising_action');
        $p=wp_unslash($_POST); $task=sanitize_key((string)($p['task']??''));
        $tab='dashboard';
        try {
            if (in_array($task,['save_advertiser','save_campaign','save_agreement'],true)) {
                $kind=substr($task,5); $data=$p;
                foreach (['report_enabled','trade_fulfilled','ongoing'] as $key) $data[$key]=empty($p[$key])?0:1;
                if ($kind==='advertiser') {
                    if (!empty($p['unlink_account'])) $data['user_id']=0;
                    elseif (trim((string)($p['account_email']??''))!=='') {
                        $account=get_user_by('email',sanitize_email((string)$p['account_email']));
                        if (!$account) throw new \RuntimeException('That customer login does not exist. Create the website account under Users first, then link it here.');
                        $data['user_id']=(int)$account->ID;
                    }
                }
                if ($kind==='campaign') $data['review_required']=0;
                $id=Store::save($kind,$data,absint($p['id']??0));
                $tab=['advertiser'=>'advertisers','campaign'=>'campaigns','agreement'=>'agreements'][$kind];
                $message='Saved.';
                if ($kind==='agreement') {
                    wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>$tab,'id'=>$id,'notice'=>'Draft saved.'],admin_url('admin.php'))); exit;
                }
            } elseif ($task==='save_settings') {
                if (!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) throw new \RuntimeException('Billing settings require store management access.');
                $email=trim((string)($p['manager_email']??''));
                if (!is_email($email)) throw new \RuntimeException('Enter the manager email address.');
                $copies=self::email_list((string)($p['report_copy_emails']??''));
                $identity=Email::validate_settings($p);
                $days=array_unique(array_map('absint',explode(',',(string)($p['reminder_days']??''))));
                $days=array_filter($days,static fn($n)=>$n>0 && $n<=365);
                update_option('roxy_advertising_settings',[
                    'report_source'=>($p['report_source']??'')==='managed'?'managed':'legacy',
                    'manager_email'=>sanitize_email($email),'reminder_days'=>implode(',',$days),
                    'outreach_enabled'=>empty($p['outreach_enabled'])?0:1,
                    'contract_template'=>sanitize_textarea_field((string)($p['contract_template']??'')),
                    'public_page_id'=>absint($p['public_page_id']??0),
                    'report_copy_emails'=>implode(', ',$copies),
                    'sender_email'=>$identity['sender_email'],'sender_name'=>$identity['sender_name'],
                    'reply_to_email'=>$identity['reply_to_email'],
                    'sender_enabled'=>empty($p['sender_enabled'])?0:1,
                ],false);
                $tab='settings'; $message='Settings saved.';
            } elseif ($task==='create_invoice') {
                $id=Billing::create(absint($p['campaign_id']??0),(string)($p['period']??''),(string)($p['amount']??''),(string)($p['label']??''),(string)($p['due_date']??''));
                $tab='billing'; $message='Invoice #'.$id.' created for review.';
            } elseif ($task==='send_invoice') {
                Billing::send(absint($p['order_id']??$p['id']??0)); $tab='billing'; $message='Invoice accepted by WooCommerce for sending.';
            } elseif ($task==='offer_agreement') {
                self::offer(absint($p['id']??0)); $tab='agreements'; $message='Agreement offered in the customer portal. No email was sent.';
            } elseif ($task==='approve_agreement') {
                self::approve(absint($p['id']??0)); $tab='agreements'; $message='Accepted agreement approved and campaign scheduled.';
            } elseif ($task==='save_message_draft') {
                $id=absint($p['advertiser_id']??0);
                Store::save_outreach_draft($id,(string)($p['kind']??''),(string)($p['subject']??''),(string)($p['body']??''),(string)($p['draft_modified']??''));
                wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>'outreach','advertiser_id'=>$id,'notice'=>'Draft saved. No email sent.'],admin_url('admin.php'))); exit;
            } elseif ($task==='send_message') {
                self::send_message(absint($p['advertiser_id']??0),(string)($p['kind']??''),(string)($p['subject']??''),(string)($p['body']??''),(string)($p['request_id']??''));
                $tab='outreach'; $message='Message accepted for sending.';
            } elseif ($task==='upload_document') {
                $id=absint($p['id']??0);
                Portal::upload($id);
                $tab=Store::get($id,'campaign')?'campaigns':'agreements';
                wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>$tab,'id'=>$id,'notice'=>'File stored privately.'],admin_url('admin.php'))); exit;
            } elseif ($task==='prepare_agreement_pdf') {
                $id=absint($p['id']??0);
                $token=AgreementPdf::prepare($id,(string)($p['expected_modified']??''),$p);
                wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>'agreements','id'=>$id,'preview'=>$token,'notice'=>'PDF ready to review.'],admin_url('admin.php'))); exit;
            } elseif ($task==='send_agreement_pdf') {
                $id=absint($p['id']??0);
                $token=sanitize_key((string)($p['pdf']??''));
                self::send_agreement_pdf($id,(string)($p['expected_modified']??''),(string)($p['recipient']??''),
                    $token,(string)($p['subject']??''),(string)($p['body']??''),!empty($p['include_rates']));
                wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>'agreements','id'=>$id,'preview'=>$token,'notice'=>'Agreement email accepted for sending.'],admin_url('admin.php'))); exit;
            } elseif ($task==='prepare_renewal') {
                $id=absint($p['id']??0);
                $new=Store::locked('renewal:'.$id,static function () use ($id): int {
                    $old=Store::get($id,'campaign');
                    if (!$old || !$old['start_date'] || !$old['end_date']) throw new \RuntimeException('Review the original campaign dates first.');
                    $key='renewal:'.$id.':'.$old['end_date'];
                    $existing=Store::all('campaign',['source_key'=>$key]);
                    if ($existing) return (int)$existing[0]['id'];
                    $start=new \DateTimeImmutable($old['start_date']); $end=new \DateTimeImmutable($old['end_date']);
                    $days=(int)$start->diff($end)->format('%a'); $next=$end->modify('+1 day');
                    $copy=$old; unset($copy['id'],$copy['modified'],$copy['expected_modified']);
                    $copy['name']=$old['name'].' renewal'; $copy['status']='draft'; $copy['review_required']=1;
                    $copy['start_date']=$next->format('Y-m-d'); $copy['end_date']=$next->modify('+'.$days.' days')->format('Y-m-d');
                    $copy['source_key']=$key; $copy['trade_fulfilled']=0; $copy['notes']='Renewal draft from campaign #'.$id.'. Review dates, price, and obligations before offering.';
                    return Store::save('campaign',$copy);
                });
                wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>'campaigns','id'=>$new,'notice'=>'Renewal draft created. Review dates and pricing.'],admin_url('admin.php'))); exit;
            } else throw new \RuntimeException('Unknown advertising action.');
            wp_safe_redirect(add_query_arg(['page'=>'roxy-advertising','tab'=>$tab,'notice'=>$message],admin_url('admin.php')));
        } catch (\Throwable $e) {
            $query=['page'=>'roxy-advertising','tab'=>sanitize_key((string)($p['return_tab']??$tab)),'error'=>$e->getMessage()];
            if (in_array($task,['prepare_agreement_pdf','send_agreement_pdf'],true)) $query['id']=absint($p['id']??0);
            if ($task==='send_agreement_pdf') $query['preview']=sanitize_key((string)($p['pdf']??''));
            wp_safe_redirect(add_query_arg($query,admin_url('admin.php')));
        }
        exit;
    }

    public static function offer(int $id): void {
        Store::locked('agreement:'.$id,static function () use ($id): void {
            $agreement=Store::get($id,'agreement');
            if (!$agreement || ($agreement['status']??'draft')!=='draft') throw new \RuntimeException('Only a draft agreement can be offered.');
            $campaign=Store::get((int)$agreement['campaign_id'],'campaign');
            $advertiser=Store::get((int)$agreement['advertiser_id'],'advertiser');
            if (!$campaign || !$advertiser || !$advertiser['user_id']) throw new \RuntimeException('Link the advertiser to a WordPress customer account first.');
            if (!$agreement['terms'] || (empty($campaign['ongoing']) && (!$campaign['start_date'] || !$campaign['end_date'])) || $campaign['review_required']) throw new \RuntimeException('Review campaign dates or ongoing status and provide the agreement terms first.');
            $snapshot=['advertiser'=>$advertiser['name'],'campaign'=>$campaign,'terms'=>$agreement['terms']];
            Store::transition($id,['status'=>'offered','snapshot'=>$snapshot,'snapshot_hash'=>hash('sha256',wp_json_encode($snapshot)),'offered_at'=>current_time('mysql',true)]);
            if ($campaign['status']==='draft') Store::save('campaign',array_merge($campaign,['status'=>'awaiting_acceptance','expected_modified'=>$campaign['modified']]),$campaign['id']);
            Store::log($id,'agreement_offered','Agreement snapshot preserved and available in customer portal.');
        });
    }

    public static function accept(int $id, int $user_id, string $signature): void {
        Store::locked('agreement:'.$id,static function () use ($id,$user_id,$signature): void {
            $a=Store::get($id,'agreement');
            if (!$a || !Portal::owns((int)$a['advertiser_id'],$user_id)) throw new \RuntimeException('This agreement is not available to this account.');
            if (($a['status']??'')!=='offered') throw new \RuntimeException('This agreement is no longer awaiting acceptance.');
            $signature=sanitize_text_field($signature);
            if (strlen($signature)<2 || strlen($signature)>180) throw new \RuntimeException('Enter your full name.');
            if (hash('sha256',wp_json_encode($a['snapshot']??[]))!==($a['snapshot_hash']??'')) throw new \RuntimeException('Agreement snapshot does not match. Contact the theater.');
            Store::transition($id,['status'=>'accepted','signed_name'=>$signature,'signed_user_id'=>$user_id,'accepted_at'=>current_time('mysql',true)]);
            $campaign=Store::get((int)$a['campaign_id'],'campaign');
            if ($campaign && $campaign['status']==='awaiting_acceptance') Store::save('campaign',array_merge($campaign,['status'=>'pending_approval','expected_modified'=>$campaign['modified']]),$campaign['id']);
            Store::log($id,'agreement_accepted','Customer accepted the offered terms. Staff approval is pending.');
        });
    }

    public static function approve(int $id): void {
        Store::locked('agreement:'.$id,static function () use ($id): void {
            $a=Store::get($id,'agreement');
            if (!$a || ($a['status']??'')!=='accepted') throw new \RuntimeException('The customer must accept this agreement first.');
            $campaign=Store::get((int)$a['campaign_id'],'campaign');
            $snapshot=$a['snapshot']['campaign']??[];
            if (!$campaign || self::campaign_terms($campaign)!==self::campaign_terms($snapshot)) throw new \RuntimeException('Campaign terms changed after the offer. Issue a new agreement for the updated terms.');
            if (hash('sha256',wp_json_encode($a['snapshot']??[]))!==($a['snapshot_hash']??'')) throw new \RuntimeException('The accepted agreement snapshot could not be verified.');
            Store::save('campaign',array_merge($campaign,['status'=>'scheduled','expected_modified'=>$campaign['modified']]),$campaign['id']);
            Store::transition($id,['status'=>'approved','approved_at'=>current_time('mysql',true),'approved_by'=>get_current_user_id()]);
            Store::log($id,'agreement_approved','Staff approved activation.');
        });
    }

    public static function report_recipients(array $legacy, int $year, int $month, int $end_year, int $end_month): array {
        if (self::settings()['report_source']!=='managed') return $legacy;
        $start=sprintf('%04d-%02d-01',$year,$month);
        $end=(new \DateTimeImmutable(sprintf('%04d-%02d-01',$end_year,$end_month)))->format('Y-m-t');
        $emails=[];
        foreach (self::email_list((string)self::settings()['report_copy_emails']) as $email) $emails[strtolower($email)]=$email;
        foreach (Store::all('advertiser') as $advertiser) {
            if (empty($advertiser['report_enabled']) || ($advertiser['stage']??'')!=='active') continue;
            foreach (Store::all('campaign',['advertiser_id'=>$advertiser['id']]) as $campaign) {
                if (!self::campaign_in_period($campaign,$start,$end)) continue;
                foreach (preg_split('/[,;\s]+/',trim($advertiser['email'].','.$advertiser['email_cc']),-1,PREG_SPLIT_NO_EMPTY) as $email) if (is_email($email)) $emails[strtolower($email)]=$email;
                break;
            }
        }
        return array_values($emails);
    }

    private static function campaign_terms(array $campaign): array {
        $terms=[];
        foreach (['name','advertiser_id','start_date','end_date','seconds','total','billing_type','cadence','installment','placement','frequency','trade_value','trade_we_owe','trade_they_owe'] as $key) $terms[$key]=(string)($campaign[$key]??'');
        $terms['ongoing']=empty($campaign['ongoing'])?'0':'1';
        return $terms;
    }

    public static function email_list(string $raw): array {
        $emails=[];
        foreach (preg_split('/[,;\s]+/',trim($raw),-1,PREG_SPLIT_NO_EMPTY) as $email) {
            if (!is_email($email)) throw new \InvalidArgumentException('Enter valid monthly report copy email addresses.');
            $key=strtolower($email);
            if (!isset($emails[$key])) $emails[$key]=sanitize_email($email);
        }
        return array_values($emails);
    }

    public static function campaign_in_period(array $campaign,string $start,string $end): bool {
        if (!empty($campaign['review_required']) || !in_array($campaign['status']??'', ['active','scheduled','ended'],true)) return false;
        $from=(string)($campaign['start_date']??''); $to=(string)($campaign['end_date']??'');
        if (!empty($campaign['ongoing'])) {
            if (($campaign['status']??'')==='ended') return false;
            // Undated current arrangements must not imply activity in arbitrary historical months.
            if (!$from) $from=substr((string)($campaign['ongoing_confirmed_on']??$campaign['updated_at']??''),0,10);
            return $from!=='' && $from<=$end;
        }
        return $from!=='' && $to!=='' && $from<=$end && $to>=$start;
    }

    public static function report_sent(array $recipients, string $start, string $end): void {
        try { Store::log(0,'monthly_report_sent','Grosses accepted the advertiser summary for '.$start.' through '.$end.' for '.count($recipients).' recipient(s).'); }
        catch (\Throwable $e) { error_log('Roxy Advertising: report sent but advertising activity could not be saved. '.$e->getMessage()); }
    }

    public static function send_message(int $id,string $kind,string $subject,string $body,string $request_id): void {
        if (empty(self::settings()['outreach_enabled'])) throw new \RuntimeException('Enable reviewed outreach in Advertising settings first.');
        if (!in_array($kind,['renewal','expiry','prospect'],true)) throw new \RuntimeException('Choose a message type.');
        $advertiser=Store::get($id,'advertiser');
        if (!$advertiser || !is_email($advertiser['email']??'')) throw new \RuntimeException('A valid advertiser email is required.');
        $subject=sanitize_text_field($subject); $body=sanitize_textarea_field($body);
        if (!$subject || !$body || !preg_match('/^[a-f0-9-]{36}$/D',$request_id)) throw new \RuntimeException('Enter subject and body, then submit the form again.');
        self::mail_once('outreach:'.$request_id,$advertiser['email'],$subject,$body,$id,$kind);
        // Archive only the exact saved draft sent by this request; preserve concurrent edits.
        Store::locked('outreach-draft:'.$id,static function () use ($id,$kind,$subject,$body,$request_id): void {
            $draft=Store::outreach_draft($id);
            if ($draft && $draft['request_id']===$request_id && $draft['kind']===$kind && $draft['subject']===$subject && $draft['body']===$body) {
                $draft['status']='sent';
                update_post_meta($id,'_roxy_ad_outreach_draft',wp_slash($draft));
            }
        });
    }

    public static function agreement_pdf_status(int $id,string $token): string {
        $claim=get_option(self::mail_claim('agreement-pdf:'.$id.':'.$token),[]);
        return (string)($claim['status']??'');
    }

    public static function send_agreement_pdf(int $id,string $modified,string $recipient,string $token,string $subject,string $body,bool $include_rates): void {
        if (empty(self::settings()['outreach_enabled'])) throw new \RuntimeException('Enable reviewed outreach in Advertising settings first.');
        Store::locked('agreement:'.$id,static function () use ($id,$modified,$recipient,$token,$subject,$body,$include_rates): void {
            $agreement=Store::get($id,'agreement');
            if (!$agreement || $agreement['status']!=='draft' || $agreement['modified']!==$modified) throw new \RuntimeException('Reopen the current agreement draft before sending.');
            $advertiser=Store::get((int)$agreement['advertiser_id'],'advertiser');
            if (!is_email($advertiser['email']??'') || $advertiser['email']!==$recipient) throw new \RuntimeException('Confirm the current advertiser email before sending.');
            $subject=sanitize_text_field($subject); $body=sanitize_textarea_field($body);
            if (!$subject || !$body) throw new \RuntimeException('Enter a subject and message before sending.');
            $file=Portal::agreement_pdfs($id)[$token]??[];
            if (!empty($file['preview_hash']) && ($file['agreement_revision']??'')!==$modified) throw new \RuntimeException('Prepare a fresh PDF after editing the agreement draft.');
            $attachments=['Roxy advertising agreement.pdf'=>Portal::agreement_pdf_path($id,$token)];
            if ($include_rates) $attachments['RoxyAdRateSheet.pdf']=Portal::template_path('rates');
            self::mail_once('agreement-pdf:'.$id.':'.$token,$recipient,$subject,$body,$id,'agreement_pdf',$attachments);
        });
    }

    private static function mail_claim(string $key): string {
        return 'roxy_ad_mail_'.hash('sha256',$key);
    }

    private static function mail_once(string $key,string $to,string $subject,string $body,int $record_id,string $kind,array $attachments=[]): void {
        // Durable claim is written before handing mail to WordPress. Ambiguous results require review.
        $claim=self::mail_claim($key);
        if (!add_option($claim,['status'=>'sending','time'=>time()], '',false)) throw new \RuntimeException('This message was already attempted. Review its history before resending.');
        try {
            $sent=wp_mail($to,$subject,$body,Email::headers(['Content-Type: text/plain; charset=UTF-8']),$attachments);
            update_option($claim,['status'=>$sent?'accepted':'uncertain','time'=>time()],false);
            Store::log($record_id,$kind.'_email',$sent?'Accepted by WordPress for sending.':'Sending outcome uncertain; review before retrying.');
            if (!$sent) throw new \RuntimeException('WordPress did not confirm sending. Review before retrying.');
        } catch (\Throwable $e) {
            update_option($claim,['status'=>'uncertain','time'=>time()],false);
            throw $e;
        }
    }

    public static function daily(): void {
        // Calendar transitions do not create invoices or send messages.
        $today=current_datetime()->format('Y-m-d');
        foreach (Store::all('campaign') as $campaign) {
            if (!empty($campaign['review_required'])) continue;
            $status=$campaign['status']; $next=$status;
            if (in_array($status,['active','scheduled'],true) && empty($campaign['ongoing']) && $campaign['end_date'] && $campaign['end_date']<$today) $next='ended';
            elseif ($status==='scheduled' && $campaign['start_date'] && $campaign['start_date']<=$today) $next='active';
            if ($next!==$status) Store::save('campaign',array_merge($campaign,['status'=>$next,'expected_modified'=>$campaign['modified']]),$campaign['id']);
        }
        // Reminders appear on the staff dashboard. Customer messages are explicitly reviewed and sent.
        update_option('roxy_advertising_last_check',current_time('mysql',true),false);
    }
}
Module::init();
