<?php
// DIALUP_IMPORTER_V03_GUARDED_V01
// PHP 7.4.
// Production import requires explicit V03 gate,
// disabled V02 gate, and shared importer lock.
// FTP deletion is deliberately disabled.

if (
    PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--dry-run', '--import'], true)
) {
    fwrite(STDERR, "Usage: --dry-run|--import\n");
    exit(2);
}

$import = $argv[1] === '--import';

function dialupV03GateValid(): bool
{
    $path = '/etc/dialup/enable-importer-v03';

    if (!is_file($path)) {
        return false;
    }

    $permissions = fileperms($path);

    return fileowner($path) === 0
        && $permissions !== false
        && ($permissions & 0022) === 0
        && trim((string)file_get_contents($path)) === 'ENABLED';
}

function dialupV03ImportAllowed(): bool
{
    // Fail closed while V02 remains enabled.
    return dialupV03GateValid()
        && !file_exists('/etc/dialup/enable-importer-v02');
}

if ($import && !dialupV03ImportAllowed()) {
    fwrite(STDERR, "IMPORT_BLOCKED: V02_ACTIVE_OR_V03_DISABLED\n");
    exit(3);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';
require_once __DIR__ . '/ftp_csv_pipeline_v05.php';

$lock = @fopen(
    '/var/lib/asterisk/dialup-importer.lock',
    'c'
);

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "IMPORTER_BUSY\n");
    exit(3);
}

// Verify gates again after acquiring the shared lock.
if ($import && !dialupV03ImportAllowed()) {
    fwrite(STDERR, "IMPORT_BLOCKED_AFTER_LOCK\n");
    exit(3);
}

