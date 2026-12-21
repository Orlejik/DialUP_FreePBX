<?php
declare(strict_types=1);

function classifyScope(array $state): array
{
    if (($state['version'] ?? null) !== 23) {
        return [false, 'INVALID_VERSION'];
    }

    $cycle = $state['cycle_id'] ?? null;

    if (!is_string($cycle) ||
        !preg_match('/^[0-9a-f]{32}$/D', $cycle)) {
        return [false, 'INVALID_CYCLE'];
    }

    if (($state['phase'] ?? null) !==
        'FIRST_WAVE_COLLECTING') {
        return [false, 'UNSUPPORTED_PHASE'];
    }

    if (($state['manual_review_required'] ?? null) !== true ||
        ($state['reconciliation_required'] ?? null) !== true) {
        return [false, 'RECOVERY_FLAGS_NOT_SET'];
    }

    $first = $state['first_wave_assignments'] ?? null;
    $firstCalls = $state['first_wave_call_ids'] ?? null;
    $second = $state['second_wave_assignments'] ?? null;
    $secondCalls = $state['second_wave_call_ids'] ?? null;

    if (!is_array($first) || count($first) !== 2) {
        return [false, 'FIRST_WAVE_SCOPE_UNSUPPORTED'];
    }

    if ($firstCalls !== []) {
        return [false, 'FIRST_WAVE_CALLS_NOT_EMPTY'];
    }

    if ($second !== [] || $secondCalls !== []) {
        return [false, 'SECOND_WAVE_NOT_EMPTY'];
    }

    $workers = $state['workers'] ?? null;

    if (!is_array($workers) || count($workers) !== 2) {
        return [false, 'WORKER_SCOPE_UNSUPPORTED'];
    }

    foreach (['first:0', 'first:1'] as $key) {
        $worker = $workers[$key] ?? null;

        if (!is_array($worker)) {
            return [false, 'WORKER_RECORD_MISSING'];
        }

        if (($worker['state'] ?? null) !== 'exited') {
            return [false, 'WORKER_NOT_EXITED'];
        }

        if (($worker['exit_code'] ?? null) !== 3) {
            return [false, 'WORKER_NOT_GUARDED'];
        }

        if (($worker['call_id'] ?? null) !== null) {
            return [false, 'WORKER_CALL_NOT_EMPTY'];
        }
    }

    return [true, 'ZERO_CALL_SCOPE_RECORDED'];
}

function selfTest(): void
{
    $base = [
        'version' => 23,
        'cycle_id' => str_repeat('a', 32),
        'phase' => 'FIRST_WAVE_COLLECTING',
        'manual_review_required' => true,
        'reconciliation_required' => true,
        'first_wave_assignments' => [[], []],
        'first_wave_call_ids' => [],
        'second_wave_assignments' => [],
        'second_wave_call_ids' => [],
        'workers' => [
            'first:0' => [
                'state' => 'exited',
                'exit_code' => 3,
                'call_id' => null
            ],
            'first:1' => [
                'state' => 'exited',
                'exit_code' => 3,
                'call_id' => null
            ]
        ]
    ];

    $tests = [];

    $tests['VALID_ZERO_CALL'] = [$base, true];

    $s = $base;
    $s['first_wave_call_ids'] = [123];
    $tests['FIRST_WAVE_HAS_CALL'] = [$s, false];

    $s = $base;
    $s['workers']['first:0']['exit_code'] = 0;
    $tests['WORKER_NOT_GUARDED'] = [$s, false];

    $s = $base;
    $s['workers']['first:1']['call_id'] = 123;
    $tests['WORKER_HAS_CALL_ID'] = [$s, false];

    $s = $base;
    $s['workers']['first:1']['state'] = 'running';
    $tests['WORKER_STILL_RUNNING'] = [$s, false];

    $s = $base;
    $s['second_wave_assignments'] = [[]];
    $tests['SECOND_WAVE_PRESENT'] = [$s, false];

    $s = $base;
    $s['manual_review_required'] = false;
    $tests['MANUAL_REVIEW_FLAG_MISSING'] = [$s, false];

    $s = $base;
    $s['workers']['second:0'] = [
        'state' => 'exited',
        'exit_code' => 3,
        'call_id' => null
    ];
    $tests['EXTRA_WORKER'] = [$s, false];

    $s = $base;
    $s['phase'] = 'CYCLE_COMPLETED';
    $tests['WRONG_PHASE'] = [$s, false];

    $s = $base;
    $s['first_wave_assignments'] = [[]];
    $tests['INVALID_ASSIGNMENT_COUNT'] = [$s, false];

    $s = $base;
    unset($s['workers']['first:0']['call_id']);
    $tests['MISSING_CALL_ID_FOR_GUARDED_WORKER'] = [$s, true];

    $s = $base;
    $s['workers']['first:1']['call_id'] = 777;
    $tests['NON_NULL_CALL_ID_STILL_BLOCKED'] = [$s, false];

    foreach ($tests as $name => $case) {
        [$actual] = classifyScope($case[0]);

        if ($actual !== $case[1]) {
            echo "FAIL: ".$name."\n";
            exit(1);
        }

        echo "PASS: ".$name."\n";
    }

    echo "ZERO_CALL_SCOPE_SELFTEST: PASS\n";
}

