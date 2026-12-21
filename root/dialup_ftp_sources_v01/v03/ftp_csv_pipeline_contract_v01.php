<?php
require_once __DIR__ . '/ftp_csv_pipeline_v01.php';

$ref = new ReflectionFunction(
    'dialupV03ProcessFtpCsv'
);

if ($ref->getNumberOfRequiredParameters() !== 7) {
    exit("FAIL: PIPELINE_FUNCTION_CONTRACT\n");
}

echo "PASS: FUNCTION_CONTRACT\n";

$source = file_get_contents(
    __DIR__ . '/ftp_csv_pipeline_v01.php'
);

$checks = [
    'TODAY_FILTER' => 'dialupFtpEligibleFile(',
    'FILE_SIZE' => 'ftp_size(',
    'FILE_MTIME' => 'ftp_mdtm(',
    'DOWNLOAD' => 'ftp_get(',
    'CSV_PARSER' => 'dialupV02CsvRows(',
    'CHECKSUM' => "hash_file(",
    'TRANSACTION' => 'dialupV03CommitCsv(',
    'TEMP_CLEANUP' => 'unlink($tmp)',
    'DELETE_GUARD' => 'DELETE_MODE_NOT_READY',
    'DRY_RUN' => 'READY_FOR_IMPORT'
];

foreach ($checks as $name => $needle) {
    if (strpos($source, $needle) === false) {
        exit("FAIL: $name\n");
    }

    echo "PASS: $name\n";
}

if (preg_match(
    '/\bftp_(?:delete|put|rename)\s*\(/',
    $source
)) {
    exit("FAIL: UNSAFE_FTP_WRITE_OPERATION\n");
}

echo "PASS: FTP_WRITES_BLOCKED\n";
echo "PASS: PIPELINE_CONTRACT\n";
