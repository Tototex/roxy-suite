<?php
namespace RoxyInventory;
if (!defined('ABSPATH')) exit;

class Scheduler {
    private const HOOK = 'roxy_inventory_nightly_pull';
    public static function init(): void {
        add_action(self::HOOK, [__CLASS__, 'run']);
        add_action('init', [__CLASS__, 'ensure_schedule'], 31);
        add_action('roxy_inventory_stock_check', [StockAlerts::class, 'check']);
        add_action('roxy_inventory_counts_committed', static function (array $counts) {
            try { StockAlerts::observe(Store::products(), $counts); }
            catch (\Throwable $e) { Store::log('stock_check','failed',$e->getMessage()); }
        });
        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['roxy_inventory_5min'] = ['interval'=>300,'display'=>'Inventory: every five minutes'];
            return $schedules;
        });
        add_action('init', static function () {
            if (!wp_next_scheduled('roxy_inventory_stock_check')) {
                wp_schedule_event(time()+300, 'roxy_inventory_5min', 'roxy_inventory_stock_check');
            }
        }, 32);
    }
    public static function sync_schedule(): void {
        self::clear_schedule();
        if (Settings::get('schedule_enabled') !== '1') return;
        $time = self::next_time();
        if (wp_schedule_single_event($time, self::HOOK) === false) throw new \RuntimeException('The inventory pull schedule could not be registered.');
        $event = wp_get_scheduled_event(self::HOOK);
        if (!$event || (int)$event->timestamp !== $time || !empty($event->schedule)) throw new \RuntimeException('The inventory pull schedule could not be verified.');
    }
    public static function ensure_schedule(): void {
        try { self::repair_schedule(); }
        catch (\Throwable $e) { error_log('Roxy Inventory schedule needs attention: ' . $e->getMessage()); }
    }
    private static function repair_schedule(): void {
        if (Settings::get('schedule_enabled') !== '1') { self::clear_schedule(); return; }
        $event = wp_get_scheduled_event(self::HOOK);
        // Replace the old fixed-interval job; each subsequent run chooses local 11 PM anew.
        if (!$event || !empty($event->schedule)) self::sync_schedule();
    }
    public static function clear_schedule(): void {
        // A failed removal must not loop forever and stall every site request.
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $ts = wp_next_scheduled(self::HOOK);
            if (!$ts) return;
            if (wp_unschedule_event($ts, self::HOOK) === false || wp_next_scheduled(self::HOOK) === $ts) throw new \RuntimeException('The previous inventory pull schedule could not be removed.');
        }
        throw new \RuntimeException('Too many inventory pull events; administrator review is required.');
    }
    public static function run(): void { try { Square::pull(); } catch (\Throwable $e) { Store::log('pull','failed',$e->getMessage()); } finally { self::ensure_schedule(); } }
    private static function next_time(?\DateTimeImmutable $now = null): int { $tz = new \DateTimeZone((string) Settings::get('timezone','America/Los_Angeles')); $now = $now ? $now->setTimezone($tz) : new \DateTimeImmutable('now',$tz); [$h,$m] = array_pad(array_map('intval',explode(':',(string) Settings::get('schedule_time','23:00'))),2,0); $next = $now->setTime($h,$m,0); if ($next <= $now) $next = $next->modify('+1 day'); return $next->getTimestamp(); }
}

class StockAlerts {
    private const STATE = 'roxy_inventory_stock_alerts';

    public static function check(): void {
        try {
            Store::with_lock('pull', static function () {
                $products = Store::products();
                $counts = Square::tracked_counts(array_column($products, 'square_variation_id'));
                if ($products && !$counts) throw new \RuntimeException('Square returned no tracked counts.');
                Store::transaction(static function () use ($products, $counts) {
                    global $wpdb;
                    foreach ($products as $p) {
                        $id = $p['square_variation_id'];
                        if (!isset($counts[$id]) || (float)$p['on_hand'] === round($counts[$id],2)) continue;
                        $changed = $wpdb->update(Store::products_table(), [
                            'on_hand'=>round($counts[$id],2), 'calculated_at'=>current_time('mysql'),
                        ], ['id'=>$p['id'],'square_variation_id'=>$id,'active'=>1,'tracking_status'=>'tracked']);
                        if ($changed === false) throw new \RuntimeException('Could not refresh tracked counts.');
                    }
                });
                self::observe(Store::products(), $counts);
            });
        } catch (\Throwable $e) {
            Store::log('stock_check','failed',$e->getMessage());
        }
    }

