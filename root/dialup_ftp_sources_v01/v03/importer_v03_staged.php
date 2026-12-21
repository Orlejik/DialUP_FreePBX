<?php
// DIALUP_IMPORTER_V03_CORE_STAGED
// PHP 7.4 compatible.
// Import mode intentionally blocked pending validation.
// No cron installation or automatic activation.

if (
    PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array(
        $argv[1],
        ['--dry-run', '--import'],
        true
    )
) {
    fwrite(
        STDERR,
        "Usage: --dry-run|--import\n"
    );
    exit(2);
}

$mode = $argv[1];

if ($mode === '--import') {
    fwrite(
        STDERR,
        "IMPORT BLOCKED: V03 requires production approval\n"
    );
    exit(3);
}

require_once '/etc/freepbx.conf';

require_once
    '/opt/dialup/queue_source_crypto_v03.php';

require_once
    __DIR__ . '/ftp_file_selector_v01.php';

require_once
    __DIR__ . '/csv_parser_v02_reused.php';

// Share the existing V02 importer lock.
$lockPath = '/var/lib/asterisk/dialup-importer.lock';

$lock = @fopen($lockPath, 'c');

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "IMPORTER_BUSY\n");
    exit(3);
}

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

$today = dialupFtpToday();

$stmt = $db->query("
    SELECT
        s.queue_id,
        s.enabled,
        s.uri_ciphertext,
        s.update_period_seconds,
        s.delete_after_import,
        s.last_checked_at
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
    'eligible' => 0,
    'stable' => 0,
    'already_imported' => 0,
    'new_files' => 0,
    'waiting' => 0,
    'errors' => 0
];

foreach ($sources as $source) {

    $queueId = (int)$source['queue_id'];
    $conn = false;

    $stats['queues']++;

    try {
        $uri = dialupQueueSourceDecrypt(
            $source['uri_ciphertext'],
            $queueId,
            '/etc/dialup/queue_source.key'
        );

        $cfg = dialupQueueSourceParseUri($uri);
        unset($uri);

        if ((int)$cfg['folder_queue_id'] !== $queueId) {
            throw new RuntimeException(
                'QUEUE_FOLDER_MISMATCH'
            );
        }

        $folder = 'DU_GR_' . $queueId;
        $directory = $cfg['path'];

        echo "QUEUE=$queueId\n";
        echo "FOLDER=$folder\n";
        echo "DATE=$today\n";

        echo "SOURCE_ENABLED=" .
            ((int)$source['enabled'] === 1
                ? 'YES' : 'NO') . "\n";

        $conn = @ftp_connect(
            $cfg['host'],
            (int)$cfg['port'],
            10
        );

        if (!$conn) {
            throw new RuntimeException(
                'FTP_CONNECTION_FAILED'
            );
        }

        @ftp_set_option(
            $conn,
            FTP_TIMEOUT_SEC,
            10
        );

        if (!@ftp_login(
            $conn,
            $cfg['username'],
            $cfg['password']
        )) {
            throw new RuntimeException(
                'FTP_LOGIN_FAILED'
            );
        }

        unset($cfg['password']);

        if (!@ftp_pasv($conn, true)) {
            throw new RuntimeException(
                'FTP_PASSIVE_MODE_FAILED'
            );
        }

        $files = @ftp_nlist(
            $conn,
            $directory
        );

        if ($files === false) {
            throw new RuntimeException(
                'FTP_LIST_FAILED'
            );
        }

        sort($files, SORT_STRING);

        foreach ($files as $entry) {

            $name = basename(
                rtrim((string)$entry, '/')
            );

            if (!dialupFtpEligibleFile(
                $folder,
                $name,
                $queueId,
                true,
                $today
            )) {
                continue;
            }

            $stats['eligible']++;

            $sourceKey = $folder . '/' . $name;

            if (strlen($sourceKey) > 176) {
                throw new RuntimeException(
                    'SOURCE_KEY_TOO_LONG'
                );
            }

            $remote = rtrim(
                $directory,
                '/'
            ) . '/' . $name;

            $size = @ftp_size(
                $conn,
                $remote
            );

            $mtime = @ftp_mdtm(
                $conn,
                $remote
            );

            if (
                $size < 1 ||
                $size > 52428800 ||
                $mtime <= 0 ||
                time() - $mtime < 120
            ) {
                $stats['waiting']++;

                echo "FILE_WAITING\n";
                continue;
            }

            $stats['stable']++;

            // Check existing import history.
            // No database writes in this version.
            $manifest = $db->prepare("
                SELECT checksum, row_count
                FROM dialup_import_files_v02
                WHERE source_file = ?
            ");

            $manifest->execute([$sourceKey]);

            $existing = $manifest->fetch();

            if ($existing) {
                $stats['already_imported']++;

                echo "ALREADY_IMPORTED\n";
                continue;
            }

            $stats['new_files']++;

            echo "NEW_FILE_DETECTED\n";

            // The transactional importer will reuse
            // dialupV02CsvRows() from the existing parser.
            // CSV download and DB writes are not enabled
            // in this staging version.
        }

    } catch (Throwable $e) {

        $stats['errors']++;

        // Do not expose FTP credentials or full URI.
        echo "QUEUE_PROCESSING_ERROR=$queueId\n";

    } finally {

        if ($conn !== false) {
            @ftp_close($conn);
        }
    }
}

echo "\n=== IMPORTER V03 SUMMARY ===\n";

foreach ($stats as $name => $value) {
    echo strtoupper($name) .
        "=" . $value . "\n";
}

echo "MODE=DRY_RUN\n";
echo "CSV_DOWNLOADED=NO\n";
echo "DATABASE_WRITES=NONE\n";
echo "FILES_DELETED=NO\n";
echo "IMPORT_ACTIVATED=NO\n";

exit($stats['errors'] === 0 ? 0 : 1);
