<?php
// Standalone synthetic fixtures: no WordPress database writes or real email delivery.
namespace RoxyGrosses {
  class Settings {
    public static function email_list(): array { return $GLOBALS['recipients']; }
    public static function admin_email(): string { return $GLOBALS['owner'] ?? 'test@example.invalid'; }
    public static function get_report_timezone(): string { return 'America/Los_Angeles'; }
    public static function get($key, $default = '') { return $default; }
  }
  class Store {
    public static function get_live_entry($id) { return $GLOBALS['rows'][$id] ?? null; }
    public static function insert_log(...$args): void {}
    public static function live_financial_split(array $row): array {
      $gross = round((float) ($row['gross_total'] ?? 0), 2);
      $concessions = round((float) ($row['concessions_total'] ?? 0), 2);
      $share_percent = (float) ($row['roxy_ticket_share_percent'] ?? 100);
      $transfer = (string) ($row['settlement_type'] ?? 'none') === 'flat' ? round((float) ($row['settlement_value'] ?? 0), 2) : 0.0;
      $roxy_share = round($gross * $share_percent / 100, 2);
      $performer_share = round($gross - $roxy_share, 2);
      return ['ticket_gross' => $gross, 'concessions_gross' => $concessions, 'roxy_share_percent' => $share_percent, 'roxy_ticket_share' => $roxy_share, 'performer_ticket_share' => $performer_share, 'transfer_to_roxy' => $transfer, 'roxy_net' => round($roxy_share + $transfer + $concessions, 2), 'performer_net' => round($performer_share - $transfer, 2)];
    }
  }
  class EmailOutbox {
    public static function claim(string $key, string $kind, int $source_id, ?string $report_date, array $payload, array $context): array { return ['claimed'=>true,'id'=>1,'status'=>'sending']; }
    public static function finish(int $id, string $status, string $error = ''): bool { return true; }
  }
  function fputcsv($handle, $row, ...$args) {
    if ($GLOBALS['write_fail'] ?? false) return false;
    return \fputcsv($handle, $row, ...$args);
  }
  function fflush($handle) { return ($GLOBALS['flush_fail'] ?? false) ? false : \fflush($handle); }
  function sys_get_temp_dir() { return $GLOBALS['temp_override'] ?? \sys_get_temp_dir(); }
  function chmod($path, $mode) { return ($GLOBALS['chmod_fail'] ?? false) ? false : \chmod($path, $mode); }
}
namespace {
  define('ABSPATH', '/home1/anrvxfmy/public_html/');
  define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
  $GLOBALS['wpdb'] = new class {
    public string $prefix = 'fixture_';
    public string $last_error = '';
    public function prepare($query, ...$args) { return $query; }
    public function esc_like($value) { return addcslashes((string) $value, '_%\\'); }
    public function get_var($query) { $this->last_error = ''; return null; } // Inventory is not installed in this isolated attachment fixture.
  };
  function wp_date($format) { return '2026-10-05'; }
  function sanitize_title($title) { return strtolower(preg_replace('/[^a-zA-Z0-9-]/', '-', $title)); }
  function number_format_i18n($value) { return number_format($value); }
  function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL); }
  function add_filter($tag,$fn,...$args) { $GLOBALS[$tag] = $fn; }
  function remove_filter($tag,...$args) { unset($GLOBALS[$tag]); }
  function wp_mail($to, $subject, $body, $headers, $attachments) {
    if (isset($GLOBALS['pre_wp_mail'])) {
      $mailer = new class($to) {
        public $bcc = [];
        public function __construct(public array $to) {}
        public function getToAddresses() { return [[$this->to[0], '']]; }
        public function getCcAddresses() { return []; }
        public function getBccAddresses() { return $this->bcc; }
        public function clearAllRecipients() { $this->to = []; }
      };
      if (isset($GLOBALS['phpmailer_init'])) {
        $GLOBALS['phpmailer_init']($mailer);
        $mailer->bcc = [['other@example.invalid', '']];
        try { $GLOBALS['phpmailer_init']($mailer); } catch (RuntimeException $error) {}
        if ($mailer->to) throw new RuntimeException('Extra envelope recipient not blocked');
      }
      $mail = compact('to','subject','headers','attachments') + ['message'=>$body];
      if ($GLOBALS['pre_wp_mail'](null,$mail) === false) return false;
      $mail['headers'][] = 'Bcc: other@example.invalid';
      if (str_starts_with($subject,'[TEST]') && $GLOBALS['pre_wp_mail'](null,$mail) !== false) throw new RuntimeException('BCC must be refused');
    }
    $GLOBALS['calls'] = ($GLOBALS['calls'] ?? 0)+1;
    if (str_ends_with($attachments[0], '.xlsx')) {
      if (count($attachments)!==1) throw new RuntimeException('Expected one workbook');
      $GLOBALS['capture'] = [$to,$subject,$body,$headers,read_sheet($attachments[0])];
    }
    $GLOBALS['sent_path'] = $attachments[0];
    if (!is_readable($attachments[0])) throw new \RuntimeException('Missing mail attachment');
    $GLOBALS['sent_csv'] = file_get_contents($attachments[0]);
    if ($GLOBALS['mail_mode'] === 'throw') throw new \RuntimeException('Synthetic provider exception');
    return $GLOBALS['mail_mode'] !== 'false';
  }
  require ($argv[1] ?? dirname(__DIR__)) . '/includes/modules/grosses/includes/class-roxy-grosses-workbook.php';
  require ($argv[1] ?? dirname(__DIR__)) . '/includes/modules/grosses/includes/class-roxy-grosses-reporter.php';
  function invoke_attachment($method, ...$args) {
    return (new \ReflectionMethod(\RoxyGrosses\Reporter::class, $method))->invoke(null, ...$args);
  }
  $checks = 0;
  function attachment_assert($ok, $label) {
    if (!$ok) throw new \RuntimeException($label);
    $GLOBALS['checks']++;
    echo "PASS: $label\n";
  }
  $report = ['report_date'=>'2026-10-05', 'show_time'=>'12:00', 'theater_name'=>'Roxy', 'film_title'=>"Film, \"quoted\"\nSecond line \\\\ sequel", 'general_qty'=>2, 'discount_qty'=>3, 'group_qty'=>4, 'gross_total'=>12.34];
  $live = ['id'=>1, 'show_time'=>'10:00 AM', 'report_date'=>'2026-10-05', 'show_title'=>'Synthetic Live', 'presale_qty'=>2, 'online_qty'=>3, 'door_qty'=>4, 'group_sub_qty'=>5, 'total_tickets'=>14, 'gross_total'=>12.34, 'concessions_total'=>2.50];
  if (($argv[2] ?? '') === 'shutdown') {
    echo invoke_attachment('write_csv', [$report]);
    exit; // Production shutdown callback must remove the unsent attachment.
  }
  $a = invoke_attachment('write_csv', [$report]);
  $b = invoke_attachment('write_csv', [$report]);
  attachment_assert($a !== $b && dirname($a) !== dirname($b), 'same-date runs have separate attachment directories');
  attachment_assert(!str_starts_with($a, ABSPATH) && str_ends_with($a, '.csv'), 'attachment outside web root with friendly CSV name');
  if (PHP_OS_FAMILY === 'Windows') {
    attachment_assert(is_dir(dirname($a)) && is_file($a), 'private temporary attachment exists (Windows ACLs are not represented by POSIX mode bits)');
  } else {
    attachment_assert((fileperms(dirname($a)) & 0777) === 0700 && (fileperms($a) & 0777) === 0600, 'directory and attachment private permissions');
  }
  $stream = fopen($a, 'r'); $header = fgetcsv($stream, null, ',', '"', ''); $row = fgetcsv($stream, null, ',', '"', ''); $total = fgetcsv($stream, null, ',', '"', ''); fclose($stream);
  attachment_assert(count($header) === 9 && $row[3] === $report['film_title'], 'original columns and multiline quote escaping preserved');
  attachment_assert($row[7] === '9' && $total[7] === '9' && $total[8] === '$12.34', 'paid attendance and gross totals preserved');
  invoke_attachment('remove_csv_attachment', $a);
  attachment_assert(!file_exists($a) && !is_dir(dirname($a)) && is_readable($b), 'cleanup isolated from another active report');
  invoke_attachment('remove_csv_attachment', $a); invoke_attachment('remove_csv_attachment', $b);
  $path = invoke_attachment('write_csv', [array_merge($report, ['report_date'=>'../../escape'])]);
  attachment_assert(dirname($path) === realpath(dirname($path)) && !str_contains(basename($path), '/'), 'unsafe date cannot escape private directory');
  invoke_attachment('remove_csv_attachment', $path);
  $GLOBALS['mail_mode'] = 'success';
  $GLOBALS['rows'] = [];
  foreach ([[80,'10:00 AM',171,3,1,1750,164.17],[81,'12:00 PM',174,5,8,1870,212.22],[82,'2:00 PM',131,1,0,1320,239.06]] as [$id,$time,$pre,$online,$door,$gross,$con]) {
    $GLOBALS['rows'][$id] = [
      'id'=>$id, 'showing_id'=>$id+32944, 'report_date'=>'2026-12-19', 'show_time'=>$time,
      'show_title'=>'Inspire Dance Academy — Holiday Dance Showcase — ' . date('H:i', strtotime($time)),
      'presale_qty'=>$pre, 'online_qty'=>$online, 'door_qty'=>$door, 'gross_total'=>$gross,
      'concessions_total'=>$con, 'roxy_ticket_share_percent'=>50, 'notes'=>'private@example.invalid',
      'group_sub_qty'=>111, 'total_tickets'=>999,
    ];
  }
  function read_sheet($path) {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('Missing workbook');
    $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
    $zip->close();
    $sheet = [];
    foreach ($xml->sheetData->row as $row) {
      $line = [];
      foreach ($row->c as $cell) $line[] = isset($cell->v) ? (string)$cell->v : (string)$cell->is->t;
      $sheet[] = $line;
    }
    return $sheet;
  }
  $input = ['live_recipient'=>'customer@example.invalid','live_entry_ids'=>['82','80','81','80']];
  foreach ([[], ['80','85'], ['-1'], ['80x'], [['81']]] as $bad) {
    $result = invoke_attachment('process_live_email', ['send_live'=>'1','live_entry_ids'=>$bad]+$input);
    attachment_assert(!$result['success'] && empty($GLOBALS['calls']), 'invalid or missing selection blocks entire send');
  }
  $GLOBALS['owner'] = 'other@example.invalid';
  $result = invoke_attachment('process_live_email', ['test_send'=>1]+$input);
  attachment_assert(!$result['success'] && empty($GLOBALS['calls']), 'unexpected owner blocks tests');
  $GLOBALS['owner'] = 'jason@newportroxy.com';
  foreach ([true,false] as $test) foreach ([true,false] as $include) foreach ([3,1] as $count) {
    $post = $input;
    $post[$test ? 'test_send' : 'send_live'] = '1';
    if ($include) $post['include_concessions'] = '1';
    if ($count === 1) $post['live_entry_ids'] = ['80'];
    $before = $GLOBALS['calls'] ?? 0;
    $result = invoke_attachment('process_live_email', $post);
    attachment_assert($result['success'] && $GLOBALS['calls'] === $before+1 && !file_exists($GLOBALS['sent_path']), 'one mail and private file removed');
    [$to,$subject,$body,$headers,$sheet] = $GLOBALS['capture'];
    $payload = json_encode($GLOBALS['capture']);
    attachment_assert($to === [$test ? $GLOBALS['owner'] : $input['live_recipient']] && $headers === ['Content-Type: text/plain; charset=UTF-8']
      && (!$test || !str_contains($payload, 'customer@')) && !str_contains($payload, 'private@'), 'only intended recipient, no customer data or copies');
    attachment_assert(count($sheet) === $count+2 && str_contains($sheet[1][0],'Inspire Dance Academy') && $sheet[1][1] === '2026-12-19'
      && array_slice($sheet[1],2,10) === ['10:00 AM','171','3','1','175','50','50','1750','875','875'], 'first showing and split');
    if ($count === 3) {
      attachment_assert(array_slice($sheet[2],2,10) === ['12:00 PM','174','5','8','187','50','50','1870','935','935']
        && array_slice($sheet[3],2,10) === ['2:00 PM','131','1','0','132','50','50','1320','660','660']
        && array_slice($sheet[4],3,11) === ['476','9','9','494','','','4940','2470','2470','0','2470']
        && str_contains($body,'$4,940.00') && str_contains($body,'$2,470.00'), 'chronological combined report, no duplicate');
    }
    $last = end($sheet);
    attachment_assert($include
      ? (array_slice($last,14) === ($count===3 ? ['615.45','5555.45','3085.45'] : ['164.17','1914.17','1039.17'])
        && str_contains($body, $count===3 ? '$615.45' : '$164.17'))
      : (!preg_match('/concession|164\.17|212\.22|239\.06|615\.45|1,?039\.17|1,?147\.22|899\.06|3,?085\.45|5,?555\.45/i',$payload)
        && count($last) === 15 && $last[14] === $last[10]), 'concession visibility in body and workbook');
  }
  foreach (['write_fail', 'flush_fail'] as $fault) {
    $GLOBALS[$fault] = true; $failed = false;
    try { invoke_attachment('write_csv', [$report]); } catch (\RuntimeException $e) { $failed = true; }
    $GLOBALS[$fault] = false;
    $owned = (new \ReflectionProperty(\RoxyGrosses\Reporter::class, 'csv_attachments'))->getValue();
    attachment_assert($failed && !$owned, "$fault: failed writer returns no attachment and cleans up");
  }
  $GLOBALS['recipients'] = ['test@example.invalid'];
  foreach (['success', 'false', 'throw'] as $mode) {
    $GLOBALS['mail_mode'] = $mode;
    foreach (['send_email', 'send_live_grosses_email'] as $method) {
      $result = null; $thrown = false;
      try { $result = $method === 'send_email' ? invoke_attachment($method, [$report], []) : invoke_attachment($method, $live, $GLOBALS['recipients'], true); }
      catch (\RuntimeException $e) { $thrown = true; }
      attachment_assert($mode === 'throw' ? (!$thrown && empty($result['success'])) : $result['success'] === ($mode === 'success'), "$method: mail $mode result preserved");
      attachment_assert(!file_exists($GLOBALS['sent_path']) && !is_dir(dirname($GLOBALS['sent_path'])), "$method: mail $mode cleans attachment and directory");
    }
  }
  $GLOBALS['recipients'] = [];
  $result = invoke_attachment('send_email', [$report], []);
  $owned = (new \ReflectionProperty(\RoxyGrosses\Reporter::class, 'csv_attachments'))->getValue();
  attachment_assert(!$result['success'] && !$owned, 'missing recipients cleaned without sending');
  $unowned = tempnam(sys_get_temp_dir(), 'roxy-fixture-');
  invoke_attachment('remove_csv_attachment', $unowned);
  attachment_assert(is_file($unowned), 'cleanup refuses files not owned by the request');
  unlink($unowned);
  $failed = false;
  try { invoke_attachment('write_private_csv', 'fixture.csv', static function ($handle) { throw new \RuntimeException('Writer exception'); }); }
  catch (\RuntimeException $e) { $failed = true; }
  attachment_assert($failed && !(new \ReflectionProperty(\RoxyGrosses\Reporter::class, 'csv_attachments'))->getValue(), 'writer exception cleans its file and directory');
  $GLOBALS['chmod_fail'] = true; $failed = false;
  try { invoke_attachment('write_csv', [$report]); } catch (\RuntimeException $e) { $failed = true; }
  $GLOBALS['chmod_fail'] = false;
  attachment_assert($failed && !(new \ReflectionProperty(\RoxyGrosses\Reporter::class, 'csv_attachments'))->getValue(), 'permission failure refuses attachment and cleans directory');
  foreach ([ABSPATH, '/nonexistent-roxy-report-fixture'] as $unsafe_temp) {
    $GLOBALS['temp_override'] = $unsafe_temp; $failed = false;
    try { invoke_attachment('write_csv', [$report]); } catch (\RuntimeException $e) { $failed = true; }
    attachment_assert($failed, 'unavailable or web-root temporary directory fails closed');
  }
  unset($GLOBALS['temp_override']);
  $child_path = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($argv[1] ?? dirname(__DIR__)) . ' shutdown');
  attachment_assert(str_ends_with($child_path, '.csv') && !file_exists($child_path) && !is_dir(dirname($child_path)), 'shutdown cleans an unsent attachment');
  echo "$checks attachment checks passed. No mail delivered.\n";
}