    // Both callers hold the pull lock. Never treat an omitted Square count as a sale.
    public static function bib(string $name): bool {
        return (bool)preg_match('/\bbib\b/i', $name);
    }

    // Daily net declines approximate usage; positive changes are not demand.
    public static function sample(array $counts, int $day): void {
        $history = get_option('roxy_inventory_daily', []);
        $history[$day] = $counts;
        foreach ($history as $date=>$row) if ($date < $day - 56) unset($history[$date]);
        update_option('roxy_inventory_daily', $history, false);
    }

    public static function forecast(array $history, string $id, float $qty, int $day): string {
        if ($qty <= 0) return '0 days';
        $used = 0; $days = 0;
        for ($d=$day-55; $d<=$day; $d++) {
            if (!isset($history[$d-1][$id],$history[$d][$id])) continue;
            $used += max(0,$history[$d-1][$id]-$history[$d][$id]);
            $days++;
        }
        if ($days < 7) return 'Collecting data';
        if (!$used) return 'No decline';
        return '~'.ceil($qty*$days/$used).' days';
    }

    public const PRIORITIES = 'roxy_inventory_priorities';

    public static function priority(array $p): string {
        return get_option(self::PRIORITIES, [])[$p['square_variation_id'] ?? ''] ?? 'standard';
    }

    public static function orderable(array $products): array {
        return array_values(array_filter($products, static fn($p)=>self::priority($p)!=='discontinued'));
    }

    public static function observe(array $products, array $counts): void {
        try {
            $sent = get_option(self::STATE, []);
            $out = []; $lines = []; $critical = 0;
            foreach (self::orderable($products) as $p) {
                $id = $p['square_variation_id'];
                if (!isset($counts[$id])) {
                    if (isset($sent[$id])) $out[$id] = true;
                    continue;
                }
                if ($counts[$id] > 0) continue;
                $out[$id] = true;
                if (isset($sent[$id])) continue;
                $vendor = trim((string)$p['vendor']);
                $url = admin_url('admin.php?page=roxy-inventory&tab=' . ($vendor === '' ? 'unassigned' : 'dashboard&vendor=' . rawurlencode($vendor)));
                $urgent = self::priority($p)==='critical';
                if ($urgent) $critical++;
                $lines[$vendor ?: 'Unassigned'][] = ($urgent ? '[MISSION CRITICAL] ' : '').$p['name'].' ('.$counts[$id].(self::bib($p['name']) ? ' unopened; connected box not counted)' : ' on hand)');
                $urls[$vendor ?: 'Unassigned'] = $url;
            }
            if ($lines) {
                $message = "Square reports these tracked products at zero or below on the shelf:\n";
                foreach ($lines as $vendor=>$names) $message .= "\n".$vendor."\n".implode("\n",$names)."\n".$urls[$vendor]."\n";
                $to = Settings::get('admin_alert_email') ?: 'jason@newportroxy.com';
                $prefix = $critical ? '[MISSION CRITICAL: '.$critical.'] ' : '';
                if (!wp_mail($to, $prefix.'Roxy Inventory: zero shelf stock - '.count(array_diff_key($out,$sent)).' item(s)', $message)) {
                    throw new \RuntimeException('Stock alert email failed. Retrying on next check.');
                }
                Store::log('stock_email','success','Sent stock alert for '.count(array_diff_key($out,$sent)).' item(s).');
            }
            if ($out !== $sent && !update_option(self::STATE,$out,false)) throw new \RuntimeException('Could not save stock alert history.');
            update_option('roxy_inventory_checked_at',time(),false);
            if ($counts) self::sample($counts, (int)floor(time()/86400));
        } catch (\Throwable $e) {
            Store::log('stock_check','failed',$e->getMessage());
        }
    }
}
