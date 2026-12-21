<?php
// DIALUP_FTP_CSV_PIPELINE_V02
// PHP 7.4.
// Staging module, not connected to production importer.
// Import is delegated to the tested V01 pipeline.
// Remote cleanup is attempted only for a NEWLY committed CSV.

require_once __DIR__ . '/ftp_csv_pipeline_base_v02.php';
require_once __DIR__ . '/ftp_quarantine_delete_v01.php';
require_once __DIR__ . '/ftp_queue_config_guard_v01.php';

function dialupV03ProcessFtpCsvV04(
    PDO $db,
    $conn,
    int $queueId,
    string $directory,
    string $filename,
    bool $commitAllowed,
    bool $deleteAfterImport,
    string $expectedCiphertext,
    int $expectedPeriod
): string {

    // Dry-run never downloads, imports or deletes.
    if (!$commitAllowed) {
        return dialupV03ProcessFtpCsvBaseV02(
            $db,
            $conn,
            $queueId,
            $directory,
            $filename,
            false,
            false,
            $expectedCiphertext,
            $expectedPeriod
        );
    }

    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        $deleteAfterImport
    )) {
        return 'SOURCE_CONFIGURATION_CHANGED';
    }
    // Preserve original V01 behavior when deletion is OFF.
    if (!$deleteAfterImport) {
        return dialupV03ProcessFtpCsvBaseV02(
            $db,
            $conn,
            $queueId,
            $directory,
            $filename,
            true,
            false,
            $expectedCiphertext,
            $expectedPeriod
        );
    }

    $folder = 'DU_GR_' . $queueId;

    if (!dialupFtpEligibleFile(
        $folder,
        $filename,
        $queueId,
        true,
        dialupFtpToday()
    )) {
        return 'NOT_ELIGIBLE';
    }

    if (basename(rtrim($directory, '/')) !== $folder ||
        strpos($directory, '..') !== false ||
        strpos($directory, "\0") !== false) {
        throw new RuntimeException('INVALID_FTP_DIRECTORY');
    }

    $remote = rtrim($directory, '/') . '/' . $filename;

    // Capture the remote metadata before the import.
    $size = @ftp_size($conn, $remote);
    $mtime = @ftp_mdtm($conn, $remote);

    if ($size < 1 || $size > 52428800 ||
        $mtime <= 0 || $mtime > time() - 120) {
        return 'FILE_NOT_READY';
    }

    // This performs the real CSV download, parsing and
    // transactional database commit.
    // Deletion stays OFF inside the V01 pipeline.
    $result = dialupV03ProcessFtpCsvBaseV02(
            $db,
            $conn,
            $queueId,
            $directory,
            $filename,
            true,
            false,
            $expectedCiphertext,
            $expectedPeriod
        );

    // Never delete a duplicate, waiting file, or failed import.
    if ($result !== 'IMPORTED') {
        return $result;
    }

    // A successful database COMMIT already happened.
    // From here onward, cleanup failure must not
    // cause another import attempt or roll back jobs.

    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        $deleteAfterImport
    )) {
        return 'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED';
    }
    $sourceKey = $folder . '/' . $filename;

    $manifest = $db->prepare("
        SELECT checksum
        FROM dialup_import_files_v02
        WHERE source_file = ?
          AND group_id = ?
        LIMIT 1
    ");

    try {
        $manifest->execute([$sourceKey, $queueId]);
        $checksum = $manifest->fetchColumn();

        if (!is_string($checksum) ||
            !preg_match('/^[a-f0-9]{64}$/D', $checksum)) {
            return 'IMPORTED_CLEANUP_MANIFEST_MISSING';
        }

        // Verify the file still has the same metadata
        // that it had before the import.
        if (@ftp_size($conn, $remote) !== $size ||
            @ftp_mdtm($conn, $remote) !== $mtime) {
            return 'IMPORTED_CLEANUP_SOURCE_CHANGED';
        }

        // Quarantine module:
        // 1. Confirm matching committed manifest.
        // 2. Recheck source SHA-256.
        // 3. Rename to unique quarantine path.
        // 4. Recheck quarantined SHA-256.
        // 5. Delete only the quarantined path.
        if (!dialupV03QueueSnapshotValid(
            $db,
            $queueId,
            $expectedCiphertext,
            $expectedPeriod,
            $deleteAfterImport
        )) {
            return 'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED';
        }
        $cleanup = dialupV03QuarantineDelete(
            $db,
            $conn,
            $queueId,
            $directory,
            $filename,
            $checksum,
            (int)$size,
            (int)$mtime,
            true
        );

        if ($cleanup === 'DELETED') {
            return 'IMPORTED_AND_DELETED';
        }

        // Distinct statuses preserve the fact that
        // database import was already committed.
        // Recovery must not blindly re-import or delete.
        return 'IMPORTED_CLEANUP_' . $cleanup;

    } catch (Throwable $e) {
        // Do not expose credentials or internal errors.
        // Database import was already committed.
        return 'IMPORTED_CLEANUP_ERROR';
    }
}
