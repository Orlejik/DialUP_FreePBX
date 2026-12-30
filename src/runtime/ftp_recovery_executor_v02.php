<?php
// DIALUP_FTP_RECOVERY_EXECUTOR_V02
// PHP 7.4.
// Not connected to cron or the production importer.

require_once __DIR__ . '/ftp_recovery_policy_v01.php';
require_once __DIR__ . '/ftp_queue_config_guard_v01.php';
require_once __DIR__ . '/ftp_quarantine_delete_v01.php';

function dialupV03RecoveryWriteGate(
    bool $explicitlyAllowed
): bool {
    if (!$explicitlyAllowed) {
        return false;
    }

    if (file_exists('/etc/dialup/enable-importer-v02')) {
        return false;
    }

    $gate = '/etc/dialup/enable-importer-v03';

    if (!is_file($gate)) {
        return false;
    }

    return trim((string)@file_get_contents($gate))
        === 'ENABLED';
}

// Obtain the same exclusive lock used by the importer.
// Recovery runs as a separate operation, not inside
// an importer that already owns this lock.
function dialupV03RecoveryAcquireLock()
{
    $path = '/var/lib/asterisk/dialup-importer.lock';

    $handle = @fopen($path, 'c');

    if ($handle === false) {
        return false;
    }

    if (!@flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return false;
    }

    return $handle;
}
function dialupV03RecoveryExecute(
    PDO $db,
    $ftp,
    int $queueId,
    string $directory,
    string $remoteName,
    string $kind,
    string $expectedCiphertext,
    int $expectedPeriod,
    bool $explicitlyAllowed
): string {
    // Never execute recovery while the V02 importer
    // is active or the V03 activation gate is absent.
    if (!dialupV03RecoveryWriteGate($explicitlyAllowed)) {
        return 'RECOVERY_DISABLED';
    }

    $recoveryLock = dialupV03RecoveryAcquireLock();

    if ($recoveryLock === false) {
        return 'RECOVERY_BUSY';
    }

    try {
        // Recheck activation after acquiring the shared lock.
        if (!dialupV03RecoveryWriteGate($explicitlyAllowed)) {
            return 'RECOVERY_DISABLED_AFTER_LOCK';
        }

    if ($queueId < 1 || $queueId > 999999999 ||
        $expectedCiphertext === '' ||
        $expectedPeriod < 60 ||
        $expectedPeriod > 86400) {
        return 'INVALID_REQUEST';
    }

    $folder = 'DU_GR_' . $queueId;
    $directory = rtrim($directory, '/');

    if (basename($directory) !== $folder ||
        strpos($directory, '..') !== false ||
        strpos($directory, "\0") !== false) {
        return 'INVALID_DIRECTORY';
    }

    if ($kind !== 'ORIGINAL' &&
        $kind !== 'QUARANTINE') {
        return 'INVALID_KIND';
    }

    $filename = $remoteName;

    if ($kind === 'QUARANTINE') {
        if (!preg_match(
            '/^\.([0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv)' .
            '\.dialup-delete-[a-f0-9]{32}$/D',
            $remoteName,
            $matches
        )) {
            return 'INVALID_QUARANTINE_NAME';
        }

        $filename = $matches[1];
    }

    if (!preg_match(
        '/^([0-9]{4}\.[0-9]{2}\.[0-9]{2})_[0-9]{1,40}\.csv$/D',
        $filename,
        $matches
    )) {
        return 'INVALID_FILENAME';
    }

    $today = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y.m.d');

    if ($matches[1] !== $today) {
        return 'REVIEW_OTHER_DATE';
    }

    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        true
    )) {
        return 'BLOCK_CONFIGURATION';
    }

    $sourceKey = $folder . '/' . $filename;

    $stmt = $db->prepare("
        SELECT checksum, row_count, list_date
        FROM dialup_import_files_v02
        WHERE source_file = ?
          AND group_id = ?
        LIMIT 1
    ");

    $stmt->execute([$sourceKey, $queueId]);
    $manifest = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$manifest ||
        !is_string($manifest['checksum']) ||
        !preg_match(
            '/^[a-f0-9]{64}$/D',
            $manifest['checksum']
        ) ||
        (int)$manifest['row_count'] <= 0 ||
        $manifest['list_date'] !==
            str_replace('.', '-', $today)) {
        return 'REVIEW_MANIFEST';
    }

    $remote = $directory . '/' . $remoteName;
    $original = $directory . '/' . $filename;

    $size = @ftp_size($ftp, $remote);
    $mtime = @ftp_mdtm($ftp, $remote);
    $now = time();

    if (!is_int($size) || !is_int($mtime) ||
        $size < 1 || $size > 52428800 ||
        $mtime <= 0 ||
        $mtime > $now - 120 ||
        $mtime < $now - 86400) {
        return 'REVIEW_FILE_NOT_STABLE';
    }

    $originalPresent = $kind === 'ORIGINAL'
        ? $size >= 0
        : @ftp_size($ftp, $original) >= 0;

    // Verify the actual FTP contents, not just metadata.
    if ($kind === 'ORIGINAL') {
        $verified = dialupV03VerifyRemoteBeforeDelete(
            $ftp,
            $queueId,
            $directory,
            $filename,
            $manifest['checksum'],
            $size,
            $mtime
        );
    } else {
        $verified = dialupV03VerifyQuarantine(
            $ftp,
            $remote,
            $manifest['checksum'],
            $size
        );
    }

    if (!$verified) {
        return 'REVIEW_CONTENT_VERIFICATION_FAILED';
    }

    $decision = dialupV03RecoveryDecision([
        'queue_id' => $queueId,
        'filename' => $filename,
        'kind' => $kind,
        'source_enabled' => true,
        'delete_enabled' => true,
        'managed' => true,
        'config_unchanged' => true,
        'manifest_found' => true,
        'manifest_checksum' => $manifest['checksum'],
        'actual_checksum' => $manifest['checksum'],
        'manifest_row_count' =>
            (int)$manifest['row_count'],
        'size' => $size,
        'mtime' => $mtime,
        'now' => time(),
        'today' => $today,
        'original_path_exists' => $originalPresent
    ]);

    $expectedDecision = $kind === 'ORIGINAL'
        ? 'ELIGIBLE_ORIGINAL_VERIFICATION'
        : 'ELIGIBLE_QUARANTINE_VERIFICATION';

    if ($decision !== $expectedDecision) {
        return $decision;
    }

    // Check the activation gate and configuration again
    // immediately before the destructive phase.
    if (!dialupV03RecoveryWriteGate($explicitlyAllowed) ||
        !dialupV03QueueSnapshotValid(
            $db,
            $queueId,
            $expectedCiphertext,
            $expectedPeriod,
            true
        )) {
        return 'BLOCK_CONFIGURATION_CHANGED';
    }

    if ($kind === 'ORIGINAL') {
        // Reuse the existing verified rename/delete path.
        $result = dialupV03QuarantineDelete(
            $db,
            $ftp,
            $queueId,
            $directory,
            $filename,
            $manifest['checksum'],
            $size,
            $mtime,
            true
        );

        return $result === 'DELETED'
            ? 'RECOVERY_DELETED'
            : 'RECOVERY_' . $result;
    }

    // A quarantine file must never be deleted while
    // a file occupies the original filename.
    if (@ftp_size($ftp, $original) >= 0) {
        return 'REVIEW_ORIGINAL_PATH_OCCUPIED';
    }

    // Check quarantine identity and contents again.
    if (@ftp_size($ftp, $remote) !== $size ||
        @ftp_mdtm($ftp, $remote) !== $mtime ||
        !dialupV03VerifyQuarantine(
            $ftp,
            $remote,
            $manifest['checksum'],
            $size
        )) {
        return 'REVIEW_QUARANTINE_CHANGED';
    }

    if (!dialupV03RecoveryWriteGate($explicitlyAllowed) ||
        !dialupV03QueueSnapshotValid(
            $db,
            $queueId,
            $expectedCiphertext,
            $expectedPeriod,
            true
        )) {
        return 'BLOCK_CONFIGURATION_CHANGED';
    }

    if (@ftp_size($ftp, $original) >= 0 ||
        @ftp_size($ftp, $remote) !== $size ||
        @ftp_mdtm($ftp, $remote) !== $mtime) {
        return 'REVIEW_REMOTE_STATE_CHANGED';
    }

    // Delete only the verified quarantine filename.
    return @ftp_delete($ftp, $remote)
        ? 'RECOVERY_DELETED'
        : 'RECOVERY_DELETE_FAILED';

    } finally {
        // This also runs for early returns and exceptions.
        @flock($recoveryLock, LOCK_UN);
        @fclose($recoveryLock);
    }
}

// Standalone CLI execution performs safety tests only.
// It provides no command-line option to delete FTP files.
if (isset($_SERVER['SCRIPT_FILENAME']) &&
    realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if ($argc !== 2 || $argv[1] !== '--self-test') {
        fwrite(STDERR, "SELF_TEST_ONLY\n");
        exit(2);
    }

    if (dialupV03RecoveryWriteGate(false)) {
        throw new RuntimeException('EXPLICIT_DENY_FAILED');
    }

    echo "PASS: EXPLICIT_AUTHORIZATION_REQUIRED\n";

    if (file_exists('/etc/dialup/enable-importer-v02')) {
        if (dialupV03RecoveryWriteGate(true)) {
            throw new RuntimeException('V02_EXCLUSION_FAILED');
        }

        echo "PASS: V02_ACTIVE_BLOCKS_RECOVERY\n";
    }

    if (!file_exists('/etc/dialup/enable-importer-v03')) {
        if (dialupV03RecoveryWriteGate(true)) {
            throw new RuntimeException('V03_GATE_FAILED');
        }

        echo "PASS: V03_DISABLED_BLOCKS_RECOVERY\n";
    }

    echo "RECOVERY_EXECUTOR_SELF_TEST=PASS\n";
}
