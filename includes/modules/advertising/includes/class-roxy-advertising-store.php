<?php
namespace RoxyAdvertising;
if (!defined('ABSPATH')) exit;

final class Store {
    private const TYPES = ['advertiser'=>'roxy_advertiser','campaign'=>'roxy_ad_campaign','agreement'=>'roxy_ad_agreement','activity'=>'roxy_ad_activity'];

    public static function register(): void {
        foreach (self::TYPES as $type) register_post_type($type, [
            'public'=>false, 'publicly_queryable'=>false, 'show_ui'=>false, 'show_in_rest'=>false,
            'rewrite'=>false, 'query_var'=>false, 'supports'=>['title'],
            'map_meta_cap'=>true, 'capability_type'=>'post', 'exclude_from_search'=>true,
        ]);
    }

    public static function get(int $id, string $kind = ''): ?array {
        $post = get_post($id);
        if (!$post || $post->post_status !== 'private') return null;
        $actual = array_search($post->post_type, self::TYPES, true);
        if (!$actual || ($kind !== '' && $kind !== $actual)) return null;
        $data = get_post_meta($id, '_roxy_ad_data', true);
        return is_array($data) ? array_merge($data, ['id'=>$id, 'kind'=>$actual, 'name'=>$post->post_title]) : null;
    }

    public static function all(string $kind, array $filters = []): array {
        if (!isset(self::TYPES[$kind])) throw new \InvalidArgumentException('Unknown advertising record.');
        $posts = get_posts(['post_type'=>self::TYPES[$kind], 'post_status'=>'private', 'numberposts'=>-1,
            'orderby'=>'ID', 'order'=>'DESC', 'suppress_filters'=>false]);
        $rows = [];
        foreach ($posts as $post) {
            $row = self::get((int) $post->ID, $kind);
            if (!$row) continue;
            foreach ($filters as $key=>$value) if ((string) ($row[$key] ?? '') !== (string) $value) continue 2;
            $rows[] = $row;
        }
        return $rows;
    }

    public static function save(string $kind, array $input, int $id = 0): int {
        return self::locked('record:'.$kind.':'.$id, static function () use ($kind,$input,$id): int {
            if (!isset(self::TYPES[$kind])) throw new \InvalidArgumentException('Unknown advertising record.');
            $old = $id ? self::get($id, $kind) : null;
            if ($id && !$old) throw new \RuntimeException('Record no longer exists.');
            if ($old && isset($input['expected_modified']) && $input['expected_modified'] !== ($old['modified'] ?? '')) {
                throw new \RuntimeException('Someone updated this record. Reload it before saving.');
            }
            if ($kind === 'agreement' && $old && in_array($old['status'] ?? '', ['offered','accepted','approved'], true)) {
                throw new \RuntimeException('An offered agreement is preserved. Create a new agreement for changes.');
            }
            $data = self::clean($kind, array_merge($old ?? [], $input));
            if ($kind === 'campaign' || $kind === 'agreement') {
                if (!self::get((int) ($data['advertiser_id'] ?? 0), 'advertiser')) throw new \RuntimeException('Choose an advertiser.');
            }
            if ($kind === 'agreement') {
                $campaign = self::get((int) ($data['campaign_id'] ?? 0), 'campaign');
                if (!$campaign || (int) $campaign['advertiser_id'] !== (int) $data['advertiser_id']) throw new \RuntimeException('Choose a campaign belonging to this advertiser.');
            }
            if (($data['name'] ?? '') === '') throw new \RuntimeException('A name is required.');
            $data['modified'] = wp_generate_uuid4();
            $data['updated_at'] = current_time('mysql', true);
            $result = wp_insert_post(wp_slash(['ID'=>$id, 'post_type'=>self::TYPES[$kind], 'post_status'=>'private',
                'post_title'=>$data['name'], 'meta_input'=>['_roxy_ad_data'=>$data]]), true);
            if (is_wp_error($result)) throw new \RuntimeException($result->get_error_message());
            $saved = self::get((int) $result, $kind);
            if (!$saved || ($saved['modified'] ?? '') !== $data['modified']) throw new \RuntimeException('Advertising record could not be verified after saving.');
            if ($kind !== 'activity') self::log((int) $result, 'saved', ($id ? 'Updated ' : 'Created ').$kind.'.');
            return (int) $result;
        });
    }

