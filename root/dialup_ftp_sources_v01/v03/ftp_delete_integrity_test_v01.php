<?php
require_once __DIR__ .
    '/ftp_delete_integrity_guard_v01.php';

function assertGuard(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$today = dialupFtpToday();
$checksum = hash('sha256', 'test-csv-content');
$mtime = time() - 300;

assertGuard(
    dialupV03DeleteCandidateValid(
        115,
        $today . '_123456.csv',
        $checksum,
        100,
        $mtime
    ),
    'VALID_CURRENT_DAY_CANDIDATE'
);

assertGuard(
    !dialupV03DeleteCandidateValid(
        104,
        $today . '_123456.csv',
        $checksum,
        0,
        $mtime
    ),
    'ZERO_SIZE_REJECTED'
);

assertGuard(
    !dialupV03DeleteCandidateValid(
        115,
        '2020.01.01_123456.csv',
        $checksum,
        100,
        $mtime
    ),
    'OLD_DATE_REJECTED'
);

assertGuard(
    !dialupV03DeleteCandidateValid(
        115,
        $today . '_123456.csv',
        'invalid-checksum',
        100,
        $mtime
    ),
    'INVALID_CHECKSUM_REJECTED'
);

assertGuard(
    !dialupV03DeleteCandidateValid(
        115,
        $today . '_123456.csv',
        $checksum,
        100,
        time() - 30
    ),
    'RECENT_UPLOAD_REJECTED'
);

assertGuard(
    !dialupV03DeleteCandidateValid(
        115,
        '../' . $today . '_123456.csv',
        $checksum,
        100,
        $mtime
    ),
    'PATH_TRAVERSAL_REJECTED'
);

assertGuard(
    !dialupV03DeleteCandidateValid(
        115,
        $today . '_123456.csv',
        $checksum,
        52428801,
        $mtime
    ),
    'OVERSIZED_FILE_REJECTED'
);

$source = file_get_contents(
    __DIR__ . '/ftp_delete_integrity_guard_v01.php'
);

assertGuard(
    strpos($source, 'hash_equals(') !== false &&
    strpos($source, 'hash_file(') !== false,
    'SHA256_CONTENT_VERIFICATION'
);

assertGuard(
    strpos($source, 'ftp_size(') !== false &&
    strpos($source, 'ftp_mdtm(') !== false,
    'REMOTE_METADATA_VERIFICATION'
);

assertGuard(
    !preg_match(
        '/\bftp_(?:delete|rename|put)\s*\(/',
        $source
    ),
    'NO_REMOTE_WRITE_OPERATIONS'
);

echo "PASS: INTEGRITY_GUARD_TEST\n";