if (PHP_SAPI !== 'cli' ||
    count($argv) !== 2 ||
    !in_array($argv[1], ['--check', '--selftest'], true)) {
    echo "SCOPE_RESULT: INVALID_ARGUMENTS\n";
    exit(3);
}

if ($argv[1] === '--selftest') {
    selfTest();
    exit(0);
}

echo "=== PRODUCTION ZERO-CALL SCOPE V02 ===\n";
echo "MODE: READ_ONLY\n";
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";
echo "JOURNAL_DELETION: DISABLED\n";
echo "DISPATCH_AUTHORIZED: NO\n";

$journal =
    '/opt/dialup/priority_cycle_v23_state_staged.json';

if (is_link($journal)) {
    echo "SCOPE_RESULT: UNSAFE_JOURNAL\n";
    exit(2);
}

if (!file_exists($journal)) {
    echo "JOURNAL_STATUS: ABSENT\n";
    echo "SCOPE_RESULT: NOT_APPLICABLE\n";
    exit(2);
}

clearstatcache(true, $journal);

if (!is_file($journal) ||
    fileowner($journal) !== 0 ||
    (fileperms($journal) & 0077) !== 0 ||
    filesize($journal) === false ||
    filesize($journal) < 1 ||
    filesize($journal) > 1048576) {
    echo "SCOPE_RESULT: UNSAFE_JOURNAL_METADATA\n";
    exit(2);
}

$hashBefore = hash_file('sha256', $journal);

if (!is_string($hashBefore)) {
    echo "SCOPE_RESULT: JOURNAL_HASH_FAILED\n";
    exit(2);
}

$raw = file_get_contents($journal);

if (!is_string($raw)) {
    echo "SCOPE_RESULT: JOURNAL_READ_FAILED\n";
    exit(2);
}

$state = json_decode($raw, true);

if (!is_array($state) ||
    json_last_error() !== JSON_ERROR_NONE) {
    echo "SCOPE_RESULT: INVALID_JOURNAL_JSON\n";
    exit(2);
}

[$eligible, $reason] = classifyScope($state);

if (!is_file($journal) ||
    is_link($journal) ||
    hash_file('sha256', $journal) !== $hashBefore) {
    echo "SCOPE_RESULT: JOURNAL_CHANGED\n";
    exit(2);
}

echo "JOURNAL_STATUS: PRESENT\n";
echo "JOURNAL_SHA256: ".$hashBefore."\n";
echo "SCOPE_CLASSIFICATION: ".$reason."\n";

if (!$eligible) {
    echo "SCOPE_RESULT: UNSUPPORTED_SCOPE\n";
    echo "REQUIRES_INDIVIDUAL_CDR_CEL_REVIEW: YES\n";
    exit(2);
}

echo "RECORDED_FIRST_WAVE_CALL_IDS: 0\n";
echo "RECORDED_SECOND_WAVE_CALL_IDS: 0\n";
echo "RECORDED_GUARDED_WORKERS: 2\n";
echo "SCOPE_RESULT: ZERO_CALL_CANDIDATE\n";
echo "JOURNAL_EVIDENCE_ONLY: YES\n";
echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO\n";
echo "OPERATOR_APPROVAL: REQUIRED\n";
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";

exit(2);
