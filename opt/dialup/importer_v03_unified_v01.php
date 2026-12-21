<?php
// DIALUP_IMPORTER_V03_UNIFIED_V01
// PHP 7.4.
// Read-only integration and scheduling preview.
// Import mode intentionally blocked.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--dry-run', '--import'], true)) {
    fwrite(STDERR, "Usage: --dry-run|--import\n");
    exit(2);
}

if ($argv[1] === '--import') {
    fwrite(STDERR, "IMPORT_BLOCKED_V03_STAGING\n");
    exit(3);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';
require_once __DIR__ . '/ftp_csv_pipeline_v01.php';

$lock = @fopen(
    '/var/lib/asterisk/dialup-importer.lock',
    'c'
);

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "IMPORTER_BUSY\n");
    exit(3);
}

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
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = s.queue_id
        INNER JOIN dialup_group_settings gs
            ON gs.group_id = s.queue_id
        WHERE mq.is_managed = 1
        ORDER BY s.queue_id
    ");

    $sources = $stmt->fetchAll();

    $stats = [
        'queues' => 0,
        'due_queues' => 0,
        'today_files' => 0,
        'ready_files' => 0,
        'already_imported' => 0,
        'waiting_files' => 0,
        'errors' => 0
    ];

    foreach ($sources as $source) {
        $stats['queues']++;

        $queueId = (int)$source['queue_id'];
        $enabled = (int)$source['enabled'] === 1;
        $period = (int)$source['update_period_seconds'];
        $delete = (int)$source['delete_after_import'] === 1;

        $elapsed = $source['seconds_since_check'] === null
            ? null
            : (int)$source['seconds_since_check'];

        $due = $enabled &&
            $period > 0 &&
            ($elapsed === null || $elapsed >= $period);

        if ($due) {
            $stats['due_queues']++;
        }

        echo "\nQUEUE=$queueId\n";
        echo "ENABLED=" . ($enabled ? 'YES' : 'NO') . "\n";
        echo "UPDATE_PERIOD_SECONDS=$period\n";
        echo "SECONDS_SINCE_LAST_CHECK=" .
            ($elapsed === null ? 'NEVER' : $elapsed) . "\n";
        echo "SCHEDULE_DUE=" . ($due ? 'YES' : 'NO') . "\n";
        echo "DELETE_AFTER_IMPORT=" .
            ($delete ? 'YES' : 'NO') . "\n";

        // Dry run deliberately previews even disabled queues.
        // This never changes enabled or last_checked_at.

        $conn = false;

        try {
            if ($period < 60 || $period > 86400) {
                throw new RuntimeException('INVALID_INTERVAL');
            }

            if (empty($source['uri_ciphertext'])) {
                echo "SKIP: SOURCE_NOT_CONFIGURED\n";
                continue;
            }

            $uri = dialupQueueSourceDecrypt(
                $source['uri_ciphertext'],
                $queueId,
                '/etc/dialup/queue_source.key'
            );

            $cfg = dialupQueueSourceParseUri($uri);
            unset($uri);

            if ((int)$cfg['folder_queue_id'] !== $queueId) {
                throw new RuntimeException('FOLDER_MISMATCH');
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

                $stats['today_files']++;

                $sourceKey = $folder . '/' . $filename;

                // Check manifest without changing anything.
                $check = $db->prepare("
                    SELECT 1
                    FROM dialup_import_files_v02
                    WHERE source_file = ?
                    LIMIT 1
                ");

                $check->execute([$sourceKey]);

                if ($check->fetchColumn()) {
                    $stats['already_imported']++;
                    echo "FILE=ALREADY_IMPORTED\n";
                    continue;
                }

                // Uses the actual FTP CSV pipeline.
                // commitAllowed=false guarantees no download
                // and no database transaction.

                $result = dialupV03ProcessFtpCsv(
                    $db,
                    $conn,
                    $queueId,
                    $directory,
                    $filename,
                    false,
                    $delete
                );

                if ($result === 'READY_FOR_IMPORT') {
                    $stats['ready_files']++;
                } elseif ($result === 'FILE_NOT_READY') {
                    $stats['waiting_files']++;
                } else {
                    $stats['errors']++;
                }

                echo "FILE_STATUS=$result\n";
            }

        } catch (Throwable $e) {
            $stats['errors']++;

            // Never print decrypted URI or credentials.
            echo "QUEUE_ERROR=$queueId\n";

        } finally {
            if ($conn !== false) {
                @ftp_close($conn);
            }
        }
    }

    echo "\n=== UNIFIED V03 SUMMARY ===\n";

    foreach ($stats as $key => $value) {
        echo strtoupper($key) . '=' . $value . "\n";
    }

    echo "MODE=DRY_RUN\n";
    echo "DATABASE_WRITES=NONE\n";
    echo "CSV_DOWNLOADED=NO\n";
    echo "FTP_FILES_DELETED=NO\n";
    echo "IMPORT_MODE=BLOCKED\n";

    exit($stats['errors'] === 0 ? 0 : 1);

} catch (Throwable $e) {
    fwrite(STDERR, "UNIFIED_IMPORTER_ERROR\n");
    exit(1);
}
