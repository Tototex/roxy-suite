<?php
namespace RoxyAdvertising;
if (!defined('ABSPATH')) exit;

final class Portal {
    private const TEMPLATE_NAMES = ['agreement'=>'RoxyAdAgreement.pdf', 'rates'=>'RoxyAdRateSheet.pdf'];

    public static function init(): void {
        add_action('init',static function (): void {
            add_rewrite_endpoint('roxy-advertising',EP_ROOT | EP_PAGES);
            if (get_option('roxy_advertising_endpoint_version')!=='1') {
                flush_rewrite_rules(false); update_option('roxy_advertising_endpoint_version','1',false);
            }
        },20);
        add_filter('woocommerce_account_menu_items',static function (array $items): array {
            if (self::advertisers(get_current_user_id())) $items['roxy-advertising']='My advertising';
            return $items;
        });
        add_action('woocommerce_account_roxy-advertising_endpoint',[self::class,'render']);
        add_action('admin_post_roxy_advertising_portal',[self::class,'handle']);
        add_action('admin_post_roxy_advertising_file',[self::class,'download']);
        add_action('admin_post_roxy_advertising_agreement',[self::class,'download_agreement']);
        add_action('admin_post_roxy_advertising_template',[self::class,'download_template']);
        add_shortcode('roxy_advertising_inquiry',[self::class,'inquiry_form']);
        add_filter('the_content',static function (string $content): string {
            $id=(int)Module::settings()['public_page_id'];
            if (!$id || !is_page($id) || !is_main_query() || !in_the_loop()) return $content;
            if (has_shortcode($content,'roxy_advertising_inquiry')) return $content;
            return $content.'<section class="roxy-advertising-inquiry" style="max-width:900px;margin:32px auto;padding:24px"><p>Already advertising with us? <a href="'.esc_url(self::url()).'">Sign in to manage your advertising</a>.</p>'.self::inquiry_form().'</section>';
        },30);
        add_action('admin_post_roxy_advertising_inquiry',[self::class,'inquiry']);
        add_action('admin_post_nopriv_roxy_advertising_inquiry',[self::class,'inquiry']);
    }

    public static function advertisers(int $user_id): array {
        return $user_id>0 ? Store::all('advertiser',['user_id'=>$user_id]) : [];
    }

    public static function owns(int $advertiser_id,int $user_id): bool {
        $a=Store::get($advertiser_id,'advertiser');
        return $user_id>0 && $a && (int)($a['user_id']??0)===$user_id;
    }

    public static function url(): string { return wc_get_account_endpoint_url('roxy-advertising'); }

