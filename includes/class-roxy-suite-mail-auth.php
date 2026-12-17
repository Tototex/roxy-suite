<?php
namespace RoxySuite;
if (!defined('ABSPATH')) exit;

/** Domain signing for the existing mail transport; private key stays outside the web root. */
final class MailAuth {
    public static function init(): void {
        add_action('phpmailer_init',[self::class,'sign'],PHP_INT_MAX);
    }

    public static function key_path(string $selector): string {
        return dirname(rtrim(ABSPATH,'/\\')).'/roxy-private/mail-auth/'.$selector.'.pem';
    }

    public static function sign($mailer): void {
        $settings=get_option('roxy_suite_mail_auth',[]);
        if (!is_array($settings)) return;
        $selector=(string)($settings['selector']??'');
        $domain=strtolower((string)($settings['domain']??''));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/D',$selector)
            || !preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D',$domain)) return;
        $path=self::key_path($selector);
        // WordPress reuses PHPMailer. Remove only our previous signing state before another message.
        if ($mailer->DKIM_private===$path) {
            $mailer->DKIM_domain=''; $mailer->DKIM_selector=''; $mailer->DKIM_identity='';
            $mailer->DKIM_private=''; $mailer->DKIM_passphrase='';
        }
        if (empty($settings['enabled'])) return;
        $from_domain=strtolower((string)substr(strrchr((string)$mailer->From,'@')?:'',1));
        if ($from_domain!==$domain || !empty($mailer->DKIM_domain)) return;
        $resolved=realpath($path);
        $root=realpath(dirname(rtrim(ABSPATH,'/\\')).'/roxy-private/mail-auth');
        $webroot=realpath(ABSPATH);
        if (!$resolved || !$root || !$webroot || !is_file($resolved) || !is_readable($resolved)
            || dirname($resolved)!==$root || str_starts_with($resolved,$webroot.DIRECTORY_SEPARATOR)
            || (fileperms($resolved)&0077)!==0) {
            self::warn(); return;
        }
        $mailer->DKIM_domain=$domain;
        $mailer->DKIM_selector=$selector;
        $mailer->DKIM_private=$resolved;
        $mailer->DKIM_passphrase='';
        // Omit i= so a later same-domain sender adjustment remains valid.
        $mailer->DKIM_identity='';
        $mailer->DKIM_copyHeaderFields=false;
    }

    private static function warn(): void {
        if (get_transient('roxy_suite_mail_auth_warning')) return;
        set_transient('roxy_suite_mail_auth_warning',1,HOUR_IN_SECONDS);
        error_log('Roxy Suite mail signing key is unavailable or not private. Existing transport continues; inspect mail authentication.');
    }
}