    public static function clean(string $kind, array $input): array {
        $schemas = [
            'advertiser'=>['name','stage','contact','email','email_cc','phone','address','user_id','notes','next_followup','report_enabled','source_key'],
            'campaign'=>['name','advertiser_id','status','start_date','end_date','ongoing','ongoing_confirmed_on','seconds','total','billing_type','cadence','installment','paid_through','billing_current_as_of','placement','frequency','creative_status','creative_url','trade_value','trade_we_owe','trade_they_owe','trade_fulfilled','notes','source_key','review_required'],
            'agreement'=>['name','advertiser_id','campaign_id','terms','status','source_key'],
            'activity'=>['name','record_id','event','notes','actor_id','source_key'],
        ];
        $out = [];
        foreach ($schemas[$kind] ?? [] as $key) {
            $value = $input[$key] ?? '';
            if (!is_scalar($value)) throw new \InvalidArgumentException('Invalid field: '.$key);
            $value = (string) $value;
            if (in_array($key, ['advertiser_id','campaign_id','user_id','record_id','actor_id','seconds'], true)) $out[$key] = max(0,(int)$value);
            elseif (in_array($key,['total','installment','trade_value'],true)) $out[$key] = self::money($value);
            elseif (in_array($key,['report_enabled','trade_fulfilled','review_required','ongoing'],true)) $out[$key] = $value === '1' ? 1 : 0;
            elseif (in_array($key,['start_date','end_date','next_followup','paid_through','billing_current_as_of','ongoing_confirmed_on'],true)) $out[$key] = self::date($value);
            elseif ($key === 'email') {
                if ($value !== '' && !is_email($value)) throw new \InvalidArgumentException('Enter a valid email address.');
                $out[$key] = sanitize_email($value);
            } elseif ($key === 'email_cc') {
                $emails = preg_split('/[,;\s]+/',trim($value),-1,PREG_SPLIT_NO_EMPTY);
                foreach ($emails as $email) if (!is_email($email)) throw new \InvalidArgumentException('Enter valid additional email addresses.');
                $out[$key] = implode(', ',array_unique($emails));
            } elseif ($key === 'creative_url') $out[$key] = esc_url_raw($value, ['https']);
            elseif (in_array($key,['notes','terms','trade_we_owe','trade_they_owe','address'],true)) $out[$key] = sanitize_textarea_field($value);
            else $out[$key] = sanitize_text_field($value);
        }
        $enums = [
            'stage'=>['needs_review','prospect','active','inactive'],
            'status'=>$kind === 'agreement' ? ['draft'] : ['needs_review','draft','awaiting_acceptance','pending_approval','scheduled','active','paused','ended','cancelled'],
            'billing_type'=>['cash','trade','trial'], 'cadence'=>['one_time','monthly','annual'],
            'creative_status'=>['missing','uploaded','needs_revision','approved','running'],
        ];
        foreach ($enums as $key=>$allowed) if (array_key_exists($key,$out)) {
            if ($out[$key] === '') $out[$key] = $allowed[0];
            if (!in_array($out[$key],$allowed,true)) throw new \InvalidArgumentException('Invalid '.$key.'.');
        }
        if ($kind === 'campaign') {
            if ($out['ongoing'] && !$out['ongoing_confirmed_on']) $out['ongoing_confirmed_on']=current_datetime()->format('Y-m-d');
            if ($out['ongoing'] && $out['end_date']) throw new \InvalidArgumentException('An ongoing campaign has no end date. Clear its end date or turn off Ongoing.');
            if ($out['start_date'] && $out['end_date'] && $out['end_date'] < $out['start_date']) throw new \InvalidArgumentException('End date must follow start date.');
            if (in_array($out['status'], ['scheduled','active'],true)) {
                if (!$out['ongoing'] && (!$out['start_date'] || !$out['end_date'])) throw new \InvalidArgumentException('Scheduled and active campaigns need dates, or must be marked Ongoing.');
                if ($out['status']==='scheduled' && !$out['start_date']) throw new \InvalidArgumentException('A scheduled campaign needs a start date. Use Active for an existing ongoing arrangement.');
                $out['review_required'] = 0;
            }
        }
        if ($kind === 'advertiser' && $out['user_id'] && !get_userdata($out['user_id'])) throw new \InvalidArgumentException('The linked WordPress account does not exist.');
        return $out;
    }

