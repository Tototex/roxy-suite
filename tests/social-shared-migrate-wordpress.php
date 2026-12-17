<?php
// Add synchronization metadata before activating candidate code; never rewrite post content.
if (!defined('ABSPATH')) exit;
$root = $args[0] ?? '';
if (!$root) throw new RuntimeException('Candidate root required.');
$queue = str_replace('final class GoogleQueue {', 'final class SharedMigrationQueue {', file_get_contents($root . '/includes/modules/social-publisher/includes/class-roxy-social-google-queue.php'));
eval(substr($queue, 5));
if (!RoxySocial\SharedMigrationQueue::install() || !RoxySocial\SharedMigrationQueue::migrate_modes()) throw new RuntimeException('Shared metadata migration was not confirmed.');
echo "PASS: Shared/custom metadata installed without editing published content.\n";
