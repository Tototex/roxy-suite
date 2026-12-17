<?php
// WP-CLI integration check. Creates only disposable draft showings/products.
if (!defined('WP_CLI') || !WP_CLI) exit(1);
wp_set_current_user(2);
$title = 'Scheduler validation ' . wp_generate_uuid4();
$parent = 0;
$mail_attempts = 0;
add_filter('pre_wp_mail', static function () use (&$mail_attempts) { $mail_attempts++; return false; }, PHP_INT_MAX);
try {
  $_POST = [];
  $parent = wp_insert_post(['post_type'=>'roxy_showing', 'post_status'=>'draft', 'post_title'=>$title], true);
  if (is_wp_error($parent)) throw new RuntimeException($parent->get_error_message());
  set_post_thumbnail($parent, 32405);
  $friday = (new DateTimeImmutable('2041-02-01', wp_timezone()))->modify('next friday');
  $dates = [$friday->format('Y-m-d'), $friday->modify('+1 day')->format('Y-m-d'), $friday->modify('+2 days')->format('Y-m-d')];
  $_POST = [
    'roxy_showing_nonce'=>wp_create_nonce('roxy_showing_save'),
    'roxy_use_schedule_builder'=>'1', 'roxy_capacity'=>'250', 'roxy_duration_minutes'=>'107',
    'roxy_schedule_date'=>$dates, 'roxy_schedule_time'=>['19:30','19:30','14:30'],
    'roxy_schedule_profile'=>['movie_evening','movie_evening','movie_matinee'],
  ];
  wp_update_post(['ID'=>$parent]);
  $rows = get_posts(['post_type'=>'roxy_showing', 'post_status'=>'any', 'title'=>$title, 'numberposts'=>-1]);
  if (count($rows)!==3) throw new RuntimeException('Expected three draft showings, got '.count($rows).': '.get_post_meta($parent,'_roxy_schedule_error',true));
  $starts = [];
  foreach ($rows as $row) {
    if ($row->post_status!=='draft') throw new RuntimeException('Test showing unexpectedly published.');
    if ((int)get_post_meta($row->ID,'_roxy_capacity',true)!==250) throw new RuntimeException('Seat capacity was not copied.');
    $start = get_post_meta($row->ID,'_roxy_start',true);
    $starts[] = $start;
    if ((int)get_post_meta($row->ID,'_roxy_duration_minutes',true)!==107 || get_post_thumbnail_id($row->ID)!==32405) throw new RuntimeException('Shared settings/image missing.');
    $expected_profile = substr($start, 0, 10) === $dates[2] ? 'movie_matinee' : 'movie_evening';
    if (get_post_meta($row->ID,'_roxy_pricing_profile',true)!==$expected_profile) throw new RuntimeException('Pricing profile missing.');
  }
  sort($starts);
  if ($starts!==[$dates[0].'T19:30',$dates[1].'T19:30',$dates[2].'T14:30']) throw new RuntimeException('Unexpected schedule times.');
  wp_update_post(['ID'=>$parent]);
  if (count(get_posts(['post_type'=>'roxy_showing','post_status'=>'any','title'=>$title,'numberposts'=>-1]))!==3) throw new RuntimeException('Repeat save duplicated showings.');
  if ($mail_attempts) throw new RuntimeException('Unexpected test email attempt.');
  echo "PASS: real scheduler saved three weekend drafts, exact times, runtime, image, and pricing profiles; repeat save created no duplicates.\n";
} finally {
  $_POST = [];
  $rows = get_posts(['post_type'=>'roxy_showing', 'post_status'=>'any', 'title'=>$title, 'numberposts'=>-1]);
  foreach ($rows as $row) {
    foreach (['adult','discount','matinee','live1','live2','subscriber'] as $type) {
      $product = (int)get_post_meta($row->ID, '_roxy_pid_'.$type, true);
      if ($product) wp_delete_post($product, true);
    }
    wp_delete_post($row->ID, true);
  }
  echo "Disposable scheduler test data removed.\n";
}