    public static function outreach_draft(int $id): array {
        if (!self::get($id,'advertiser')) return [];
        $draft=get_post_meta($id,'_roxy_ad_outreach_draft',true);
        return is_array($draft) && ($draft['status']??'')==='draft' ? $draft : [];
    }

    public static function save_outreach_draft(int $id,string $kind,string $subject,string $body,?string $expected = null): array {
        return self::locked('outreach-draft:'.$id,static function () use ($id,$kind,$subject,$body,$expected): array {
            if (!self::get($id,'advertiser')) throw new \RuntimeException('Choose an advertiser.');
            if (!in_array($kind,['prospect','renewal','expiry'],true)) throw new \RuntimeException('Choose a message type.');
            $old=self::outreach_draft($id);
            if ($expected!==null && $expected!==($old['modified']??'')) throw new \RuntimeException('This draft changed. Reload it before saving.');
            $subject=sanitize_text_field($subject); $body=sanitize_textarea_field($body);
            if (!$subject || !$body) throw new \RuntimeException('Enter a subject and message.');
            $same=$old && $old['kind']===$kind && $old['subject']===$subject && $old['body']===$body;
            if ($same) return $old;
            $draft=['status'=>'draft','kind'=>$kind,'subject'=>$subject,'body'=>$body,'modified'=>wp_generate_uuid4(),
                'request_id'=>wp_generate_uuid4(),'updated_at'=>current_time('mysql',true)];
            update_post_meta($id,'_roxy_ad_outreach_draft',wp_slash($draft));
            if (self::outreach_draft($id)!==$draft) throw new \RuntimeException('Draft could not be verified after saving.');
            return $draft;
        });
    }

    public static function money(string $value): string {
        if ($value === '') return '';
        if (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D',$value)) throw new \InvalidArgumentException('Amounts must be nonnegative with up to two decimal places.');
        return number_format((float) $value,2,'.','');
    }

    public static function date(string $value): string {
        if ($value === '') return '';
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if (!$date || $date->format('Y-m-d') !== $value) throw new \InvalidArgumentException('Enter a valid date.');
        return $value;
    }

    public static function locked(string $key, callable $callback) {
        global $wpdb;
        $name = 'roxy_ads_'.substr(hash('sha256',$wpdb->prefix.':'.$key),0,48);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)',$name)) !== '1') throw new \RuntimeException('This record is busy. Try again.');
        try { return $callback(); }
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name)); }
    }

    public static function log(int $record_id, string $event, string $notes): void {
        self::save('activity', ['name'=>$event, 'record_id'=>$record_id, 'event'=>$event, 'notes'=>$notes, 'actor_id'=>get_current_user_id()]);
    }

    /** Internal transitions preserve the offered/accepted snapshot. Call only after authorization. */
    public static function transition(int $id, array $changes): void {
        $data = self::get($id);
        if (!$data) throw new \RuntimeException('Record not found.');
        $data = array_merge($data,$changes,['modified'=>wp_generate_uuid4(),'updated_at'=>current_time('mysql',true)]);
        update_post_meta($id,'_roxy_ad_data',wp_slash($data));
        if (get_post_meta($id,'_roxy_ad_data',true) !== $data) throw new \RuntimeException('The change could not be verified.');
    }

    public static function import(array $payload): array {
        return self::locked('import',static function () use ($payload): array {
            $counts = ['advertisers'=>0,'campaigns'=>0,'skipped'=>0];
            foreach ($payload['advertisers'] ?? [] as $row) {
                $key = (string)($row['source_key'] ?? '');
                if (!$key) throw new \RuntimeException('Import record needs a source identifier.');
                $existing = self::all('advertiser',['source_key'=>$key]);
                if ($existing) { $id=(int)$existing[0]['id']; $counts['skipped']++; }
                else {
                    $row['report_enabled']=0; $row['user_id']=0;
                    $id=self::save('advertiser',$row); $counts['advertisers']++;
                }
                foreach ($row['campaigns'] ?? [] as $campaign) {
                    if (self::all('campaign',['source_key'=>$campaign['source_key'] ?? ''])) { $counts['skipped']++; continue; }
                    $campaign['advertiser_id']=$id; $campaign['status']='needs_review'; $campaign['review_required']=1;
                    $campaign['name']=$campaign['name'] ?? $campaign['title'] ?? $row['name'].' advertising';
                    self::save('campaign',$campaign); $counts['campaigns']++;
                }
            }
            return $counts;
        });
    }
}
