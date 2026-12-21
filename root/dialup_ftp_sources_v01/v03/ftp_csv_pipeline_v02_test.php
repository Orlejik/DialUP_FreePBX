<?php
require_once __DIR__ . '/ftp_csv_pipeline_v02.php';

function verifyV02(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }

    echo "PASS: $label\n";
}

$ref = new ReflectionFunction(
    'dialupV03ProcessFtpCsvV02'
);

verifyV02(
    $ref->getNumberOfRequiredParameters() === 7,
    'FUNCTION_CONTRACT'
);

$source = file_get_contents(
    __DIR__ . '/ftp_csv_pipeline_v02.php'
);

$checks = [
    'DRY_RUN_PROTECTION' => 'if (!$commitAllowed)',
    'DELETE_DISABLED_COMPATIBILITY' => 'if (!$deleteAfterImport)',
    'ORIGINAL_PIPELINE' => 'dialupV03ProcessFtpCsv(',
    'COMMIT_RESULT_CHECK' => "if (\$result !== 'IMPORTED')",
    'MANIFEST_CONFIRMATION' => 'dialup_import_files_v02',
    'QUARANTINE_CLEANUP' => 'dialupV03QuarantineDelete(',
    'SUCCESS_STATUS' => 'IMPORTED_AND_DELETED',
    'CLEANUP_FAILURE_STATUS' => 'IMPORTED_CLEANUP_',
    'SOURCE_METADATA_CHECK' => 'ftp_mdtm('
];

foreach ($checks as $label => $needle) {
    verifyV02(
        strpos($source, $needle) !== false,
        $label
    );
}

// This wrapper must never directly remove FTP files.
// Only the quarantine module may do so.
verifyV02(
    !preg_match(
        '/\bftp_(?:delete|rename|put)\s*\(/',
        $source
    ),
    'NO_DIRECT_FTP_WRITES'
);

echo "PASS: PIPELINE_V02_OFFLINE_CONTRACT\n";
