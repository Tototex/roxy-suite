<?php
namespace RoxyAdvertising;
if (!defined('ABSPATH')) exit;

final class Email {
    public static function init(): void {
        add_filter('woocommerce_email_headers',[self::class,'invoice_headers'],20,4);
        add_filter('roxy_grosses_advertiser_email_headers',[self::class,'headers']);
        // Apply after SMTP plugins enforce their site-wide sender. Transport and credentials stay unchanged.
        add_action('phpmailer_init',[self::class,'apply_identity'],PHP_INT_MAX);
    }

    public static function validate_settings(array $input): array {
        $result=[];
        foreach (['sender_email','reply_to_email'] as $key) {
            $value=trim((string)($input[$key]??''));
            if ($value!=='' && (!is_email($value) || preg_match('/[\r\n]/',$value))) {
                throw new \InvalidArgumentException('Enter valid advertising sender and reply email addresses.');
            }
            $result[$key]=$value===''?'':sanitize_email($value);
        }
        $name=(string)($input['sender_name']??'');
        if (preg_match('/[\r\n<>]/',$name)) throw new \InvalidArgumentException('Enter a sender name without email headers or angle brackets.');
        $result['sender_name']=sanitize_text_field($name);
        $result['sender_enabled']=empty($input['sender_enabled'])?0:1;
        return $result;
    }

    public static function headers($headers): array {
        $identity=self::validate_settings(Module::settings());
        if (is_string($headers)) $headers=preg_split('/\r?\n/',$headers,-1,PREG_SPLIT_NO_EMPTY);
        $headers=is_array($headers)?$headers:[];
        $use_sender=!empty($identity['sender_enabled']) && $identity['sender_email']!=='';
        if (!$use_sender && $identity['reply_to_email']==='') return $headers;
        $headers=array_values(array_filter($headers,static fn($h)=>!preg_match($use_sender?'/^(From|Reply-To|X-Roxy-Advertising):/i':'/^(Reply-To|X-Roxy-Advertising):/i',trim((string)$h))));
        $headers[]='X-Roxy-Advertising: 1';
        if ($use_sender) $headers[]='From: '.($identity['sender_name']!==''?$identity['sender_name'].' <'.$identity['sender_email'].'>':$identity['sender_email']);
        if ($identity['reply_to_email']!=='') $headers[]='Reply-To: '.$identity['reply_to_email'];
        return $headers;
    }

    public static function invoice_headers($headers,string $email_id,$order,$email=null) {
        if (!is_object($order) || !is_callable([$order,'get_meta']) || !$order->get_meta('_roxy_advertiser_id')) return $headers;
        return implode("\r\n",self::headers($headers))."\r\n";
    }

    public static function apply_identity($mailer): void {
        $advertising=false;
        foreach ($mailer->getCustomHeaders() as $header) {
            if (strcasecmp((string)$header[0],'X-Roxy-Advertising')===0 && trim((string)$header[1])==='1') $advertising=true;
        }
        if (!$advertising) return;
        $identity=self::validate_settings(Module::settings());
        if (!empty($identity['sender_enabled']) && $identity['sender_email']!=='') $mailer->setFrom($identity['sender_email'],$identity['sender_name'],false);
        if ($identity['reply_to_email']!=='') {
            $mailer->clearReplyTos();
            $mailer->addReplyTo($identity['reply_to_email'],$identity['sender_name']);
        }
    }
}
