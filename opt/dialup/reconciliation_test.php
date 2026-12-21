<?php

// Dial Up Reconciliation Test v0.1
// Synthetic data only. No database or AMI connections.

require_once '/opt/dialup/reconciliation_logic.php';

$tests = [
    [
        'name' => 'Active call',
        'call_id' => 100,
        'status' => 'originating',
        'channels' => [
            [
                'Uniqueid' => '1792943990.123',
                'Linkedid' => 'dialup-100-a'
            ]
        ],
        'expected' => 'ACTIVE_CHANNELS_FOUND'
    ],
    [
        'name' => 'Missing channels',
        'call_id' => 101,
        'status' => 'originating',
        'channels' => [],
        'expected' => 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW'
    ],
    [
        'name' => 'Reserved without channels',
        'call_id' => 102,
        'status' => 'reserved',
        'channels' => [],
        'expected' => 'RESERVATION_REQUIRES_REVIEW'
    ],
    [
        'name' => 'Unrelated channel',
        'call_id' => 103,
        'status' => 'originating',
        'channels' => [
            [
                'Uniqueid' => '1792943990.456',
                'Linkedid' => '1792943990.456'
            ]
        ],
        'expected' => 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW'
    ]
];

$failed = 0;

foreach ($tests as $test) {
    $actual = dialupDetectCallState(
        $test['call_id'],
        $test['status'],
        $test['channels']
    );

    $passed = $actual === $test['expected'];

    echo ($passed ? 'PASS' : 'FAIL') .
        " | {$test['name']}" .
        " | {$actual}\n";

    if (!$passed) {
        $failed++;
    }
}

echo "Tests: " . count($tests) .
    ", failed: {$failed}\n";

exit($failed === 0 ? 0 : 1);
