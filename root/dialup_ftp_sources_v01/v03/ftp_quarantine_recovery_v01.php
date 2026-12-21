<?php
// DIALUP_FTP_QUARANTINE_RECOVERY_V01
// PHP 7.4. Strictly read-only.
// Never restores, renames, or deletes remote files.

if (PHP_SAPI !== 'cli' || $argc !== 2 ||
    $argv[1] !== '--scan') {
    fwrite(STDERR, "Usage: --scan\n");
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';

function quarantineOriginal(string $name): ?string
{
    if (!preg_match(
        '/^\.([0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv)' .
        '\.dialup-delete-[a-f0-9]{32}$/D',
        $name,
        $matches
    )) {
        return null;
    }

    return $matches[1];
}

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
        SELECT s.queue_id, s.uri_ciphertext
        FROM dialup_queue_sources s
        JOIN dialup_managed_queues mq
          ON mq.queue_id = s.queue_id
        JOIN dialup_group_settings gs
          ON gs.group_id = s.queue_id
        WHERE mq.is_managed = 1
          AND s.uri_ciphertext IS NOT NULL
        ORDER BY s.queue_id
    ");

    $manifest = $db->prepare("
        SELECT checksum, row_count
        FROM dialup_import_files_v02
        WHERE source_file = ?
          AND group_id = ?
        LIMIT 1
    ");

    $stats = [
        'queues_scanned' => 0,
        'quarantine_files' => 0,
        'manifest_found' => 0,
        'manifest_missing' => 0,
        'errors' => 0
    ];

    foreach ($stmt->fetchAll() as $source) {
        $queueId = (int)$source['queue_id'];
        $conn = false;

        echo "QUEUE=$queueId\n";

        try {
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

            $directory = $cfg['path'];

            $conn = @ftp_connect(
                $cfg['host'],
                (int)$cfg['port'],
                10
            );

            if (!$conn) {
                throw new RuntimeException('CONNECT_FAILED');
            }

            @ftp_set_option($conn, FTP_TIMEOUT_SEC, 10);

            if (!@ftp_login(
                $conn,
                $cfg['username'],
                $cfg['password']
            )) {
                throw new RuntimeException('LOGIN_FAILED');
            }

            unset($cfg['password']);

            if (!@ftp_pasv($conn, true)) {
                throw new RuntimeException('PASSIVE_FAILED');
            }

            $entries = @ftp_nlist($conn, $directory);

            if ($entries === false) {
                throw new RuntimeException('LIST_FAILED');
            }

            $stats['queues_scanned']++;
            $queueFiles = 0;

            foreach ($entries as $entry) {
                $name = basename(rtrim((string)$entry, '/'));
                $original = quarantineOriginal($name);

                if ($original === null) {
                    continue;
                }

                $queueFiles++;
                $stats['quarantine_files']++;

                $sourceKey = 'DU_GR_' . $queueId .
                    '/' . $original;

                $manifest->execute([$sourceKey, $queueId]);
                $record = $manifest->fetch();

                if ($record) {
                    $stats['manifest_found']++;
                    echo "QUARANTINE_STATUS=MANIFEST_FOUND_REVIEW_REQUIRED\n";
                } else {
                    $stats['manifest_missing']++;
                    echo "QUARANTINE_STATUS=MANIFEST_MISSING_REVIEW_REQUIRED\n";
                }
            }

            echo "QUARANTINE_COUNT=$queueFiles\n";
            echo "FTP_SCAN=PASS\n";

        } catch (Throwable $e) {
            $stats['errors']++;
            echo "FTP_SCAN=FAILED\n";

        } finally {
            if ($conn !== false) {
                @ftp_close($conn);
            }
        }
    }

    echo "\n=== RECOVERY SUMMARY ===\n";

    foreach ($stats as $key => $value) {
        echo strtoupper($key) . '=' . $value . "\n";
    }

    echo "FTP_RENAME_EXECUTED=NO\n";
    echo "FTP_DELETE_EXECUTED=NO\n";
    echo "DATABASE_WRITES=NONE\n";
    echo "AUTOMATIC_RECOVERY=DISABLED\n";

    exit($stats['errors'] === 0 ? 0 : 1);

} catch (Throwable $e) {
    fwrite(STDERR, "RECOVERY_SCANNER_ERROR\n");
    exit(1);
}
