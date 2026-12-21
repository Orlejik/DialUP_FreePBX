<?php
// DIAL UP STEP 268.50.1123
// PHP 7.4 compatible. Staging only.

$baseDir = '/root/dialup_ftp_sources_v01/v03';
$destDir = '/opt/dialup';

function replaceOnce1123(
    string &$code,
    string $old,
    string $new
): void {
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'SOURCE_STRUCTURE_MISMATCH_COUNT_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

function read1123(string $path): string
{
    $content = file_get_contents($path);

    if (!is_string($content) || $content === '') {
        throw new RuntimeException('SOURCE_READ_FAILED');
    }

    return $content;
}

$base = read1123(
    $destDir . '/ftp_csv_pipeline_base_v02.php'
);

$pipeline = read1123(
    $destDir . '/ftp_csv_pipeline_v04.php'
);

$driver = read1123(
    $destDir . '/importer_v03_guarded_v06.php'
);

// Base V03: retain all validation and transaction logic.
// Remove only the obsolete prohibition against true.
// The base module itself contains no FTP delete operation.

replaceOnce1123(
    $base,
    'function dialupV03ProcessFtpCsvBaseV02(',
    'function dialupV03ProcessFtpCsvBaseV03('
);

$obsolete = <<<'OLD_BLOCK'
    // Deletion is deliberately unavailable until
    // its safety contract is implemented and tested.
    if ($commitAllowed && $deleteAfterImport) {
        throw new RuntimeException(
            'DELETE_MODE_NOT_READY'
        );
    }

OLD_BLOCK;

replaceOnce1123($base, $obsolete, '');

if (strpos($base, 'DELETE_MODE_NOT_READY') !== false ||
    strpos($base, 'ftp_delete(') !== false ||
    strpos($base, 'ftp_rename(') !== false) {
    throw new RuntimeException('BASE_SAFETY_CONTRACT_FAILED');
}

if (substr_count(
    $base,
    'dialupV03CommitCsvV02('
) !== 1) {
    throw new RuntimeException('TRANSACTION_CALL_INVALID');
}

// Pipeline V05: connect the new base and forward
// the real delete setting to the transaction.

replaceOnce1123(
    $pipeline,
    "require_once __DIR__ . '/ftp_csv_pipeline_base_v02.php';",
    "require_once __DIR__ . '/ftp_csv_pipeline_base_v03.php';"
);

replaceOnce1123(
    $pipeline,
    'function dialupV03ProcessFtpCsvV04(',
    'function dialupV03ProcessFtpCsvV05('
);

$count = substr_count(
    $pipeline,
    'dialupV03ProcessFtpCsvBaseV02('
);

if ($count !== 3) {
    throw new RuntimeException(
        'EXPECTED_THREE_BASE_CALLS_' . $count
    );
}

$pipeline = str_replace(
    'dialupV03ProcessFtpCsvBaseV02(',
    'dialupV03ProcessFtpCsvBaseV03(',
    $pipeline
);

// Change only the committed-import call in
// the Delete=Yes branch, not the preview or No branch.

$pattern = '~(\$result\s*=\s*' .
    'dialupV03ProcessFtpCsvBaseV03\(\s*' .
    '\$db,\s*\$conn,\s*\$queueId,\s*' .
    '\$directory,\s*\$filename,\s*true,\s*)' .
    'false(\s*,\s*\$expectedCiphertext,\s*' .
    '\$expectedPeriod\s*\))~';

$pipeline = preg_replace(
    $pattern,
    '$1true$2',
    $pipeline,
    1,
    $replacements
);

if (!is_string($pipeline) ||
    $replacements !== 1) {
    throw new RuntimeException(
        'DELETE_YES_CALL_NOT_UNIQUELY_FOUND'
    );
}

if (substr_count(
    $pipeline,
    'dialupV03ProcessFtpCsvBaseV03('
) !== 3) {
    throw new RuntimeException('BASE_CALL_COUNT_INVALID');
}

// Importer Guarded V07: connect Pipeline V05.

replaceOnce1123(
    $driver,
    "require_once __DIR__ . '/ftp_csv_pipeline_v04.php';",
    "require_once __DIR__ . '/ftp_csv_pipeline_v05.php';"
);

replaceOnce1123(
    $driver,
    'dialupV03ProcessFtpCsvV04(',
    'dialupV03ProcessFtpCsvV05('
);

foreach ([
    'QUEUE_CONFIG_CHANGED_STOP',
    'QUEUE_CONFIG_CHANGED_DURING_TRANSACTION',
    'QUEUE_CONFIG_CHANGED_AFTER_COMMIT',
    'enable-importer-v02',
    'enable-importer-v03',
    'dialup-importer.lock'
] as $guard) {
    if (strpos($driver, $guard) === false) {
        throw new RuntimeException(
            'DRIVER_GUARD_MISSING'
        );
    }
}

$output = [
    'ftp_csv_pipeline_base_v03.php' => $base,
    'ftp_csv_pipeline_v05.php' => $pipeline,
    'importer_v03_guarded_v07.php' => $driver
];

// Build all outputs only after every transformation
// and safety check has completed successfully.

foreach ($output as $name => $content) {
    $path = $baseDir . '/' . $name;

    if (file_exists($path)) {
        throw new RuntimeException('OUTPUT_ALREADY_EXISTS');
    }
}

foreach ($output as $name => $content) {
    if (file_put_contents(
        $baseDir . '/' . $name,
        $content,
        LOCK_EX
    ) === false) {
        throw new RuntimeException('OUTPUT_WRITE_FAILED');
    }

    echo "PASS: BUILT_" . $name . "\n";
}

echo "PASS: DELETE_YES_TRANSACTION_PARAMETER_FIXED\n";
echo "PASS: BASE_PIPELINE_HAS_NO_FTP_DELETE\n";
echo "PASS: EXISTING_CONFIG_GUARDS_PRESERVED\n";
