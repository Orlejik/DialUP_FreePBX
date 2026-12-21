<?php
// Rebuild V03 only from the verified V02 source.

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replaceOnce1095(
    string &$code,
    string $search,
    string $replacement
): void {
    $count = substr_count($code, $search);

    if ($count !== 1) {
        throw new RuntimeException(
            'SOURCE_STRUCTURE_MISMATCH_' . $count
        );
    }

    $code = str_replace($search, $replacement, $code);
}

replaceOnce1095(
    $code,
    "require_once __DIR__ . '/ftp_quarantine_delete_v01.php';",
    "require_once __DIR__ . '/ftp_quarantine_delete_v01.php';\n" .
    "require_once __DIR__ . '/ftp_queue_config_guard_v01.php';"
);

replaceOnce1095(
    $code,
    'function dialupV03ProcessFtpCsvV02(',
    'function dialupV03ProcessFtpCsvV03('
);

replaceOnce1095(
    $code,
    "    bool \$deleteAfterImport\n): string {",
    "    bool \$deleteAfterImport,\n" .
    "    string \$expectedCiphertext,\n" .
    "    int \$expectedPeriod\n): string {"
);

$precheck = <<<'CHECK'
    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        $deleteAfterImport
    )) {
        return 'SOURCE_CONFIGURATION_CHANGED';
    }

CHECK;

replaceOnce1095(
    $code,
    '    // Preserve original V01 behavior when deletion is OFF.',
    $precheck .
    '    // Preserve original V01 behavior when deletion is OFF.'
);

$cleanupCheck = <<<'CHECK'
    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        $deleteAfterImport
    )) {
        return 'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED';
    }

CHECK;

replaceOnce1095(
    $code,
    "    \$sourceKey = \$folder . '/' . \$filename;",
    $cleanupCheck .
    "    \$sourceKey = \$folder . '/' . \$filename;"
);

$finalCheck = <<<'CHECK'
        if (!dialupV03QueueSnapshotValid(
            $db,
            $queueId,
            $expectedCiphertext,
            $expectedPeriod,
            $deleteAfterImport
        )) {
            return 'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED';
        }

CHECK;

replaceOnce1095(
    $code,
    '        $cleanup = dialupV03QuarantineDelete(',
    $finalCheck .
    '        $cleanup = dialupV03QuarantineDelete('
);

if (strpos($code, 'replaceOnce1095(') !== false ||
    strpos($code, "\nOLD\n") !== false) {
    throw new RuntimeException('BUILDER_CODE_LEAK');
}

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: PIPELINE_REBUILT_FROM_V02\n";