$stats = [
    'queues_due' => 0,
    'queues_checked' => 0,
    'files_ready' => 0,
    'files_imported' => 0,
    'files_deleted' => 0,
    'files_cleanup_failed' => 0,
    'files_duplicate' => 0,
    'files_waiting' => 0,
    'errors' => 0
];

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $db->exec('SET SESSION innodb_lock_wait_timeout = 3');

    $stmt = $db->query("
        SELECT
            s.queue_id,
            s.enabled,
            s.uri_ciphertext,
            s.update_period_seconds,
            s.delete_after_import,
            s.last_checked_at,
            TIMESTAMPDIFF(
                SECOND,
                s.last_checked_at,
                NOW()
            ) AS seconds_since_check
        FROM dialup_queue_sources s
        JOIN dialup_managed_queues mq
          ON mq.queue_id = s.queue_id
        JOIN dialup_group_settings gs
          ON gs.group_id = s.queue_id
        WHERE mq.is_managed = 1
        ORDER BY s.queue_id
    ");

    $sources = $stmt->fetchAll();

    $checked = $db->prepare("
        UPDATE dialup_queue_sources
        SET last_checked_at = NOW(),
            last_error_code = NULL
        WHERE queue_id = ?
          AND enabled = 1
          AND uri_ciphertext = ?
          AND update_period_seconds = ?
          AND delete_after_import = ?
    ");

    foreach ($sources as $source) {
        $queueId = (int)$source['queue_id'];
        $enabled = (int)$source['enabled'] === 1;
        $period = (int)$source['update_period_seconds'];
        $delete = (int)$source['delete_after_import'] === 1;

        $elapsed = $source['seconds_since_check'] === null
            ? null
            : (int)$source['seconds_since_check'];

        $due = $enabled
            && $period >= 60
            && $period <= 86400
            && ($elapsed === null || $elapsed >= $period);

        echo "QUEUE=$queueId";
        echo " ENABLED=" . ($enabled ? 'YES' : 'NO');
        echo " DUE=" . ($due ? 'YES' : 'NO');
        echo " PERIOD=$period\n";

        // Only enabled and due queues are processed in import mode.
        // Dry-run allows a preview of configured disabled queues.
        if ($import && !$due) {
            continue;
        }

        if ($import && !dialupV03ImportAllowed()) {
            fwrite(STDERR, "IMPORT_GATE_CHANGED\n");
            exit(3);
        }

        if ($due) {
            $stats['queues_due']++;
        }

        $conn = false;
        $queueSuccessful = true;

        try {
            if ($period < 60 || $period > 86400) {
                throw new RuntimeException('INVALID_UPDATE_PERIOD');
            }

            if (empty($source['uri_ciphertext'])) {
                if (!$import) {
                    echo "SKIP: SOURCE_NOT_CONFIGURED\n";
                    continue;
                }
                throw new RuntimeException('SOURCE_NOT_CONFIGURED');
            }

            $uri = dialupQueueSourceDecrypt(
                $source['uri_ciphertext'],
                $queueId,
                '/etc/dialup/queue_source.key'
            );

            $cfg = dialupQueueSourceParseUri($uri);
            unset($uri);

            if ((int)$cfg['folder_queue_id'] !== $queueId) {
                throw new RuntimeException('QUEUE_FOLDER_MISMATCH');
            }

            $folder = 'DU_GR_' . $queueId;
            $directory = $cfg['path'];

            $conn = @ftp_connect(
                $cfg['host'],
                (int)$cfg['port'],
                10
            );

            if (!$conn) {
                throw new RuntimeException('FTP_CONNECT_FAILED');
            }

            @ftp_set_option($conn, FTP_TIMEOUT_SEC, 10);

            if (!@ftp_login(
                $conn,
                $cfg['username'],
                $cfg['password']
            )) {
                throw new RuntimeException('FTP_LOGIN_FAILED');
            }

            unset($cfg['password']);

            if (!@ftp_pasv($conn, true)) {
                throw new RuntimeException('FTP_PASSIVE_FAILED');
            }

            $files = @ftp_nlist($conn, $directory);

            if ($files === false) {
                throw new RuntimeException('FTP_LIST_FAILED');
            }

            sort($files, SORT_STRING);

            echo "FTP_LIST=PASS\n";

            foreach ($files as $entry) {
                $filename = basename(
                    rtrim((string)$entry, '/')
                );

                if (!dialupFtpEligibleFile(
                    $folder,
                    $filename,
                    $queueId,
                    true,
                    dialupFtpToday()
                )) {
                    continue;
                }

                // In import mode, verify the downloaded CSV
                // and its checksum even for previously
                // imported filenames. The transaction module
                // determines whether it is a duplicate.

                try {
                    if ($import && !dialupV03ImportAllowed()) {
                        throw new RuntimeException(
                            'IMPORT_GATE_CHANGED'
                        );
                    }

                    $result = dialupV03ProcessFtpCsvV05(
                        $db,
                        $conn,
                        $queueId,
                        $directory,
                        $filename,
                        $import,
                        $delete,
                        (string)$source['uri_ciphertext'],
                        $period
                    );

                    // Stop this queue if its configuration
                    // changed during file processing.
                    // Do not update last_checked_at.
                    if ($result === 'SOURCE_CONFIGURATION_CHANGED') {
                        $queueSuccessful = false;
                        $stats['errors']++;

                        echo "QUEUE_CONFIG_CHANGED_STOP\n";

                        // Exit this queue's file loop.
                        break;
                    }

                    if ($result ===
                        'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED') {

                        $queueSuccessful = false;
                        $stats['files_imported']++;
                        $stats['files_cleanup_failed']++;
                        $stats['errors']++;

                        echo "QUEUE_CONFIG_CHANGED_AFTER_COMMIT\n";

                        // No further files in this queue.
                        break;
                    }

                    switch ($result) {
                        case 'READY_FOR_IMPORT':
                            $stats['files_ready']++;
                            break;

                        case 'IMPORTED':
                            $stats['files_imported']++;
                            break;

                        case 'IMPORTED_AND_DELETED':
                            $stats['files_imported']++;
                            $stats['files_deleted']++;
                            break;

                        case 'ALREADY_IMPORTED':
                            $stats['files_duplicate']++;
                            break;

                        case 'FILE_NOT_READY':
                            $stats['files_waiting']++;
                            break;

                        default:
                            if (strpos(
                                $result,
                                'IMPORTED_CLEANUP_'
                            ) === 0) {
                                $stats['files_imported']++;
                                $stats['files_cleanup_failed']++;
                                $stats['errors']++;
                                $queueSuccessful = false;

                                echo "FILE_STATUS=IMPORTED_CLEANUP_FAILED\n";
                                break;
                            }

                            $queueSuccessful = false;
                            $stats['errors']++;
                            echo "FILE_STATUS=UNEXPECTED\n";
                            continue 2;
                    }

                    echo "FILE_STATUS=$result\n";

                } catch (Throwable $e) {
                    $queueSuccessful = false;
                    $stats['errors']++;

                    if ($e instanceof RuntimeException &&
                        $e->getMessage() ===
                            'QUEUE_CONFIGURATION_CHANGED') {

                        echo "QUEUE_CONFIG_CHANGED_DURING_TRANSACTION\n";

                        // Stop processing this queue.
                        // Previously committed jobs remain intact.
                        break;
                    }

                    // Do not expose credentials or CSV contents.
                    echo "FILE_PROCESSING_ERROR\n";
                }
            }

            // Update the schedule only after a successful
            // FTP listing and file-processing pass.
            // A file that is still uploading is not
            // considered a processing error.

            if ($queueSuccessful) {
                if ($import) {
                    if (!dialupV03ImportAllowed()) {
                        throw new RuntimeException(
                            'IMPORT_GATE_CHANGED'
                        );
                    }

                    if (!dialupV03QueueSnapshotValid(
                        $db,
                        $queueId,
                        (string)$source['uri_ciphertext'],
                        $period,
                        $delete
                    )) {
                        throw new RuntimeException(
                            'SOURCE_CONFIGURATION_CHANGED'
                        );
                    }

                    $checked->execute([
                        $queueId,
                        $source['uri_ciphertext'],
                        $period,
                        $delete ? 1 : 0
                    ]);

                    if ($checked->rowCount() !== 1) {
                        throw new RuntimeException(
                            'SCHEDULE_UPDATE_NOT_APPLIED'
                        );
                    }
                }

                $stats['queues_checked']++;
                echo "QUEUE_CHECK=SUCCESS\n";
            } else {
                echo "QUEUE_CHECK=PARTIAL_FAILURE\n";
            }

        } catch (Throwable $e) {
            $stats['errors']++;
            echo "QUEUE_CHECK=FAILED\n";

        } finally {
            if ($conn !== false) {
                @ftp_close($conn);
            }
        }
    }

} catch (Throwable $e) {
    fwrite(STDERR, "IMPORTER_INTERNAL_ERROR\n");
    exit(1);
}

echo "\n=== V03 SUMMARY ===\n";

foreach ($stats as $key => $value) {
    echo strtoupper($key) . '=' . $value . "\n";
}

echo "MODE=" . ($import ? 'IMPORT' : 'DRY_RUN') . "\n";
echo "FTP_DELETE_SUPPORTED=CONFIGURABLE\n";
echo "CSV_DOWNLOADED=" . ($import ? 'WHEN_ELIGIBLE' : 'NO') . "\n";
echo "DATABASE_WRITES=" . ($import ? 'WHEN_ELIGIBLE' : 'NONE') . "\n";

exit($stats['errors'] === 0 ? 0 : 1);
