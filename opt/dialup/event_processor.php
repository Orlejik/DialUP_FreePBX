<?php

// Dial Up Event Processor v0.1
// Replay-only simulation. No DB connection or writes.

require_once '/opt/dialup/channel_tracker_v03.php';

if (PHP_SAPI !== 'cli' ||
    $argc !== 3 ||
    $argv[1] !== '--simulate' ||
    !in_array($argv[2], ['2', '3'], true)) {
    fwrite(STDERR, "Usage: php event_processor.php --simulate 2|3\n");
    exit(1);
}

$callId = (int)$argv[2];

$file = $callId === 2
    ? '/tmp/dialup-live-test-2.log'
    : '/tmp/dialup-live-test-3.log';

if (!is_readable($file)) {
    throw new RuntimeException('AMI log not readable');
}

$tracker = new DialupChannelTrackerV03();
$completions = 0;

foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
    if (!isset($line[0]) || $line[0] !== '{') {
        continue;
    }

    $data = json_decode($line, true);

    if (!is_array($data) || empty($data['event'])) {
        continue;
    }

    $event = ['Event' => $data['event']];

    $fields = [
        'channel' => 'Channel',
        'uniqueid' => 'Uniqueid',
        'linkedid' => 'Linkedid',
        'action_id' => 'ActionID',
        'dialstatus' => 'DialStatus',
        'dest_uniqueid' => 'DestUniqueid',
        'response' => 'Response'
    ];

    foreach ($fields as $source => $target) {
        if (isset($data[$source])) {
            $event[$target] = $data[$source];
        }
    }

    $tracking = $tracker->process($event);

    if (!empty($tracking['completion_confirmed'])) {
        if ($tracking['call_id'] !== $callId) {
            throw new RuntimeException('Call ID mismatch');
        }

        $completions++;

        echo "CALL {$callId}: WOULD FINISH result=" .
            $tracking['result'] . PHP_EOL;
    }
}

echo "CALL {$callId}: completion_events={$completions}\n";

if ($completions !== 1) {
    exit(2);
}
