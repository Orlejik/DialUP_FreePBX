<?php
// DIALUP_FTP_RECOVERY_POLICY_V01
// PHP 7.4 - pure decision logic.
// No FTP connections or database operations.

function dialupV03RecoveryDecision(array $c): string
{
    $required = [
        'queue_id', 'filename', 'kind',
        'source_enabled', 'delete_enabled',
        'managed', 'config_unchanged',
        'manifest_found', 'manifest_checksum',
        'actual_checksum', 'manifest_row_count',
        'size', 'mtime', 'now', 'today',
        'original_path_exists'
    ];

    foreach ($required as $key) {
        if (!array_key_exists($key, $c)) {
            return 'REVIEW_MISSING_INPUT';
        }
    }

    $queue = $c['queue_id'];

    if (!is_int($queue) || $queue <= 0 ||
        $queue > 999999999) {
        return 'REVIEW_INVALID_QUEUE';
    }

    if ($c['source_enabled'] !== true ||
        $c['delete_enabled'] !== true ||
        $c['managed'] !== true ||
        $c['config_unchanged'] !== true) {
        return 'BLOCK_CONFIGURATION';
    }

    if (!is_string($c['filename']) ||
        !preg_match(
            '/^([0-9]{4}\.[0-9]{2}\.[0-9]{2})_[0-9]{1,40}\.csv$/D',
            $c['filename'],
            $m
        )) {
        return 'REVIEW_INVALID_FILENAME';
    }

    if (!is_string($c['today']) ||
        $m[1] !== $c['today']) {
        return 'REVIEW_OTHER_DATE';
    }

    if ($c['kind'] !== 'ORIGINAL' &&
        $c['kind'] !== 'QUARANTINE') {
        return 'REVIEW_INVALID_KIND';
    }

    if ($c['manifest_found'] !== true ||
        !is_int($c['manifest_row_count']) ||
        $c['manifest_row_count'] <= 0) {
        return 'REVIEW_MANIFEST';
    }

    if (!is_string($c['manifest_checksum']) ||
        !is_string($c['actual_checksum']) ||
        !preg_match('/^[a-f0-9]{64}$/D',
            $c['manifest_checksum']) ||
        !preg_match('/^[a-f0-9]{64}$/D',
            $c['actual_checksum']) ||
        !hash_equals(
            $c['manifest_checksum'],
            $c['actual_checksum']
        )) {
        return 'REVIEW_CONTENT_MISMATCH';
    }

    if (!is_int($c['size']) ||
        $c['size'] < 1 ||
        $c['size'] > 52428800 ||
        !is_int($c['mtime']) ||
        !is_int($c['now']) ||
        $c['mtime'] > $c['now'] - 120 ||
        $c['mtime'] < $c['now'] - 86400) {
        return 'REVIEW_FILE_NOT_STABLE';
    }

    if ($c['kind'] === 'QUARANTINE') {
        // An original at the same logical name requires
        // separate investigation before quarantine cleanup.
        if ($c['original_path_exists'] !== false) {
            return 'REVIEW_ORIGINAL_PATH_OCCUPIED';
        }

        return 'ELIGIBLE_QUARANTINE_VERIFICATION';
    }

    if ($c['original_path_exists'] !== true) {
        return 'REVIEW_ORIGINAL_MISSING';
    }

    return 'ELIGIBLE_ORIGINAL_VERIFICATION';
}

function dialupV03RecoveryPolicySelfTest(): void
{
    $now = time();
    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y.m.d');

    $hash = hash('sha256', 'isolated-recovery-test');

    $valid = [
        'queue_id' => 115,
        'filename' => $date . '_999000111301.csv',
        'kind' => 'ORIGINAL',
        'source_enabled' => true,
        'delete_enabled' => true,
        'managed' => true,
        'config_unchanged' => true,
        'manifest_found' => true,
        'manifest_checksum' => $hash,
        'actual_checksum' => $hash,
        'manifest_row_count' => 2,
        'size' => 120,
        'mtime' => $now - 300,
        'now' => $now,
        'today' => $date,
        'original_path_exists' => true
    ];

    $tests = [
        ['ORIGINAL_ELIGIBLE', [], 'ELIGIBLE_ORIGINAL_VERIFICATION'],
        ['SOURCE_DISABLED', ['source_enabled' => false], 'BLOCK_CONFIGURATION'],
        ['DELETE_DISABLED', ['delete_enabled' => false], 'BLOCK_CONFIGURATION'],
        ['QUEUE_UNMANAGED', ['managed' => false], 'BLOCK_CONFIGURATION'],
        ['CONFIG_CHANGED', ['config_unchanged' => false], 'BLOCK_CONFIGURATION'],
        ['NO_MANIFEST', ['manifest_found' => false], 'REVIEW_MANIFEST'],
        ['CHECKSUM_MISMATCH', ['actual_checksum' => str_repeat('a',64)], 'REVIEW_CONTENT_MISMATCH'],
        ['ZERO_ROWS', ['manifest_row_count' => 0], 'REVIEW_MANIFEST'],
        ['FILE_TOO_NEW', ['mtime' => $now - 10], 'REVIEW_FILE_NOT_STABLE'],
        ['FILE_TOO_OLD', ['mtime' => $now - 90000], 'REVIEW_FILE_NOT_STABLE'],
        ['OLDER_DATE', ['today' => '2000.01.01'], 'REVIEW_OTHER_DATE'],
        ['ORIGINAL_MISSING', ['original_path_exists' => false], 'REVIEW_ORIGINAL_MISSING'],
        ['QUARANTINE_ELIGIBLE', [
            'kind' => 'QUARANTINE',
            'original_path_exists' => false
        ], 'ELIGIBLE_QUARANTINE_VERIFICATION'],
        ['QUARANTINE_COLLISION', [
            'kind' => 'QUARANTINE',
            'original_path_exists' => true
        ], 'REVIEW_ORIGINAL_PATH_OCCUPIED'],
        ['MISSING_INPUT', ['manifest_checksum' => null], 'REVIEW_CONTENT_MISMATCH']
    ];

    $passed = 0;

    foreach ($tests as $test) {
        $input = array_merge($valid, $test[1]);
        $actual = dialupV03RecoveryDecision($input);

        if ($actual !== $test[2]) {
            throw new RuntimeException(
                'FAILED_' . $test[0] . '_' . $actual
            );
        }

        echo 'PASS: ' . $test[0] . "\n";
        $passed++;
    }

    echo "TESTS_PASSED=$passed\n";
    echo "POLICY_RESULT=PASS\n";
}

if (isset($_SERVER['SCRIPT_FILENAME']) &&
    realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if ($argc !== 2 || $argv[1] !== '--self-test') {
        exit(2);
    }

    dialupV03RecoveryPolicySelfTest();
}