    public static function render(): void {
        $advertisers=self::advertisers(get_current_user_id());
        echo '<h2>My advertising</h2>';
        if (!$advertisers) { echo '<p>Contact the theater to connect your advertising account.</p>'; return; }
        if (isset($_GET['ad_notice'])) echo '<p role="status">'.esc_html(sanitize_text_field(wp_unslash($_GET['ad_notice']))).'</p>';
        foreach ($advertisers as $a) {
            echo '<h3>'.esc_html($a['name']).'</h3><h4>Campaigns</h4>';
            foreach (Store::all('campaign',['advertiser_id'=>$a['id']]) as $c) {
                echo '<article style="border:1px solid #ccc;padding:16px;margin:16px 0"><h4>'.esc_html($c['name']).'</h4><p>'
                    .esc_html((empty($c['ongoing'])?$c['start_date'].' to '.$c['end_date']:'Ongoing arrangement').' — '.ucwords(str_replace('_',' ',$c['status']))).'</p>';
                if (!empty($c['paid_through'])) echo '<p>Paid through '.esc_html($c['paid_through']).'.</p>';
                if (!empty($c['billing_current_as_of'])) echo '<p>Billing confirmed up to date as of '.esc_html($c['billing_current_as_of']).'.</p>';
                echo '<p>Ad length: '.esc_html((string)$c['seconds']).' seconds. Artwork: '.esc_html(str_replace('_',' ',$c['creative_status'])).'.</p>';
                echo self::files_html($c['id']);
                self::form('upload',$c['id'],true);
                echo '<label>Upload replacement artwork (MP4, PDF, JPEG, PNG; up to 100 MB)<br><input type="file" name="document" accept=".mp4,.pdf,.jpg,.jpeg,.png" required></label><p><button class="button">Send artwork for review</button></p></form>';
                self::form('request_change',$c['id']);
                echo '<label>Request a change or renewal<br><textarea name="message" rows="3" maxlength="5000" required></textarea></label><p><button class="button">Send request</button></p></form></article>';
            }
            echo '<h4>Agreements</h4>';
            foreach (Store::all('agreement',['advertiser_id'=>$a['id']]) as $agreement) {
                if (!in_array($agreement['status']??'', ['offered','accepted','approved','historical'],true)) continue;
                echo '<details><summary>'.esc_html($agreement['name'].' — '.$agreement['status']).'</summary>';
                $snapshot=$agreement['snapshot']??[]; $campaign=$snapshot['campaign']??[];
                if ($campaign) echo '<p>'.esc_html($campaign['start_date'].' to '.$campaign['end_date']).'</p><p>Total agreed value: '.wp_kses_post(wc_price((float)$campaign['total'])).'</p><p>'.esc_html($campaign['cadence'].'; installment: '.$campaign['installment']).'</p>';
                echo '<div style="white-space:pre-wrap">'.esc_html($snapshot['terms']??$agreement['terms']??'').'</div>';
                echo self::files_html($agreement['id']);
                if (($agreement['status']??'')==='offered') {
                    self::form('accept',$agreement['id']);
                    echo '<p><label>Full name<br><input name="signature" maxlength="180" required></label></p><p><label><input type="checkbox" name="consent" value="1" required> I have authority to accept this agreement and agree to the terms shown above. My typed name records my acceptance.</label></p><button class="button">Accept agreement</button></form>';
                } else echo '<p>'.esc_html(($agreement['signed_name']??'').' '.($agreement['accepted_at']??'')).'</p>';
                echo '</details>';
            }
            echo '<h4>Invoices</h4><table><thead><tr><th>Invoice</th><th>Status</th><th>Due</th><th>Total</th><th></th></tr></thead><tbody>';
            foreach (Billing::orders($a['id']) as $order) {
                echo '<tr><td>#'.esc_html($order->get_order_number()).'</td><td>'.esc_html(wc_get_order_status_name($order->get_status())).'</td><td>'.esc_html($order->get_meta('_roxy_ad_due_date')).'</td><td>'.wp_kses_post($order->get_formatted_order_total()).'</td><td>';
                if ($order->needs_payment()) echo '<a class="button" href="'.esc_url($order->get_checkout_payment_url()).'">Pay invoice</a>';
                echo '</td></tr>';
            }
            echo '</tbody></table>';
            self::reports($a);
        }
    }

    private static function reports(array $advertiser): void {
        if (!class_exists('\\RoxyGrosses\\Workbook')) return;
        echo '<h4>Monthly audience reports</h4>';
        $month=current_datetime()->modify('first day of last month'); $shown=false;
        for ($i=0;$i<12;$i++,$month=$month->modify('-1 month')) {
            $start=$month->format('Y-m-01'); $end=$month->format('Y-m-t'); $eligible=false;
            foreach (Store::all('campaign',['advertiser_id'=>$advertiser['id']]) as $c) {
                if (Module::campaign_in_period($c,$start,$end)) $eligible=true;
            }
            if (!$eligible) continue;
            $rows=\RoxyGrosses\Workbook::advertiser_rows_for_month((int)$month->format('Y'),(int)$month->format('n'));
            echo '<details><summary>'.esc_html($month->format('F Y')).'</summary><table><tbody>';
            foreach ($rows as $row) {
                echo '<tr>'; foreach ($row as $cell) echo '<td>'.esc_html((string)$cell).'</td>'; echo '</tr>';
            }
            echo '</tbody></table></details>'; $shown=true;
        }
        if (!$shown) echo '<p>Reports will appear for months covered by a reviewed campaign.</p>';
    }

    private static function form(string $task,int $id,bool $upload=false): void {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"'.($upload?' enctype="multipart/form-data"':'').'>';
        wp_nonce_field('roxy_advertising_portal');
        echo '<input type="hidden" name="action" value="roxy_advertising_portal"><input type="hidden" name="task" value="'.esc_attr($task).'"><input type="hidden" name="id" value="'.esc_attr((string)$id).'">';
    }

