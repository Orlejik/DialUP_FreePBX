#!/bin/bash
# PRIORITY_WATCHDOG_V05_STAGED
# Read-only. No Worker termination or database writes.

set -euo pipefail

BASE=/opt/dialup/priority_watchdog_v01_staged.sh
EXPECTED=dca582e1fd5130ecb6a72a9e662e366b17277072496525b8ee45515a058f8106

echo "=== PRIORITY WATCHDOG V05 ==="
echo "MODE: READ_ONLY"

if [ ! -f "$BASE" ] || [ -L "$BASE" ] ||
   [ "$(sha256sum "$BASE" | awk '{print $1}')" != "$EXPECTED" ]; then
    echo "ALERT: WATCHDOG_V01_DEPENDENCY_MISMATCH"
    echo "WATCHDOG_RESULT: ATTENTION_REQUIRED"
    exit 1
fi

base_rc=0
base_output=$(/bin/bash "$BASE" 2>&1) || base_rc=$?

# V02 publishes the final health status.
printf '%s\n' "$base_output" |
    sed '/^WATCHDOG_RESULT: /d'

journal_rc=0

/usr/bin/php <<'PHP_JOURNAL' || journal_rc=$?
<?php

$path = '/opt/dialup/priority_cycle_v23_state_staged.json';

if (!file_exists($path) && !is_link($path)) {
    echo "CYCLE_JOURNAL_STATUS: ABSENT\n";
    exit(0);
}

if (
    !is_file($path) ||
    is_link($path) ||
    fileowner($path) !== 0 ||
    (fileperms($path) & 0077) !== 0
) {
    echo "ALERT: PRIORITY_CYCLE_JOURNAL_UNSAFE\n";
    exit(2);
}

$data = json_decode(
    (string)file_get_contents($path),
    true
);

$phases = [
    'FIRST_WAVE_PREPARED',
    'FIRST_WAVE_LAUNCHING',
    'FIRST_WAVE_RUNNING',
    'FIRST_WAVE_OVERDUE',
    'FIRST_WAVE_COLLECTING',
    'SECOND_WAVE_PREPARED',
    'SECOND_WAVE_LAUNCHING',
    'SECOND_WAVE_RUNNING',
    'SECOND_WAVE_OVERDUE',
    'SECOND_WAVE_COLLECTING',
    'CYCLE_COMPLETED'
];

if (
    !is_array($data) ||
    ($data['version'] ?? null) !== 23 ||
    ($data['manual_review_required'] ?? null) !== true ||
    !is_string($data['cycle_id'] ?? null) ||
    $data['cycle_id'] === '' ||
    !in_array($data['phase'] ?? null, $phases, true)
) {
    echo "ALERT: PRIORITY_CYCLE_JOURNAL_INVALID\n";
    exit(2);
}

$pid = (int)($data['owner_pid'] ?? 0);
$phase = $data['phase'];

echo "CYCLE_JOURNAL_OWNER_PID: {$pid}\n";
echo "CYCLE_JOURNAL_PHASE: {$phase}\n";

$cmdline = $pid > 1
    ? @file_get_contents('/proc/'.$pid.'/cmdline')
    : false;

$args = is_string($cmdline)
    ? explode("\0", trim($cmdline, "\0"))
    : [];

$expectedScript =
    '/opt/dialup/priority_orchestrator_v23_staged.php';

if (!in_array($expectedScript, $args, true) &&
    !in_array(
        '/opt/dialup/priority_orchestrator_v26_staged.php',
        $args,
        true
    ) &&
    !in_array(
        '/opt/dialup/priority_orchestrator_v25_staged.php',
        $args,
        true
    ) &&
    !in_array(
        '/opt/dialup/priority_orchestrator_v24_staged.php',
        $args,
        true
    )) {
    echo "ALERT: PRIORITY_CYCLE_JOURNAL_ORPHANED\n";
    exit(2);
}

if (substr($phase, -8) === '_OVERDUE') {
    echo "ALERT: PRIORITY_CYCLE_WORKER_OVERDUE\n";
    exit(2);
}

echo "CYCLE_JOURNAL_STATUS: ACTIVE_OWNER\n";
PHP_JOURNAL

if [ "$base_rc" -ne 0 ] || [ "$journal_rc" -ne 0 ]; then
    echo "WATCHDOG_RESULT: ATTENTION_REQUIRED"
    exit 1
fi

echo "WATCHDOG_RESULT: HEALTHY"
echo "=== PRIORITY WATCHDOG V05 COMPLETE ==="
