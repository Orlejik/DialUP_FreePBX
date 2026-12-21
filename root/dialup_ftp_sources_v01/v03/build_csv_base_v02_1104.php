<?php
// DIALUP_CSV_BASE_V02_BUILDER_1104
// PHP 7.4 compatible.

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replace1104(
    string &$code,
    string $old,
    string $new
): void {
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'STRUCTURE_MISMATCH_COUNT_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

// Use guarded transaction V02 rather than V01.

replace1104(
    $code,
    "require_once __DIR__ . '/transactional_import_v01.php';",
    "require_once __DIR__ . '/transactional_import_v02.php';"
);

// Preserve original base pipeline unchanged.

replace1104(
    $code,
    'function dialupV03ProcessFtpCsv(',
    'function dialupV03ProcessFtpCsvBaseV02('
);

// Accept original queue configuration snapshot.

replace1104(
    $code,
    <<<'OLD'
    bool $commitAllowed,
    bool $deleteAfterImport
): string {
OLD,
    <<<'NEW'
    bool $commitAllowed,
    bool $deleteAfterImport,
    string $expectedCiphertext,
    int $expectedPeriod
): string {
NEW
);

// Switch transactional commit to the guarded function.

replace1104(
    $code,
    'return dialupV03CommitCsv(',
    'return dialupV03CommitCsvV02('
);

// Pass the snapshot into the row-locked transaction.

replace1104(
    $code,
    <<<'OLD'
            $checksum,
            $rows
        );
OLD,
    <<<'NEW'
            $checksum,
            $rows,
            $expectedCiphertext,
            $expectedPeriod,
            $deleteAfterImport
        );
NEW
);

// Fail closed if an old commit path remains.

if (strpos($code, 'dialupV03CommitCsv(') !== false) {
    throw new RuntimeException(
        'UNGUARDED_COMMIT_PATH_REMAINS'
    );
}

if (substr_count(
    $code,
    'dialupV03CommitCsvV02('
) !== 1) {
    throw new RuntimeException(
        'GUARDED_COMMIT_COUNT_INVALID'
    );
}

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: GUARDED_CSV_BASE_BUILT\n";