    public static function handle(): void {
        if (!is_user_logged_in()) auth_redirect();
        check_admin_referer('roxy_advertising_portal');
        try {
            $id=absint($_POST['id']??0); $record=Store::get($id);
            if (!$record || !self::owns((int)($record['advertiser_id']??0),get_current_user_id())) throw new \RuntimeException('This record is not available to this account.');
            $task=sanitize_key((string)($_POST['task']??''));
            if ($task==='accept') {
                if (empty($_POST['consent'])) throw new \RuntimeException('Confirm acceptance of the agreement.');
                Module::accept($id,get_current_user_id(),(string)wp_unslash($_POST['signature']??''));
                $notice='Agreement accepted. Theater staff will review activation.';
            } elseif ($task==='upload' && $record['kind']==='campaign') {
                self::upload($id); $notice='Artwork uploaded for staff review.';
            } elseif ($task==='request_change' && $record['kind']==='campaign') {
                $message=sanitize_textarea_field(wp_unslash((string)($_POST['message']??'')));
                if (!$message || strlen($message)>5000) throw new \RuntimeException('Enter a request under 5,000 characters.');
                Store::log($id,'customer_request',$message); $notice='Your request is saved for theater staff.';
            } else throw new \RuntimeException('Unknown action.');
        } catch (\Throwable $e) { $notice=$e->getMessage(); }
        wp_safe_redirect(add_query_arg('ad_notice',$notice,self::url())); exit;
    }

    public static function private_dir(): string {
        $parent=realpath(dirname(rtrim(ABSPATH,'/\\')));
        if (!$parent) throw new \RuntimeException('Private advertising storage is unavailable.');
        $dir=$parent.'/roxy-private/advertising';
        $docroot=realpath($_SERVER['DOCUMENT_ROOT']??ABSPATH);
        if ($docroot && str_starts_with(str_replace('\\','/',$dir).'/',rtrim(str_replace('\\','/',$docroot),'/').'/')) throw new \RuntimeException('Advertising storage must be outside the public website directory.');
        if (!is_dir($dir) && !wp_mkdir_p($dir)) throw new \RuntimeException('Cannot create private advertising storage.');
        return $dir;
    }

    public static function template_path(string $key): string {
        $name=self::TEMPLATE_NAMES[$key]??'';
        if (!$name) throw new \RuntimeException('Unknown advertising template.');
        $path=self::private_dir().'/templates/'.$name;
        if (!is_file($path) || !is_readable($path)) throw new \RuntimeException('The advertising template is unavailable.');
        return $path;
    }

