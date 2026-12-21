<?php
// DIAL UP RECOVERY EXECUTOR V02 BUILDER
// PHP 7.4 compatible.

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replace1121(
    string &$code,
    string $old,
    string $new
): void {
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'STRUCTURE_MISMATCH_COUNT_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

replace1121(
    $code,
    '// DIALUP_FTP_RECOVERY_EXECUTOR_V01',
    '// DIALUP_FTP_RECOVERY_EXECUTOR_V02'
);

$helper = <<<'PHP_HELPER'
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

PHP_HELPER;

replace1121(
    $code,
    'function dialupV03RecoveryExecute(',
    $helper . 'function dialupV03RecoveryExecute('
);

$startOld = <<<'PHP_OLD'
    if (!dialupV03RecoveryWriteGate($explicitlyAllowed)) {
        return 'RECOVERY_DISABLED';
    }

    if ($queueId < 1 || $queueId > 999999999 ||
PHP_OLD;

$startNew = <<<'PHP_NEW'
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
PHP_NEW;

replace1121($code, $startOld, $startNew);

$endOld = <<<'PHP_END_OLD'
    return @ftp_delete($ftp, $remote)
        ? 'RECOVERY_DELETED'
        : 'RECOVERY_DELETE_FAILED';
}

// Standalone CLI execution
PHP_END_OLD;

$endNew = <<<'PHP_END_NEW'
    return @ftp_delete($ftp, $remote)
        ? 'RECOVERY_DELETED'
        : 'RECOVERY_DELETE_FAILED';

    } finally {
        // This also runs for early returns and exceptions.
        @flock($recoveryLock, LOCK_UN);
        @fclose($recoveryLock);
    }
}

// Standalone CLI execution
PHP_END_NEW;

replace1121($code, $endOld, $endNew);

if (substr_count(
    $code,
    'dialupV03RecoveryAcquireLock()'
) !== 2) {
    throw new RuntimeException('LOCK_CALL_COUNT_INVALID');
}

if (substr_count(
    $code,
    'RECOVERY_BUSY'
) !== 1) {
    throw new RuntimeException('BUSY_RESULT_COUNT_INVALID');
}

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: SHARED_LOCK_ACQUISITION_ADDED\n";
echo "PASS: LOCK_RELEASE_IN_FINALLY\n";
echo "PASS: ACTIVATION_RECHECK_AFTER_LOCK\n";
