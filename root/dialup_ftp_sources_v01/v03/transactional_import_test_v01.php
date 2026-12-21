<?php
require_once __DIR__ . '/transactional_import_v01.php';

$ref = new ReflectionFunction('dialupV03CommitCsv');

if ($ref->getNumberOfRequiredParameters() !== 6) {
    exit("FAIL: IMPORT FUNCTION CONTRACT\n");
}

if ($ref->getReturnType() === null ||
    (string)$ref->getReturnType() !== 'string') {
    exit("FAIL: RETURN TYPE\n");
}

$source = file_get_contents(
    __DIR__ . '/transactional_import_v01.php'
);

$checks = [
    'BEGIN_TRANSACTION' => '$db->beginTransaction()',
    'ROLLBACK' => '$db->rollBack()',
    'COMMIT' => '$db->commit()',
    'JOBS_INSERT' => 'INSERT INTO dialup_jobs',
    'MANIFEST_INSERT' => 'INSERT INTO dialup_import_files_v02',
    'DUPLICATE_CHECK' => 'ALREADY_IMPORTED',
    'QUEUE_CONTROL' => 's.enabled = 1',
    'TODAY_FILTER' => 'Europe/Chisinau'
];

foreach ($checks as $name => $needle) {
    if (strpos($source, $needle) === false) {
        exit("FAIL: $name\n");
    }
    echo "PASS: $name\n";
}

if (preg_match('/\bftp_(?:delete|put|get|connect)\s*\(/', $source)) {
    exit("FAIL: UNEXPECTED FTP OPERATION\n");
}

echo "PASS: NO FTP OPERATIONS\n";
echo "PASS: OFFLINE CONTRACT TEST\n";
