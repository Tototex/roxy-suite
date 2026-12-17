<?php
/** Installed WordPress signing checks. preSend() builds MIME only, never sends mail. */
if (!defined('WP_CLI') || !WP_CLI) exit(1);
$checks=0;
$assert=static function(bool $ok,string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$message);
    ++$checks;
};
$settings=get_option('roxy_suite_mail_auth',[]);
$settings['enabled']=1;
$override=static function() use (&$settings){return $settings;};
add_filter('pre_option_roxy_suite_mail_auth',$override);
$path=\RoxySuite\MailAuth::key_path($settings['selector']);
try {
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) require_once ABSPATH.WPINC.'/PHPMailer/PHPMailer.php';
    foreach ([false,true] as $html) {
        $m=new \PHPMailer\PHPMailer\PHPMailer(true);
        $m->CharSet='UTF-8'; $m->setFrom('info@'.$settings['domain'],'Newport Roxy Theater');
        $m->addAddress('recipient@example.invalid'); $m->Subject='Signing fixture';
        $m->Body=$html?'<p>Order fixture — $0.00</p>':'Report fixture';
        $m->isHTML($html);
        if ($html) $m->addStringAttachment('Report fixture','report.csv','base64','text/csv');
        do_action_ref_array('phpmailer_init',[&$m]);
        $assert($m->DKIM_domain===$settings['domain'],'matching From domain is signed');
        $assert($m->DKIM_private===$path,'only server private key path used');
        $assert($m->Host==='smtp.gmail.com','existing SMTP transport retained');
        $assert($m->preSend(),'MIME builds without sending');
        $mime=$m->getSentMIMEMessage();
        $assert(str_contains($mime,'DKIM-Signature:') && str_contains($mime,'d='.$settings['domain'].';'),'domain signature exists on plain/HTML attachment MIME');
        $assert(!str_contains($mime,'PRIVATE KEY'),'private key never appears in MIME');
        $m->setFrom('other@example.invalid','Other',false);
        \RoxySuite\MailAuth::sign($m);
        $assert($m->DKIM_private==='' && $m->DKIM_domain==='','reused mailer cannot sign an unrelated domain');
        $m->setFrom('info@'.$settings['domain'],'Roxy',false);
        \RoxySuite\MailAuth::sign($m);
        $settings['enabled']=0;
        \RoxySuite\MailAuth::sign($m);
        $assert($m->DKIM_private==='','disabling signing clears previous message state');
        $settings['enabled']=1;
    }
    $m->DKIM_domain='existing.example'; $m->DKIM_private='/existing/signer.pem';
    \RoxySuite\MailAuth::sign($m);
    $assert($m->DKIM_domain==='existing.example','another configured signer is preserved');
    $m->DKIM_domain=''; $m->DKIM_private='';
    $settings['selector']='../unsafe';
    \RoxySuite\MailAuth::sign($m);
    $assert($m->DKIM_private==='','invalid selector cannot traverse paths');
} finally { remove_filter('pre_option_roxy_suite_mail_auth',$override); }
echo wp_json_encode(['result'=>'ok','checks'=>$checks,'emails_sent'=>0]).PHP_EOL;
