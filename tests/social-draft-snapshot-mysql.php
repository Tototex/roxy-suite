<?php
// Actual Store/Campaigns methods, temporary SQL rows only; no AI/media provider calls.
global $wpdb;
$root=$args[0]??dirname(__DIR__);
$source=file_get_contents($root.'/includes/modules/social-publisher/includes/class-roxy-social-store.php');
$source=str_replace(['final class Store {','wp_get_attachment_url('],['final class DraftFixtureStore {','\\roxy_snapshot_attachment_url('],$source);
eval(substr($source,5));
$campaign=file_get_contents($root.'/includes/modules/social-publisher/includes/class-roxy-social-campaigns.php');
$campaign=str_replace(['final class Campaigns {','Store::',"get_option('roxy_social_auto_approve', false)",'AI::enabled()','self::verified_caption_schedule($draft)'],['final class SnapshotFixtureCampaigns {','DraftFixtureStore::','\\roxy_snapshot_auto_approve()','\\roxy_snapshot_ai_enabled()','\\roxy_snapshot_schedule_verified()'],$campaign);
eval(substr($campaign,5));
$hangar=file_get_contents($root.'/includes/modules/social-publisher/includes/class-roxy-social-hangar.php');
$hangar=str_replace(['final class Hangar {','Store::','wp_get_attachment_url(','wp_delete_attachment('],['final class SnapshotFixtureHangar {','DraftFixtureStore::','\\roxy_snapshot_attachment_url(','\\roxy_snapshot_delete_attachment('],$hangar);
eval(substr($hangar,5));
function roxy_snapshot_attachment_url($id){return $GLOBALS['snapshot_attachment_urls'][$id]??'https://fixture.test/'.$id.'.jpg';}
function roxy_snapshot_delete_attachment($id,$force){$GLOBALS['snapshot_deleted_attachments'][]=(int)$id;return true;}
function roxy_snapshot_auto_approve(){return true;}
function roxy_snapshot_ai_enabled(){return $GLOBALS['snapshot_ai_enabled']??true;}
function roxy_snapshot_schedule_verified(){return $GLOBALS['snapshot_schedule_verified']??true;}
function roxy_snapshot_check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
function roxy_snapshot_row($overrides=[]){
    global $wpdb;
    $table=\RoxySocial\DraftFixtureStore::table_name();
    $wpdb->query("DELETE FROM `$table`");
    $data=array_merge(['id'=>1,'campaign_key'=>'fixture-20261009','post_key'=>'fixture-post','showing_ids'=>'','platform'=>'both','scheduled_for'=>'2026-10-05 10:00:00','status'=>'draft','ai_status'=>'pending','post_text'=>'Original fixture caption','media_type'=>'image','media_url'=>'https://fixture.test/original.jpg','publish_facebook_story'=>0,'hangar_asset_id'=>111,'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')],$overrides);
    if(!$wpdb->insert($table,$data))throw new RuntimeException('Fixture insert failed');
    return \RoxySocial\DraftFixtureStore::find(1);
}
$prefix=$wpdb->prefix;
$fixture_prefix='roxy_draft_fixture_'.bin2hex(random_bytes(5)).'_';
$table=$fixture_prefix.\RoxySocial\DraftFixtureStore::TABLE;
$queue_table=$fixture_prefix.'roxy_social_media_cleanup';
$real_table=\RoxySocial\Store::table_name();
$production_before=hash('sha256',serialize($wpdb->get_results("SELECT * FROM `$real_table` ORDER BY id",ARRAY_A)));
$suppressed=$wpdb->suppress_errors(true);
try {
    if(false===$wpdb->query("CREATE TEMPORARY TABLE `$table` LIKE `$real_table`")||false===$wpdb->query("CREATE TEMPORARY TABLE `$queue_table` (attachment_id BIGINT UNSIGNED NOT NULL, social_post_id BIGINT UNSIGNED NOT NULL, cleanup_after DATETIME NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (attachment_id), KEY cleanup_after (cleanup_after), KEY social_post_id (social_post_id))"))throw new RuntimeException('Temporary schema clone failed');
    $wpdb->prefix=$fixture_prefix;
    $row=roxy_snapshot_row();
    roxy_snapshot_check((int)$row['publish_facebook_story']===0,'image drafts do not enable Facebook Story publishing');
    $video_id=\RoxySocial\DraftFixtureStore::upsert(['campaign_key'=>'fixture-20261009','post_key'=>'fixture-video','showing_ids'=>'','scheduled_for'=>'2026-10-05 10:00:00','post_text'=>'Video fixture','media_type'=>'video','media_url'=>'https://fixture.test/video.mp4']);
    roxy_snapshot_check($video_id>0&&(int)\RoxySocial\DraftFixtureStore::find($video_id)['publish_facebook_story']===1,'generated video drafts enable direct Facebook Story publishing by default');
    $row=roxy_snapshot_row(['media_type'=>'video','publish_facebook_story'=>1]);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_draft(1,'Intentional Story','2026-10-06 10:00:00',null,null,\RoxySocial\DraftFixtureStore::draft_revision($row),null,true)
        &&(int)\RoxySocial\DraftFixtureStore::find(1)['publish_facebook_story']===1,'explicit video Story preference persists with the draft');
    $row=\RoxySocial\DraftFixtureStore::find(1);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_draft(1,'Feed only after media change','2026-10-06 10:00:00','https://fixture.test/poster.jpg','image',\RoxySocial\DraftFixtureStore::draft_revision($row),null,true)
        &&(int)\RoxySocial\DraftFixtureStore::find(1)['publish_facebook_story']===0,'changing a video draft to an image clears its Story preference');
    $row=roxy_snapshot_row();
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::save_ai_result($row,'Generated fixture caption')&&\RoxySocial\DraftFixtureStore::find(1)['ai_status']==='ready','unchanged pending draft accepts AI text and readiness together');
    $row=roxy_snapshot_row(['ai_status'=>'ready']);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::replace_generated_caption($row,'Reviewed generated caption')&&\RoxySocial\DraftFixtureStore::find(1)['hangar_asset_id']===$row['hangar_asset_id']&&\RoxySocial\DraftFixtureStore::find(1)['status']==='draft','reviewed AI replacement preserves media and stays unapproved');
    foreach ([['ai_status'=>'manual'],['status'=>'approved'],['facebook_post_id'=>'123'],['instagram_container_id'=>'123']] as $override) {
        $row=roxy_snapshot_row($override);
        roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::replace_generated_caption($row,'Replacement'), 'AI replacement preserves manual/approved/remote state: '.json_encode($override));
    }
    $row=roxy_snapshot_row(['ai_status'=>'ready']);$wpdb->update($table,['post_text'=>'New manager edit'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::replace_generated_caption($row,'Replacement'),'reviewed preview cannot overwrite a newer edit');
    $row=roxy_snapshot_row();$wpdb->update($table,['post_text'=>'Manual edit'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::save_ai_result($row,'Stale generated caption')&&\RoxySocial\DraftFixtureStore::find(1)['post_text']==='Manual edit','same-second manual edit rejects stale AI result');
    $row=roxy_snapshot_row();$wpdb->update($table,['status'=>'approved'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::save_ai_result($row,'Stale generated caption'),'manager approval during AI work freezes approved text');
    $row=roxy_snapshot_row();$wpdb->update($table,['media_url'=>'https://fixture.test/new.jpg'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::save_ai_result($row,'Stale generated caption'),'media change also invalidates AI snapshot');
    $row=roxy_snapshot_row();
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::save_ai_result($row,'','AI failed')&&\RoxySocial\DraftFixtureStore::find(1)['status']==='needs_review','failed AI enters review, not ready auto-approval');
    \RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='needs_review','auto-approval cannot rescue a Needs Review job');
    $row=roxy_snapshot_row(['ai_status'=>'ready']);\RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='approved','ready unchanged new draft can still auto-approve');
    $row=roxy_snapshot_row();\RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='draft','pending AI draft cannot auto-approve');
    roxy_snapshot_row(['ai_status'=>'ready','hangar_asset_id'=>null]);\RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='draft','auto-approval waits for assigned Hangar media, not fallback poster');
    $GLOBALS['snapshot_ai_enabled']=false;roxy_snapshot_row(['ai_status'=>'manual']);\RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='draft','manual edits require approval even with AI disabled');$GLOBALS['snapshot_ai_enabled']=true;
    foreach(['facebook_post_id','instagram_media_id','instagram_container_id','last_error'] as $field){roxy_snapshot_row(['ai_status'=>'ready',$field=>'123']);\RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='draft','existing publication/review evidence blocks automatic approval: '.$field);}
    $row=roxy_snapshot_row();$wpdb->update($table,['post_text'=>'Newer caption'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::approve_snapshot($row),'stale automatic approval cannot approve unseen caption');
    $row=roxy_snapshot_row();$wpdb->update($table,['status'=>'approved'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_imported_media(1,999,'image',null,123,'fixture.jpg',$row),'approval while media downloads rejects late assignment');
    $row=roxy_snapshot_row();$wpdb->update($table,['media_url'=>'https://fixture.test/manual.jpg'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_imported_media(1,999,'image',null,123,'fixture.jpg',$row),'manual media replacement rejects stale download');
    $row=roxy_snapshot_row();
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_imported_media(1,999,'image',null,123,'fixture.jpg',$row)&&\RoxySocial\DraftFixtureStore::find(1)['media_url']==='https://fixture.test/999.jpg','unchanged draft still accepts imported media');
    // Reproduce a committed UPDATE whose Store read-back fails. Hangar must
    // preserve the newly uploaded attachment after its confirming lookup sees it.
    $row=roxy_snapshot_row();$did_update=false;$failed_readback=false;
    $fail_committed_readback=static function($query) use (&$did_update,&$failed_readback,$table) {
        if (strpos($query,'UPDATE '.$table.' SET')===0) $did_update=true;
        if ($did_update && strpos($query,'SELECT * FROM '.$table.' WHERE id = 1')===0) {
            $failed_readback=true;
            return str_replace($table,'roxy_missing_social_readback_fixture',$query);
        }
        return $query;
    };
    add_filter('query',$fail_committed_readback);
    $committed_result=\RoxySocial\DraftFixtureStore::update_imported_media(1,9600,'image',null,960,'committed.jpg',$row);
    remove_filter('query',$fail_committed_readback);
    roxy_snapshot_check(!$committed_result&&$failed_readback&&\RoxySocial\DraftFixtureStore::find(1)['media_url']==='https://fixture.test/9600.jpg','import assignment commits even though Store read-back reports failure');
    $cleanup=new ReflectionMethod(\RoxySocial\SnapshotFixtureHangar::class,'cleanup_failed_import');if (PHP_VERSION_ID < 80100) $cleanup->setAccessible(true);
    $cleanup->invoke(null,1,9600);
    roxy_snapshot_check(!in_array(9600,$GLOBALS['snapshot_deleted_attachments']??[],true),'uncertain committed media assignment is retained after read-back failure');

    // Verified absence permits cleanup; query errors and malformed rows do not.
    roxy_snapshot_row();
    $cleanup->invoke(null,1,9601);
    roxy_snapshot_check(in_array(9601,$GLOBALS['snapshot_deleted_attachments']??[],true),'confirmed-unreferenced imported attachment is deleted');
    roxy_snapshot_row();
    $fail_reference_read=static function($query) use ($table) {
        if (strpos($query,'SELECT id, media_url, media_urls, temporary_attachment_id FROM '.$table)===0)
            return str_replace($table,'roxy_missing_social_reference_fixture',$query);
        return $query;
    };
    add_filter('query',$fail_reference_read);$cleanup->invoke(null,1,9602);remove_filter('query',$fail_reference_read);
    roxy_snapshot_check(!in_array(9602,$GLOBALS['snapshot_deleted_attachments']??[],true),'reference query failure preserves imported attachment');
    $malform_reference_read=static function($query) use ($table) {
        if (strpos($query,'SELECT id, media_url, media_urls, temporary_attachment_id FROM '.$table)===0)
            return str_replace('SELECT id, media_url, media_urls, temporary_attachment_id','SELECT id',$query);
        return $query;
    };
    add_filter('query',$malform_reference_read);$cleanup->invoke(null,1,9603);remove_filter('query',$malform_reference_read);
    roxy_snapshot_check(!in_array(9603,$GLOBALS['snapshot_deleted_attachments']??[],true),'malformed reference row preserves imported attachment');
    $row=roxy_snapshot_row(['media_url'=>'https://fixture.test/another.jpg','media_urls'=>wp_json_encode(['https://fixture.test/another.jpg'])]);
    $other=$row;$other['id']=2;$other['post_key']='another-fixture-post';$other['media_url']='https://fixture.test/another.jpg';$other['media_urls']=wp_json_encode(['https://fixture.test/another.jpg','https://fixture.test/shared.jpg']);$other['temporary_attachment_id']=null;
    if(!$wpdb->insert($table,$other))throw new RuntimeException('Could not insert second-draft attachment-reference fixture');
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::imported_media_is_referenced(1,9604,'https://fixture.test/shared.jpg')===true,'attachment referenced by a different draft is retained');
    $GLOBALS['snapshot_attachment_urls'][9604]='https://fixture.test/shared.jpg';
    $cleanup->invoke(null,1,9604);
    unset($GLOBALS['snapshot_attachment_urls'][9604]);
    roxy_snapshot_check(!in_array(9604,$GLOBALS['snapshot_deleted_attachments']??[],true),'cleanup does not delete an attachment referenced by another draft');
    $row=roxy_snapshot_row(['status'=>'approved']);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_imported_media(1,998,'video',null,124,'scheduled.mp4',$row)&&\RoxySocial\DraftFixtureStore::find(1)['status']==='approved'&&\RoxySocial\DraftFixtureStore::find(1)['media_url']==='https://fixture.test/998.jpg'&&(int)\RoxySocial\DraftFixtureStore::find(1)['publish_facebook_story']===1,'approved unpublished video import enables direct Facebook Story publishing without losing approval');
    $row=roxy_snapshot_row(['status'=>'approved','facebook_post_id'=>'remote-123']);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_imported_media(1,997,'video',null,125,'scheduled.mp4',$row),'approved post with a remote platform ID remains frozen');
    $row=roxy_snapshot_row(['media_type'=>'video','temporary_attachment_id'=>2147483001,'cleanup_after'=>'2026-10-01 00:00:00']);
    $minimum_deadline=current_datetime()->modify('+71 hours 59 minutes')->format('Y-m-d H:i:s');
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_draft(1,'Manager caption','2026-10-06 10:00:00','https://fixture.test/replacement.jpg','image',\RoxySocial\DraftFixtureStore::draft_revision($row))&&\RoxySocial\DraftFixtureStore::find(1)['temporary_attachment_id']===null,'manual media replacement detaches imported video pointer');
    $queued=$wpdb->get_row($wpdb->prepare("SELECT attachment_id, social_post_id, cleanup_after FROM `$queue_table` WHERE attachment_id = %d",2147483001),ARRAY_A);
    roxy_snapshot_check(is_array($queued)&&(int)$queued['social_post_id']===1&&(string)$queued['cleanup_after']>=$minimum_deadline,'detached video is durably queued for a fresh 72-hour grace period');
    $row=roxy_snapshot_row(['media_type'=>'video','temporary_attachment_id'=>2147483002,'cleanup_after'=>'2026-10-01 00:00:00']);
    $wpdb->query("DROP TEMPORARY TABLE `$queue_table`");
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_draft(1,'Must not detach','2026-10-06 10:00:00','https://fixture.test/replacement.jpg','image',\RoxySocial\DraftFixtureStore::draft_revision($row))&&(int)\RoxySocial\DraftFixtureStore::find(1)['temporary_attachment_id']===2147483002,'queue write failure preserves existing media ownership pointer');
    $wpdb->query("CREATE TEMPORARY TABLE `$queue_table` (attachment_id BIGINT UNSIGNED NOT NULL, social_post_id BIGINT UNSIGNED NOT NULL, cleanup_after DATETIME NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (attachment_id), KEY cleanup_after (cleanup_after), KEY social_post_id (social_post_id))");
    $row=roxy_snapshot_row(['media_type'=>'video','temporary_attachment_id'=>2147483003,'cleanup_after'=>'2026-10-01 00:00:00']);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::delete_unposted(1)===0&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `$queue_table` WHERE attachment_id = %d",2147483003))===1,'deleting an unposted draft retains cleanup tracking for its video');
    $row=roxy_snapshot_row(['media_type'=>'video','temporary_attachment_id'=>2147483004,'cleanup_after'=>'2026-10-01 00:00:00']);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_imported_media(1,8888,'video','2099-01-01 00:00:00',123,'replacement.mp4',$row)&&(int)\RoxySocial\DraftFixtureStore::find(1)['temporary_attachment_id']===8888&&(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `$queue_table` WHERE attachment_id = %d",2147483004))===1,'replacing imported video queues old attachment and tracks the new one');
    $wpdb->delete($queue_table,['attachment_id'=>2147483005]);
    $row=roxy_snapshot_row(['media_type'=>'video','temporary_attachment_id'=>2147483005,'cleanup_after'=>'2026-10-01 00:00:00']);
    $minimum_clear_deadline=current_datetime()->modify('+71 hours 59 minutes')->format('Y-m-d H:i:s');
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::clear_media(1)===0&&\RoxySocial\DraftFixtureStore::find(1)['temporary_attachment_id']===null,'manual clear detaches temporary video media from the draft');
    $cleared_video=$wpdb->get_row($wpdb->prepare("SELECT social_post_id, cleanup_after FROM `$queue_table` WHERE attachment_id = %d",2147483005),ARRAY_A);
    roxy_snapshot_check(is_array($cleared_video)&&(int)$cleared_video['social_post_id']===1&&(string)$cleared_video['cleanup_after']>=$minimum_clear_deadline,'manual clear queues its detached video with a fresh 72-hour cleanup grace period');
    $row=roxy_snapshot_row(['media_type'=>'video','temporary_attachment_id'=>2147483006,'cleanup_after'=>'2026-10-01 00:00:00']);
    $wpdb->query("DROP TEMPORARY TABLE `$queue_table`");
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::clear_media(1)===null&&(int)\RoxySocial\DraftFixtureStore::find(1)['temporary_attachment_id']===2147483006,'cleanup queue failure preserves media on a draft when manually clearing it');
    $wpdb->query("CREATE TEMPORARY TABLE `$queue_table` (attachment_id BIGINT UNSIGNED NOT NULL, social_post_id BIGINT UNSIGNED NOT NULL, cleanup_after DATETIME NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (attachment_id), KEY cleanup_after (cleanup_after), KEY social_post_id (social_post_id))");
    $row=roxy_snapshot_row();\RoxySocial\DraftFixtureStore::save_ai_result($row,'Generated caption first');
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_imported_media(1,999,'image',null,123,'fixture.jpg',$row)&&\RoxySocial\DraftFixtureStore::find(1)['post_text']==='Generated caption first','AI-first completion safely rebases media without losing generated text');
    $row=roxy_snapshot_row();\RoxySocial\DraftFixtureStore::update_draft(1,'Manager caption','2026-10-05 10:00:00',null,null,\RoxySocial\DraftFixtureStore::draft_revision($row));
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_imported_media(1,999,'image',null,123,'fixture.jpg',$row),'media rebase never overrides a manual caption edit');
    $row=roxy_snapshot_row(['status'=>'approved','ai_status'=>'ready']);$revision=\RoxySocial\DraftFixtureStore::draft_revision($row);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_draft(1,'Manager edit','2026-10-06 10:00:00',null,null,$revision)&&\RoxySocial\DraftFixtureStore::find(1)['status']==='draft','manual edit revokes prior approval');
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_draft(1,'Stale edit','2026-10-06 10:00:00',null,null,$revision),'second old form cannot overwrite newer save');
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_draft(1,'No revision','2026-10-06 10:00:00'),'missing form revision fails closed');
    $current=\RoxySocial\DraftFixtureStore::find(1);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::save_ai_result($current,'Unexpected AI overwrite'),'queued AI cannot replace completed manual caption');
    \RoxySocial\DraftFixtureStore::upsert(['campaign_key'=>'fixture-20261009','post_key'=>'fixture-post','showing_ids'=>'','scheduled_for'=>'2026-10-07 10:00:00','post_text'=>'Regenerated source caption']);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['post_text']==='Manager edit','campaign regeneration preserves completed manual caption');
    $row=roxy_snapshot_row();$revision=\RoxySocial\DraftFixtureStore::draft_revision($row);
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::update_status(1,'approved',$revision),'manager can approve exactly the displayed snapshot');
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_status(1,'draft',$revision),'stale status link cannot change newer row');
    $row=roxy_snapshot_row(['status'=>'needs_review','last_error'=>'REMOVAL_OUTCOME_UNCERTAIN: verify provider state','facebook_post_id'=>'possibly-live']);$revision=\RoxySocial\DraftFixtureStore::draft_revision($row);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_status(1,'approved',$revision)
        &&!\RoxySocial\DraftFixtureStore::update_draft(1,'Attempted reset','2026-10-06 10:00:00',null,null,$revision)
        &&\RoxySocial\DraftFixtureStore::delete_unposted(1)===null
        &&(string)\RoxySocial\DraftFixtureStore::find(1)['last_error']==='REMOVAL_OUTCOME_UNCERTAIN: verify provider state',
        'ambiguous remote removal cannot be approved, edited, or deleted through Store mutations');
    $row=roxy_snapshot_row(['status'=>'publishing']);$revision=\RoxySocial\DraftFixtureStore::draft_revision($row);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_status(1,'approved',$revision)&&\RoxySocial\DraftFixtureStore::delete_unposted(1)===null&&\RoxySocial\DraftFixtureStore::clear_media(1)===null,'publishing draft cannot be approved, deleted or have media removed');
    $row=roxy_snapshot_row(['status'=>'posted','facebook_post_id'=>'123']);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_draft(1,'Invalid edit','2026-10-06 10:00:00',null,null,\RoxySocial\DraftFixtureStore::draft_revision($row)),'posted payload stays frozen');
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::update_text(1,'Invalid text')&&!\RoxySocial\DraftFixtureStore::update_media(1,999,'invalid.jpg')&&!\RoxySocial\DraftFixtureStore::update_ai_status(1,'pending'),'legacy mutators cannot rewrite published payload');
    $GLOBALS['snapshot_schedule_verified']=false;$GLOBALS['snapshot_ai_enabled']=true;
    $row=roxy_snapshot_row(['ai_status'=>'ready']);\RoxySocial\SnapshotFixtureCampaigns::maybe_auto_approve(1);
    // Caption schedule mismatches are advisory; they no longer block otherwise ready campaigns.
    roxy_snapshot_check(\RoxySocial\DraftFixtureStore::find(1)['status']==='approved','advisory caption schedule check does not block an otherwise ready campaign');
    $GLOBALS['snapshot_schedule_verified']=true;
    $row=roxy_snapshot_row(['ai_status'=>'ready']);$wpdb->update($table,['post_text'=>'Changed caption'],['id'=>1]);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::review_snapshot($row,'Stale schedule'),'stale schedule rejection cannot overwrite newer snapshot');
    $row=roxy_snapshot_row(['status'=>'approved','ai_status'=>'ready']);
    roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::review_snapshot($row,'Late error'),'background schedule rejection cannot demote an approved snapshot');
    $row=roxy_snapshot_row();$claim=\RoxySocial\DraftFixtureStore::acquire_publish_lock(1);$first=$wpdb;$second=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$second->prefix=$fixture_prefix;
    try {$wpdb=$second;roxy_snapshot_check(!\RoxySocial\DraftFixtureStore::save_ai_result($row,'Competing result'),'AI completion cannot claim another worker-owned draft');}
    finally {$wpdb=$first;if($claim)\RoxySocial\DraftFixtureStore::release_publish_lock($claim);$second->close();}
} finally {
    $wpdb->prefix=$prefix;
    $wpdb->query("DROP TEMPORARY TABLE IF EXISTS `$queue_table`");
    $wpdb->query("DROP TEMPORARY TABLE IF EXISTS `$table`");
    $wpdb->suppress_errors($suppressed);
}
$production_after=hash('sha256',serialize($wpdb->get_results("SELECT * FROM `$real_table` ORDER BY id",ARRAY_A)));
roxy_snapshot_check(hash_equals($production_before,$production_after),'production Social rows unchanged by snapshot fixture');
