<?php
namespace RoxyGrosses {
  final class Settings { public static function get_report_timezone(): string { return 'America/Los_Angeles'; } }
}
namespace {
  define('ABSPATH', __DIR__ . '/');
  function roxy_suite_user_can_access_admin() { return true; }
  function check_admin_referer($action) { $GLOBALS['pull_nonces'][] = $action; }
  function sanitize_text_field($value) { return $value; }
  function wp_unslash($value) { return $value; }
  class PullRedirect extends RuntimeException { public array $result; public function __construct($result) { $this->result=$result; } }
  $file = $argv[1] ?? dirname(__DIR__).'/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';
  $source=file_get_contents($file);
  $source=str_replace('public static function sync_automatic_tables(', 'public static function fixture_unused_sync(', $source);
  $source=str_replace('private static function redirect_with_notice(', 'private static function fixture_unused_redirect(', $source);
  $source=str_replace('class Reporter {', 'class Reporter {
    public static array $fixture_calls=[];
    public static function sync_automatic_tables(string $date, string $mode, $now=null): array {
      self::$fixture_calls[]=[$date,$mode]; return ["success"=>true,"message"=>"all datasets refreshed"];
    }
    private static function redirect_with_notice($status,$message,$tab,$extra=[]): void { throw new \\PullRedirect([$status,$message,$tab]); }
  ', $source);
  eval(substr($source,5));
  $checks=0;
  $check=static function($ok,$label)use(&$checks){$checks++;if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";};
  $_POST=['report_date'=>'2026-10-30'];
  $results=[];
  foreach (['handle_pull_database','handle_pull_live_database'] as $method) {
    try { RoxyGrosses\Reporter::$method(); } catch (PullRedirect $redirect) { $results[]=$redirect->result; }
  }
  $check(RoxyGrosses\Reporter::$fixture_calls===[['2026-10-30','manual-square-pull'],['2026-10-30','manual-square-pull']], 'Both tabs run the identical date-wide sync.');
  $check($results[0]===['success','all datasets refreshed','database'] && $results[1]===['success','all datasets refreshed','live-shows'], 'Results return to their originating tab.');
  $check($GLOBALS['pull_nonces']===['roxy_grosses_pull_database','roxy_grosses_pull_live_database'], 'Both existing nonce protections retained.');
  $before=RoxyGrosses\Reporter::$fixture_calls;
  foreach (['2026-02-30','2026-13-01','not-a-date'] as $date) $check(!RoxyGrosses\Reporter::pull_all_from_square($date)['success'], 'Invalid date rejected: '.$date);
  $check($before===RoxyGrosses\Reporter::$fixture_calls,'Invalid dates never trigger a Square refresh or failure email.');
  $check(RoxyGrosses\Reporter::pull_all_from_square('2028-02-29')['success'],'Valid leap date accepted.');
  echo "Unified pull checks passed: $checks\n";
}
