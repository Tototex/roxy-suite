<?php
/** wp eval-file: mail identity regression; never contacts an SMTP server. */
if (!defined('WP_CLI') || !WP_CLI) exit(1);
$checks=0;
$assert=static function(bool $ok,string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    ++$checks;
};
$settings=\RoxyAdvertising\Module::settings();
$settings['sender_email']='sender@example.invalid';
$settings['sender_name']='Advertising Fixture';
$settings['reply_to_email']='replies@example.invalid';
$settings['sender_enabled']=1;
$override=static fn()=>$settings;
add_filter('pre_option_roxy_advertising_settings',$override);
try {
    $headers=\RoxyAdvertising\Email::headers(['Content-Type: text/plain','Bcc: copy@example.invalid','From: old@example.invalid','Reply-To: old@example.invalid']);
    $assert(in_array('Bcc: copy@example.invalid',$headers,true),'existing copy header preserved');
    $assert(count(array_filter($headers,static fn($h)=>str_starts_with($h,'From:')))===1,'exactly one From header');
    $assert(in_array('Reply-To: replies@example.invalid',$headers,true),'configured reply address used');
    $assert(\RoxyAdvertising\Email::headers($headers)===$headers,'identity headers are idempotent');
    foreach (['sender_email'=>"person@example.invalid\r\nBcc: other@example.invalid",'reply_to_email'=>'invalid','sender_name'=>"Jason\nBcc: other@example.invalid"] as $key=>$value) {
        $rejected=false;
        try { \RoxyAdvertising\Email::validate_settings(array_merge($settings,[$key=>$value])); }
        catch (InvalidArgumentException $e) { $rejected=true; }
        $assert($rejected,$key.' rejects invalid/header-injected settings');
    }
    $plain="Content-Type: text/html\r\n";
    $ordinary=new class {public function get_meta($key){return '';}};
    $advertising=new class {public function get_meta($key){return $key==='_roxy_advertiser_id'?123:'';}};
    $assert(\RoxyAdvertising\Email::invoice_headers($plain,'customer_invoice',$ordinary)===$plain,'ordinary Woo email unchanged');
    $assert(str_contains(\RoxyAdvertising\Email::invoice_headers($plain,'customer_invoice',$advertising),'X-Roxy-Advertising: 1'),'advertising invoice marked');
    $assert(in_array('X-Roxy-Advertising: 1',apply_filters('roxy_grosses_advertiser_email_headers',[]),true),'monthly advertiser reports use identity');

    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) require_once ABSPATH.WPINC.'/PHPMailer/PHPMailer.php';
    $mailer=new \PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->setFrom('site@example.invalid','Site');
    $mailer->addReplyTo('site@example.invalid');
    // Exercise all installed SMTP configuration hooks, without calling send().
    do_action_ref_array('phpmailer_init',[&$mailer]);
    $original=[$mailer->From,$mailer->FromName,$mailer->getReplyToAddresses(),$mailer->Host,$mailer->Username];
    $mailer->addCustomHeader('X-Roxy-Advertising','1');
    do_action_ref_array('phpmailer_init',[&$mailer]);
    $assert($mailer->From==='sender@example.invalid' && $mailer->FromName==='Advertising Fixture','identity wins after installed SMTP sender enforcement');
    $assert(array_column($mailer->getReplyToAddresses(),0)===['replies@example.invalid'],'reply list replaced with configured address');
    $assert($mailer->Host===$original[3] && $mailer->Username===$original[4],'SMTP transport and account preserved');
    $mailer->clearCustomHeaders();
    $mailer->setFrom('ordinary@example.invalid','Ordinary',false);
    $mailer->clearReplyTos(); $mailer->addReplyTo('ordinary@example.invalid');
    \RoxyAdvertising\Email::apply_identity($mailer);
    $assert($mailer->From==='ordinary@example.invalid' && array_column($mailer->getReplyToAddresses(),0)===['ordinary@example.invalid'],'next unrelated message does not inherit advertising identity');

    remove_filter('pre_option_roxy_advertising_settings',$override);
    $paused=static fn()=>array_merge($settings,['sender_enabled'=>0]);
    add_filter('pre_option_roxy_advertising_settings',$paused);
    $paused_headers=\RoxyAdvertising\Email::headers(['From: site@example.invalid']);
    $assert(in_array('From: site@example.invalid',$paused_headers,true) && in_array('Reply-To: replies@example.invalid',$paused_headers,true),'paused sender retains site From while routing advertising replies');
    remove_filter('pre_option_roxy_advertising_settings',$paused);
    $blank=static fn()=>['sender_email'=>'','reply_to_email'=>'','sender_name'=>''];
    add_filter('pre_option_roxy_advertising_settings',$blank);
    $assert(\RoxyAdvertising\Email::headers(['From: existing@example.invalid'])===['From: existing@example.invalid'],'blank identity preserves existing behavior');
    remove_filter('pre_option_roxy_advertising_settings',$blank);
} finally { remove_filter('pre_option_roxy_advertising_settings',$override); }
echo wp_json_encode(['result'=>'ok','checks'=>$checks,'emails_sent'=>0]).PHP_EOL;
