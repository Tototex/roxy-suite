<?php
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/includes/modules/social-publisher/includes/class-roxy-social-unified.php';
$checks = 0;
foreach (['approved'=>'Scheduled','draft'=>'Draft','posted'=>'Posted','processing'=>'Processing','needs_review'=>'Needs Review','failed'=>'Failed','cancelled'=>'Cancelled','removed'=>'Removed'] as $state=>$expected) {
    if (RoxySocial\Unified::google_status_label($state) !== $expected) throw new RuntimeException('Unexpected label for ' . $state);
    $checks++;
}
echo "Scheduled label checks passed: $checks\n";
