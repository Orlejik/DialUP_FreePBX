<?php
// DIALUP_FTP_CSV_PIPELINE_V01
// PHP 7.4.
// Must execute under shared V02/V03 importer lock.
// Never delete remote files in this version.

require_once __DIR__ . '/csv_parser_v02_reused.php';
require_once __DIR__ . '/ftp_file_selector_v01.php';
require_once __DIR__ . '/transactional_import_v02.php';

function dialupV03ProcessFtpCsvBaseV02(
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

    if ($queueId <= 0) {
        throw new RuntimeException('INVALID_QUEUE');
    }

    $folder = 'DU_GR_' . $queueId;
    $today = dialupFtpToday();

    if (!dialupFtpEligibleFile(
        $folder,
        $filename,
        $queueId,
        true,
        $today
    )) {
        return 'NOT_ELIGIBLE';
    }

    // Deletion is deliberately unavailable until
    // its safety contract is implemented and tested.
    if ($commitAllowed && $deleteAfterImport) {
        throw new RuntimeException(
            'DELETE_MODE_NOT_READY'
        );
    }

    $remote = rtrim($directory, '/') .
        '/' . $filename;

    $sourceKey = $folder . '/' . $filename;

    if (strlen($sourceKey) > 176) {
        throw new RuntimeException(
            'SOURCE_KEY_TOO_LONG'
        );
    }

    $size = @ftp_size($conn, $remote);
    $mtime = @ftp_mdtm($conn, $remote);

    if ($size < 1 ||
        $size > 52428800 ||
        $mtime <= 0 ||
        time() - $mtime < 120 ||
        $mtime > time() + 60) {
        return 'FILE_NOT_READY';
    }

    // Preview never downloads CSV or writes to DB.
    if (!$commitAllowed) {
        return 'READY_FOR_IMPORT';
    }

    $tmp = tempnam(
        sys_get_temp_dir(),
        'dialup_v03_'
    );

    if ($tmp === false) {
        throw new RuntimeException(
            'TEMP_FILE_FAILED'
        );
    }

    try {
        if (!@ftp_get(
            $conn,
            $tmp,
            $remote,
            FTP_BINARY
        )) {
            throw new RuntimeException(
                'DOWNLOAD_FAILED'
            );
        }

        clearstatcache(true, $tmp);

        $downloadSize = filesize($tmp);

        if ($downloadSize === false ||
            $downloadSize !== $size ||
            @ftp_size($conn, $remote) !== $size ||
            @ftp_mdtm($conn, $remote) !== $mtime) {
            throw new RuntimeException(
                'REMOTE_FILE_CHANGED'
            );
        }

        $rows = dialupV02CsvRows(
            $tmp,
            $sourceKey
        );

        $checksum = hash_file(
            'sha256',
            $tmp
        );

        if (!is_string($checksum)) {
            throw new RuntimeException(
                'CHECKSUM_FAILED'
            );
        }

        $listDate = str_replace(
            '.',
            '-',
            $today
        );

        return dialupV03CommitCsvV02(
            $db,
            $queueId,
            $sourceKey,
            $listDate,
            $checksum,
            $rows,
            $expectedCiphertext,
            $expectedPeriod,
            $deleteAfterImport
        );

    } finally {
        @unlink($tmp);
    }
}