    public static function download_template(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Staff access required.', '', ['response'=>403]);
        $key=sanitize_key((string)($_GET['template']??''));
        check_admin_referer('roxy_ad_template:'.$key);
        try {
            $path=self::template_path($key);
        } catch (\RuntimeException $e) {
            wp_die(esc_html($e->getMessage()), '', ['response'=>404]);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="'.basename($path).'"');
        header('Content-Length: '.filesize($path));
        readfile($path); exit;
    }

    public static function agreement_pdfs(int $id): array {
        $files=get_post_meta($id,'_roxy_ad_files',true);
        return is_array($files) ? array_filter($files,static fn($file)=>($file['mime']??'')==='application/pdf') : [];
    }

    public static function agreement_pdf_path(int $id,string $token): string {
        $file=self::agreement_pdfs($id)[$token]??null;
        $base=(string)($file['base']??'');
        if (!preg_match('/^[a-f0-9]{48}\.pdf$/D',$base) || $base!==$token.'.pdf') throw new \RuntimeException('Choose a PDF uploaded to this agreement.');
        $path=self::private_dir().'/'.$base;
        if (!is_file($path) || !is_readable($path)) throw new \RuntimeException('The uploaded PDF is unavailable.');
        return $path;
    }

    public static function upload(int $id): void {
        $record=Store::get($id);
        if (!$record || !in_array($record['kind'],['campaign','agreement'],true)) throw new \RuntimeException('Choose a campaign or agreement.');
        $staff=roxy_suite_user_can_access_admin();
        if (!$staff && ($record['kind']!=='campaign' || !self::owns((int)$record['advertiser_id'],get_current_user_id()))) throw new \RuntimeException('You cannot upload to this record.');
        $file=$_FILES['document']??[];
        if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??'') || ($file['size']??0)>100*1024*1024) throw new \RuntimeException('Upload a file no larger than 100 MB.');
        require_once ABSPATH.'wp-admin/includes/file.php';
        $allowed=['pdf'=>'application/pdf','mp4'=>'video/mp4','jpg|jpeg'=>'image/jpeg','png'=>'image/png'];
        $checked=wp_check_filetype_and_ext($file['tmp_name'],$file['name'],$allowed);
        if (!$checked['ext'] || !$checked['type']) throw new \RuntimeException('Use PDF, MP4, JPEG, or PNG.');
        $detected=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($detected,array_values($allowed),true) || $detected!==$checked['type']) throw new \RuntimeException('The file contents do not match its type.');
        $token=bin2hex(random_bytes(24)); $base=$token.'.'.$checked['ext']; $dest=self::private_dir().'/'.$base;
        if (!move_uploaded_file($file['tmp_name'],$dest)) throw new \RuntimeException('Private file storage failed.');
        chmod($dest,0600);
        Store::locked('files:'.$id,static function () use ($id,$record,$file,$base,$token,$checked,$staff): void {
            $files=get_post_meta($id,'_roxy_ad_files',true); if (!is_array($files)) $files=[];
            $files[$token]=['base'=>$base,'name'=>sanitize_file_name($file['name']),'mime'=>$checked['type'],'uploaded_at'=>current_time('mysql',true),'user_id'=>get_current_user_id()];
            update_post_meta($id,'_roxy_ad_files',wp_slash($files));
            if (get_post_meta($id,'_roxy_ad_files',true)!==$files) throw new \RuntimeException('File saved but record update could not be verified.');
            if (!$staff && $record['kind']==='campaign') Store::transition($id,['creative_status'=>'uploaded']);
            Store::log($id,'file_uploaded','Private file uploaded: '.sanitize_file_name($file['name']).'. Staff review required.');
        });
    }

    public static function files_html(int $id): string {
        $r=Store::get($id); if (!$r) return '';
        if (!roxy_suite_user_can_access_admin() && !self::owns((int)($r['advertiser_id']??0),get_current_user_id())) return '';
        $files=get_post_meta($id,'_roxy_ad_files',true); if (!is_array($files)) $files=[];
        $html='';
        if ($r['kind']==='agreement' && in_array($r['status']??'', ['offered','accepted','approved'],true)) {
            $url=wp_nonce_url(add_query_arg(['action'=>'roxy_advertising_agreement','id'=>$id],admin_url('admin-post.php')),'roxy_ad_agreement:'.$id);
            $html.='<p><a href="'.esc_url($url).'">Download printable agreement</a></p>';
        }
        $html.='<ul>';
        foreach ($files as $token=>$f) {
            if (!empty($f['preview_hash']) && !roxy_suite_user_can_access_admin()) continue;
            $url=wp_nonce_url(add_query_arg(['action'=>'roxy_advertising_file','id'=>$id,'file'=>$token],admin_url('admin-post.php')),'roxy_ad_file:'.$id.':'.$token);
            $html.='<li><a href="'.esc_url($url).'">'.esc_html($f['name']).'</a> '.esc_html($f['uploaded_at']).'</li>';
        }
        return $html.'</ul>';
    }

    public static function agreement_document(array $a): string {
        $snapshot=$a['snapshot']??[]; $campaign=$snapshot['campaign']??[];
        $html='<!doctype html><html lang="en"><meta charset="utf-8"><title>'.esc_html($a['name']).'</title><body><h1>'.esc_html($a['name']).'</h1>';
        $fields=['Advertiser'=>$snapshot['advertiser']??'','Campaign'=>$campaign['name']??'', 'Start'=>$campaign['start_date']??'', 'End'=>!empty($campaign['ongoing'])?'Ongoing':($campaign['end_date']??''),
            'Ad length (seconds)'=>$campaign['seconds']??'', 'Placement'=>$campaign['placement']??'', 'Frequency'=>$campaign['frequency']??'',
            'Agreed total'=>$campaign['total']??'', 'Billing'=>$campaign['billing_type']??'', 'Payment schedule'=>$campaign['cadence']??'', 'Installment'=>$campaign['installment']??'',
            'Trade value'=>$campaign['trade_value']??'', 'Theater obligations'=>$campaign['trade_we_owe']??'', 'Advertiser obligations'=>$campaign['trade_they_owe']??''];
        foreach ($fields as $label=>$value) if ((string)$value!=='') $html.='<p><strong>'.esc_html($label).':</strong> '.nl2br(esc_html((string)$value)).'</p>';
        $html.='<h2>Terms</h2><div style="white-space:pre-wrap">'.esc_html($snapshot['terms']??'').'</div><h2>Acceptance record</h2>';
        foreach (['Status'=>$a['status']??'', 'Accepted by'=>$a['signed_name']??'', 'Accepted at (UTC)'=>$a['accepted_at']??'', 'Approved at (UTC)'=>$a['approved_at']??'', 'Agreement reference'=>$a['id'], 'Snapshot SHA-256'=>$a['snapshot_hash']??''] as $label=>$value) $html.='<p>'.esc_html($label).': '.esc_html((string)$value).'</p>';
        return $html.'</body></html>';
    }

    public static function download_agreement(): void {
        $id=absint($_GET['id']??0); check_admin_referer('roxy_ad_agreement:'.$id);
        $a=Store::get($id,'agreement');
        if (!$a || !in_array($a['status']??'', ['offered','accepted','approved'],true) || (!roxy_suite_user_can_access_admin() && !self::owns((int)$a['advertiser_id'],get_current_user_id()))) wp_die('Not authorized.','',['response'=>403]);
        nocache_headers(); header('Content-Type: text/html; charset=UTF-8'); header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="agreement-'.(int)$id.'.html"');
        echo self::agreement_document($a); exit;
    }

    public static function download(): void {
        $id=absint($_GET['id']??0); $token=sanitize_key((string)($_GET['file']??''));
        check_admin_referer('roxy_ad_file:'.$id.':'.$token);
        $record=Store::get($id);
        if (!$record || (!roxy_suite_user_can_access_admin() && !self::owns((int)($record['advertiser_id']??0),get_current_user_id()))) wp_die('Not authorized.','',['response'=>403]);
        $files=get_post_meta($id,'_roxy_ad_files',true); $file=is_array($files)?($files[$token]??null):null;
        if (!empty($file['preview_hash']) && !roxy_suite_user_can_access_admin()) wp_die('Not authorized.','',['response'=>403]);
        if (!$file || basename($file['base'])!==$file['base']) wp_die('File not found.','',['response'=>404]);
        $path=self::private_dir().'/'.$file['base'];
        if (!is_file($path)) wp_die('File not found.','',['response'=>404]);
        nocache_headers(); header('X-Content-Type-Options: nosniff'); header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="'.sanitize_file_name($file['name']).'"');
        header('Content-Length: '.filesize($path)); readfile($path); exit;
    }

    public static function inquiry_form(): string {
        ob_start();
        if (($_GET['advertising_inquiry']??'')==='received') echo '<p role="status">Thank you. Your advertising inquiry has been saved. Theater staff will follow up with you.</p>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('roxy_ad_inquiry');
        echo '<input type="hidden" name="action" value="roxy_advertising_inquiry"><h3>Advertise on the big screen</h3><p><label>Business name<br><input name="name" maxlength="180" required></label></p><p><label>Your name<br><input name="contact" maxlength="180" required></label></p><p><label>Email<br><input type="email" name="email" required></label></p><p><label>Phone<br><input name="phone" maxlength="60"></label></p><p><label>Preferred dates and what you have in mind<br><textarea name="message" maxlength="5000" required></textarea></label></p><div style="position:absolute;left:-9999px" aria-hidden="true"><input name="website_confirm" tabindex="-1" autocomplete="off"></div><button class="button">Request advertising information</button></form>';
        return ob_get_clean();
    }

    public static function inquiry(): void {
        check_admin_referer('roxy_ad_inquiry');
        if (!empty($_POST['website_confirm'])) wp_die('Thank you.');
        $p=wp_unslash($_POST); $email=sanitize_email((string)($p['email']??''));
        if (!is_email($email)) wp_die('Enter a valid email.');
        $key='roxy_ad_inquiry_'.hash('sha256',strtolower($email).':'.($_SERVER['REMOTE_ADDR']??''));
        if (get_transient($key)) wp_die('Your inquiry was already saved. Please allow time for a reply.');
        try {
            Store::save('advertiser',['name'=>substr((string)($p['name']??''),0,180),'contact'=>substr((string)($p['contact']??''),0,180),'email'=>$email,'phone'=>substr((string)($p['phone']??''),0,60),'notes'=>substr((string)($p['message']??''),0,5000),'stage'=>'prospect','next_followup'=>current_datetime()->format('Y-m-d')]);
            set_transient($key,1,HOUR_IN_SECONDS);
        } catch (\Throwable $e) { wp_die(esc_html($e->getMessage())); }
        $page=(int)Module::settings()['public_page_id'];
        wp_safe_redirect(add_query_arg('advertising_inquiry','received',$page?get_permalink($page):home_url('/'))); exit;
    }
}
