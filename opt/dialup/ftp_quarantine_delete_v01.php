<?php
// DIALUP_FTP_QUARANTINE_DELETE_V01
// PHP 7.4.
// NOT YET CONNECTED TO IMPORTER.
// Requires a committed import manifest and explicit caller authorization.

require_once __DIR__ . '/ftp_delete_integrity_guard_v01.php';

function dialupV03QuarantineName(
    string $filename,
    string $randomHex
): string {
    if (!preg_match('/^[0-9a-f]{32}$/D', $randomHex)) {
        throw new RuntimeException('INVALID_QUARANTINE_TOKEN');
    }

    if (!preg_match(
        '/^[0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv$/D',
        $filename
    )) {
        throw new RuntimeException('INVALID_FILENAME');
    }

    return '.' . $filename .
        '.dialup-delete-' . $randomHex;
}

function dialupV03VerifyQuarantine(
    $conn,
    string $remote,
    string $expectedChecksum,
    int $expectedSize
): bool {
    if ($expectedSize < 1 ||
        $expectedSize > 52428800 ||
        !preg_match('/^[a-f0-9]{64}$/D', $expectedChecksum)) {
        return false;
    }

    if (@ftp_size($conn, $remote) !== $expectedSize) {
        return false;
    }

    $mtimeBefore = @ftp_mdtm($conn, $remote);

    if ($mtimeBefore <= 0) {
        return false;
    }

    $tmp = tempnam(sys_get_temp_dir(), 'du_qverify_');

    if ($tmp === false) {
        return false;
    }

    try {
        if (!@ftp_get($conn, $tmp, $remote, FTP_BINARY)) {
            return false;
        }

        clearstatcache(true, $tmp);

        if (filesize($tmp) !== $expectedSize) {
            return false;
        }

        $actual = hash_file('sha256', $tmp);

        if (!is_string($actual) ||
            !hash_equals($expectedChecksum, $actual)) {
            return false;
        }

        return @ftp_size($conn, $remote) === $expectedSize
            && @ftp_mdtm($conn, $remote) === $mtimeBefore;

    } finally {
        @unlink($tmp);
    }
}

function dialupV03QuarantineDelete(
    PDO $db,
    $conn,
    int $queueId,
    string $directory,
    string $filename,
    string $expectedChecksum,
    int $expectedSize,
    int $expectedMtime,
    bool $explicitlyAllowed
): string {

    if (!$explicitlyAllowed) {
        return 'DELETE_DISABLED';
    }

    if (!dialupV03DeleteCandidateValid(
        $queueId,
        $filename,
        $expectedChecksum,
        $expectedSize,
        $expectedMtime
    )) {
        return 'INVALID_CANDIDATE';
    }

    if (basename(rtrim($directory, '/')) !==
        'DU_GR_' . $queueId ||
        strpos($directory, '..') !== false ||
        strpos($directory, "\0") !== false) {
        return 'INVALID_DIRECTORY';
    }

    $sourceKey = 'DU_GR_' . $queueId . '/' . $filename;

    // Confirm successful database COMMIT before any FTP change.
    // Never delete a file without an exact matching manifest.
    $stmt = $db->prepare("
        SELECT checksum
        FROM dialup_import_files_v02
        WHERE source_file = ?
          AND group_id = ?
          AND checksum = ?
        LIMIT 1
    ");

    $stmt->execute([
        $sourceKey,
        $queueId,
        $expectedChecksum
    ]);

    if (!$stmt->fetchColumn()) {
        return 'MANIFEST_NOT_CONFIRMED';
    }

    $directory = rtrim($directory, '/');
    $original = $directory . '/' . $filename;

    if (!dialupV03VerifyRemoteBeforeDelete(
        $conn,
        $queueId,
        $directory,
        $filename,
        $expectedChecksum,
        $expectedSize,
        $expectedMtime
    )) {
        return 'SOURCE_VERIFICATION_FAILED';
    }

    // A unique quarantine name prevents accidental deletion
    // of another file subsequently uploaded at the old path.
    $token = bin2hex(random_bytes(16));
    $quarantineName = dialupV03QuarantineName(
        $filename,
        $token
    );
    $quarantine = $directory . '/' . $quarantineName;

    if (@ftp_size($conn, $quarantine) >= 0) {
        return 'QUARANTINE_COLLISION';
    }

    if (!@ftp_rename($conn, $original, $quarantine)) {
        return 'QUARANTINE_RENAME_FAILED';
    }

    // From here on, the original filename is no longer
    // the deletion target.
    $verified = dialupV03VerifyQuarantine(
        $conn,
        $quarantine,
        $expectedChecksum,
        $expectedSize
    );

    if (!$verified) {
        // Restore only if the original path is absent.
        // A failed restore requires manual reconciliation.
        if (@ftp_size($conn, $original) < 0 &&
            @ftp_rename($conn, $quarantine, $original)) {
            return 'VERIFICATION_FAILED_RESTORED';
        }

        return 'VERIFICATION_FAILED_QUARANTINED';
    }

    if (@ftp_delete($conn, $quarantine)) {
        return 'DELETED';
    }

    // Do not attempt deleting the original filename.
    // Leave quarantine for controlled reconciliation.
    return 'DELETE_FAILED_QUARANTINED';
}
