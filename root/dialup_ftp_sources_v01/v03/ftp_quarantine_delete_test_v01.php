<?php
require_once __DIR__ . '/ftp_quarantine_delete_v01.php';

function verify(bool $result, string $name): void
{
    if (!$result) {
        throw new RuntimeException('FAILED_' . $name);
    }

    echo "PASS: $name\n";
}

$name = dialupV03QuarantineName(
    '2026.12.15_123456.csv',
    str_repeat('a', 32)
);

verify(
    $name ===
        '.2026.12.15_123456.csv.dialup-delete-' .
        str_repeat('a', 32),
    'UNIQUE_QUARANTINE_NAME'
);

$invalidBlocked = false;

try {
    dialupV03QuarantineName(
        '../wrong.csv',
        str_repeat('b', 32)
    );
} catch (RuntimeException $e) {
    $invalidBlocked = true;
}

verify($invalidBlocked, 'INVALID_FILENAME_BLOCKED');

$source = file_get_contents(
    __DIR__ . '/ftp_quarantine_delete_v01.php'
);

$required = [
    'MANIFEST_VERIFICATION' =>
        'MANIFEST_NOT_CONFIRMED',
    'PRE_RENAME_INTEGRITY' =>
        'dialupV03VerifyRemoteBeforeDelete(',
    'QUARANTINE_RENAME' =>
        'ftp_rename(',
    'POST_RENAME_SHA256' =>
        'dialupV03VerifyQuarantine(',
    'QUARANTINE_DELETE' =>
        'ftp_delete($conn, $quarantine)',
    'RESTORE_ON_FAILURE' =>
        'VERIFICATION_FAILED_RESTORED',
    'FAILED_RESTORE_STATE' =>
        'VERIFICATION_FAILED_QUARANTINED',
    'FAILED_DELETE_STATE' =>
        'DELETE_FAILED_QUARANTINED',
    'EXPLICIT_DELETE_GATE' =>
        'DELETE_DISABLED'
];

foreach ($required as $label => $needle) {
    verify(
        strpos($source, $needle) !== false,
        $label
    );
}

verify(
    strpos($source, 'ftp_delete($conn, $original)') === false,
    'ORIGINAL_FILENAME_NEVER_DELETED'
);

$ref = new ReflectionFunction('dialupV03QuarantineDelete');

verify(
    $ref->getNumberOfRequiredParameters() === 9,
    'FUNCTION_CONTRACT'
);

echo "PASS: OFFLINE_CONTRACT_TEST\n";
