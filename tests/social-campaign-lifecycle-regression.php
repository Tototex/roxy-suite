<?php
namespace RoxySocial {
    final class Store {
        public static array $rows=[];
        public static function upsert(array $row): int { self::$rows[$row['post_key']]=$row+['status'=>'draft','id'=>count(self::$rows)+1]; return count(self::$rows); }
        public static function campaign_rows($key): array { return array_values(self::$rows); }
        public static function all_recent(): array { return []; }
    }
    final class Hangar {
        public static bool $connected=false;
        public static function has_credentials(): bool { return self::$connected; }
        public static function search($title): array { return [
            ['asset_id'=>1,'filename'=>'FixtureFilm_9x16.mp4','asset_name'=>'Fixture Film','start_date'=>'2026-01-01'],
            ['asset_id'=>2,'filename'=>'FixtureFilm_9x16.mov','asset_name'=>'Fixture Film','start_date'=>'2026-01-01'],
            ['asset_id'=>3,'filename'=>'FixtureFilm_4x5.mp4','asset_name'=>'Fixture Film','start_date'=>'2026-01-01'],
        ]; }
    }
    final class AI { public static function queue_campaign($key): void {} }
    final class Google { public static function date($s) { try { return new \DateTimeImmutable($s, wp_timezone()); } catch (\Exception $e) { return null; } } }
}
namespace {
    define('ABSPATH',__DIR__);
    define('HOUR_IN_SECONDS',3600);
    $GLOBALS['hooks']=[]; $GLOBALS['events']=[];
    function add_action($hook,$callback,...$args){$GLOBALS['hooks'][$hook]=$callback;}
    function get_post($id){return $GLOBALS['posts'][$id]??null;}
    function get_post_meta($id,$key,$single=true){return $GLOBALS['meta'][$id][$key]??'';}
    function wp_timezone(){return new DateTimeZone('America/Los_Angeles');}
    function wp_next_scheduled($hook,$args){return isset($GLOBALS['events'][$hook.json_encode($args)])?123:false;}
    function wp_schedule_single_event($when,$hook,$args){$GLOBALS['events'][$hook.json_encode($args)]=[$when,$hook,$args];return true;}
    function get_posts($args){return array_values($GLOBALS['posts']);}
    function get_the_post_thumbnail_url(...$args){return 'https://example.test/poster.jpg';}
    function get_permalink($id){return 'https://example.test/showings/'.$id.'/';}
    function sanitize_title($text){return strtolower(str_replace(' ','-',$text));}
    function wp_list_pluck($posts,$key){return array_map(static fn($p)=>$p->$key,$posts);}
    function wp_date($format,$stamp,$tz=null){return (new DateTimeImmutable('@'.$stamp))->setTimezone($tz??wp_timezone())->format($format);}
    function remove_accents($text){return $text;}
    require $argv[1]??dirname(__DIR__).'/includes/modules/social-publisher/includes/class-roxy-social-campaigns.php';
    $checks=0;
    $check=static function($ok,$label)use(&$checks){if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS: $label\n";};
    RoxySocial\Campaigns::init();
    $check(isset($GLOBALS['hooks']['added_post_meta'],$GLOBALS['hooks']['updated_post_meta'],$GLOBALS['hooks']['roxy_social_generate_showing_campaign']),'added/updated showtimes register deferred generation');
    $friday=(new DateTimeImmutable('now',wp_timezone()))->modify('next friday')->modify('+14 days')->setTime(19,30);
    foreach([1,2,3] as $i){$GLOBALS['posts'][$i]=(object)['ID'=>$i,'post_type'=>'roxy_showing','post_status'=>'publish','post_title'=>'Fixture Film'];$GLOBALS['meta'][$i]=['_roxy_start'=>$friday->modify('+'.($i-1).' days')->format('Y-m-d\\TH:i'),'_roxy_trailer_url'=>'https://youtube.com/watch?v=fixture'];}
    RoxySocial\Campaigns::showtime_saved(1,1,'_roxy_start',$GLOBALS['meta'][1]['_roxy_start']);
    RoxySocial\Campaigns::showtime_saved(1,1,'_roxy_start',$GLOBALS['meta'][1]['_roxy_start']);
    $check(count($GLOBALS['events'])===1,'repeated metadata notifications queue one generation');
    RoxySocial\Campaigns::showtime_saved(1,1,'unrelated','value');
    $GLOBALS['posts'][2]->post_status='draft';
    RoxySocial\Campaigns::showtime_saved(1,2,'_roxy_start',$GLOBALS['meta'][2]['_roxy_start']);
    $check(count($GLOBALS['events'])===1,'drafts and unrelated metadata never queue campaigns');
    $GLOBALS['posts'][2]->post_status='publish';
    RoxySocial\Campaigns::generate_for_showing(1);
    $check(count(RoxySocial\Store::$rows)===5,'completed weekend creates five drafts');
    $types=array_count_values(array_column(RoxySocial\Store::$rows,'media_type'));
    $check(($types['video_link']??0)===2 && ($types['image']??0)===3,'weekly campaign includes two trailer slots and three image slots');
    RoxySocial\Campaigns::generate_for_showing(3);
    $check(count(RoxySocial\Store::$rows)===5,'later sibling notification does not duplicate campaign keys');
    $GLOBALS['events']=[]; RoxySocial\Hangar::$connected=true;
    RoxySocial\Campaigns::auto_assign_media('fixture','Fixture Film',1);
    $events=array_values($GLOBALS['events']);
    $check(count($events)===2,'automatic media assignment preserves the three image posts');
    $check(array_column(array_column($events,2),3)===[1,3],'only MP4 videos are selected, excluding MOV');
    RoxySocial\Store::$rows=[];
    RoxySocial\Hangar::$connected=false;
    foreach([1=>10,2=>12,3=>14] as $i=>$hour){
        $GLOBALS['posts'][$i]->post_title='Holiday Showcase - '.sprintf('%02d:00',$hour);
        $GLOBALS['meta'][$i]['_roxy_start']=$friday->modify('+1 day')->setTime($hour,0)->format('Y-m-d\TH:i');
    }
    foreach([1,2,3] as $i) RoxySocial\Campaigns::generate_for_showing($i);
    $check(count(RoxySocial\Store::$rows)===4,'time-labelled siblings create one campaign, not three');
    foreach(RoxySocial\Store::$rows as $row){
        $check($row['showing_ids']==='1,2,3','each grouped draft includes all performances');
        $verified=RoxySocial\Campaigns::verified_showtimes($row);
        $check(count($verified)===3,'grouped titles pass canonical schedule verification');
        if(str_ends_with($row['post_key'],'-fri')) $check(str_starts_with($row['post_text'],'Coming this weekend'),'Friday does not claim a Saturday show is playing now');
    }
    $GLOBALS['posts'][1]->post_title='Unrelated - 11:00';
    $check(RoxySocial\Campaigns::campaign_title($GLOBALS['posts'][1])==='Unrelated - 11:00','mismatched suffix never merges a different title');
    $showings=array_values($GLOBALS['posts']);
    $advance=$friday->modify('-2 days');
    $check(RoxySocial\Campaigns::default_post_time($advance,$showings,true)->format('H:i')==='17:00','advance event posts default to 5pm');
    $check(RoxySocial\Campaigns::default_post_time($advance,$showings,false)->format('H:i')==='10:00','movie posts retain 10am');
    $check(RoxySocial\Campaigns::default_post_time($friday->modify('+1 day'),$showings,true)->format('H:i')==='08:00','day-of event defaults to 8am');
    $GLOBALS['meta'][1]['_roxy_start']=$friday->modify('+1 day')->setTime(7,0)->format('Y-m-d\TH:i');
    $check(RoxySocial\Campaigns::default_post_time($friday->modify('+1 day'),$showings,true)->format('H:i')==='06:00','early events publish one hour before first performance');
    require $argv[2]??dirname(__DIR__).'/includes/modules/social-publisher/includes/class-roxy-social-unified.php';
    $check(RoxySocial\Unified::nearby('2026-12-01 10:00:00','2026-12-01 12:59:00'),'conflict warning detects less than three hours');
    $check(!RoxySocial\Unified::nearby('2026-12-01 10:00:00','2026-12-01 13:00:00'),'three-hour separation is permitted');
    $check(!RoxySocial\Unified::nearby('2026-12-01 10:00:00','2026-12-01 17:00:00'),'morning movie and evening event do not conflict');
    echo "Passed $checks campaign lifecycle checks.\n";
}
