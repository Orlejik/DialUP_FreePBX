<?php
// DIALUP_FTP_DELETE_INTEGRITY_GUARD_V01
// PHP 7.4.
// Read-only integrity verification.
// This module does NOT delete or rename remote files.

require_once __DIR__ . '/ftp_file_selector_v01.php';

function dialupV03DeleteCandidateValid(
    int $queueId,
    string $filename,
    string $checksum,
    int $size,
    int $mtime
): bool {
    if ($queueId <= 0 ||
        $queueId > 999999999 ||
        $size < 1 ||
        $size > 52428800 ||
        $mtime <= 0 ||
        !preg_match('/^[a-f0-9]{64}$/D', $checksum)) {
        return false;
    }

    $today = dialupFtpToday();

    if (!dialupFtpEligibleFile(
        'DU_GR_' . $queueId,
        $filename,
        $queueId,
        true,
        $today
    )) {
        return false;
    }

    $now = time();

    return $mtime <= $now - 120
        && $mtime >= $now - 86400
        && $mtime <= $now + 60;
}

function dialupV03VerifyRemoteBeforeDelete(
    $conn,
    int $queueId,
    string $directory,
    string $filename,
    string $expectedChecksum,
    int $expectedSize,
    int $expectedMtime
): bool {

    if (!dialupV03DeleteCandidateValid(
        $queueId,
        $filename,
        $expectedChecksum,
        $expectedSize,
        $expectedMtime
    )) {
        return false;
    }

    // Only work inside the configured queue folder.
    // This path must originate from the previously
    // validated encrypted queue source configuration.
    if (basename(rtrim($directory, '/')) !==
        'DU_GR_' . $queueId) {
        return false;
    }

    if (strpos($directory, "\0") !== false ||
        strpos($directory, '..') !== false) {
        return false;
    }

    $remote = rtrim($directory, '/') . '/' . $filename;

    $sizeBefore = @ftp_size($conn, $remote);
    $mtimeBefore = @ftp_mdtm($conn, $remote);

    if ($sizeBefore !== $expectedSize ||
        $mtimeBefore !== $expectedMtime) {
        return false;
    }

    $tmp = tempnam(
        sys_get_temp_dir(),
        'dialup_verify_'
    );

    if ($tmp === false) {
        return false;
    }

    try {
        if (!@ftp_get(
            $conn,
            $tmp,
            $remote,
            FTP_BINARY
        )) {
            return false;
        }

        clearstatcache(true, $tmp);

        if (filesize($tmp) !== $expectedSize) {
            return false;
        }

        $actualChecksum = hash_file(
            'sha256',
            $tmp
        );

        if (!is_string($actualChecksum) ||
            !hash_equals(
                $expectedChecksum,
                $actualChecksum
            )) {
            return false;
        }

        $sizeAfter = @ftp_size($conn, $remote);
        $mtimeAfter = @ftp_mdtm($conn, $remote);

        if ($sizeAfter !== $expectedSize ||
            $mtimeAfter !== $expectedMtime) {
            return false;
        }

        // This means verification succeeded.
        // It does NOT authorize an independent
        // delete operation at a later time.
        return true;

    } finally {
        @unlink($tmp);
    }
}
