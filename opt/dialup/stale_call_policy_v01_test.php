<?php
// Offline tests only. No production database or Asterisk.

require_once __DIR__ . '/stale_call_policy_v01.php';

$base = [
    'status' => 'originating',
    'action_id' => 'dialup-call-123',
    'age_seconds' => 300,
    'job_status' => 'reserved',
    'operator_state' => 'reserved',
    'pending_result' => null,
    'pending_applied_at' => null
];

$active = ['reconciliation_state' => 'ACTIVE_CHANNELS_FOUND'];
$missing = ['reconciliation_state' => 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW'];
$reserved = ['reconciliation_state' => 'RESERVATION_REQUIRES_REVIEW'];

$tests = [
    ['Active channel', $base, $active, 'ACTIVE_DO_NOT_TOUCH'],
    ['Recent call', array_merge($base, [
        'age_seconds' => 30
    ]), $missing, 'WAIT_RECENT'],
    ['Pending completion', array_merge($base, [
        'pending_result' => 'completed'
    ]), $missing, 'PENDING_COMPLETION_CHECK'],
    ['Pre-dispatch reservation', array_merge($base, [
        'status' => 'reserved',
        'action_id' => null
    ]), $reserved, 'PRE_DISPATCH_REVIEW_CANDIDATE'],
    ['Uncertain Originate', $base, $missing, 'REQUIRES_REVIEW'],
    ['Missing assessment', $base, null, 'REQUIRES_REVIEW'],
    ['Applied-event conflict', array_merge($base, [
        'pending_result' => 'completed',
        'pending_applied_at' => '2026-10-27 20:00:00'
    ]), $missing, 'REQUIRES_REVIEW'],
    ['Inconsistent reservation', array_merge($base, [
        'status' => 'reserved',
        'action_id' => null,
        'operator_state' => null
    ]), $reserved, 'REQUIRES_REVIEW']
];

$failures = 0;

foreach ($tests as $test) {
    [$name, $row, $assessment, $expected] = $test;

    $actual = dialupClassifyStaleCall($row, $assessment);

    $passed = $actual === $expected;

    echo ($passed ? 'PASS' : 'FAIL') . ': ' . $name . PHP_EOL;

    if (!$passed) {
        echo "  Expected: $expected; Actual: $actual\n";
        $failures++;
    }
}

echo "RESULT: " . (count($tests) - $failures) .
    "/" . count($tests) . " passed\n";

exit($failures === 0 ? 0 : 1);
