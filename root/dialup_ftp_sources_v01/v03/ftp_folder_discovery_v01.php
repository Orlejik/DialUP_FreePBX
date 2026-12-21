<?php
// DIALUP_FTP_FOLDER_DISCOVERY_V01
// Read-only FTP listing. No download or deletion.
// PHP 7.4 compatible.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';
require_once '/opt/dialup/ftp_file_selector_v01.php';

$conn = false;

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

    $stmt = $db->prepare("
        SELECT s.queue_id,
               s.uri_ciphertext,
               s.enabled,
               s.update_period_seconds,
               s.delete_after_import
        FROM dialup_queue_sources s
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = s.queue_id
        INNER JOIN dialup_group_settings gs
            ON gs.group_id = s.queue_id
        WHERE s.queue_id = ?
          AND mq.is_managed = 1
    ");

    $stmt->execute([115]);
    $source = $stmt->fetch();

    if (!$source) {
        throw new RuntimeException('SOURCE_NOT_CONFIGURED');
    }

    $queueId = (int)$source['queue_id'];

    $uri = dialupQueueSourceDecrypt(
        $source['uri_ciphertext'],
        $queueId,
        '/etc/dialup/queue_source.key'
    );

    $parsed = dialupQueueSourceParseUri($uri);
    unset($uri);

    if ($parsed['folder_queue_id'] !== $queueId) {
        throw new RuntimeException('FOLDER_QUEUE_MISMATCH');
    }

    $folder = basename(rtrim($parsed['path'], '/'));
    $today = dialupFtpToday();

    echo "QUEUE: $queueId\n";
    echo "FOLDER: $folder\n";
    echo "TODAY: $today\n";
    echo "IMPORT_MODE: READ_ONLY\n";

    echo
        "FTP_CONNECTION: STARTING\n";

    $conn = @ftp_connect(
        $parsed['host'],
        (int)$parsed['port'],
        10
    );

    if (!$conn) {
        throw new RuntimeException('FTP_CONNECTION_FAILED');
    }

    @ftp_set_option($conn, FTP_TIMEOUT_SEC, 10);

    if (!@ftp_login(
        $conn,
        $parsed['username'],
        $parsed['password']
    )) {
        throw new RuntimeException('FTP_LOGIN_FAILED');
    }

    unset($parsed['password']);

    echo "FTP_LOGIN: PASS\n";

    if (!@ftp_pasv($conn, true)) {
        throw new RuntimeException('FTP_PASSIVE_MODE_FAILED');
    }

    $directory = $parsed['path'];

    $files = @ftp_nlist($conn, $directory);

    if ($files === false) {
        throw new RuntimeException('FTP_FOLDER_LIST_FAILED');
    }

    echo "FTP_FOLDER_LIST: PASS\n";

    $total = 0;
    $eligible = 0;
    $otherDates = 0;
    $ignored = 0;
    $todayFiles = [];

    foreach ($files as $entry) {
        $name = basename(rtrim((string)$entry, '/'));

        if ($name === '' || $name === '.' || $name === '..') {
            continue;
        }

        $total++;

        if (dialupFtpEligibleFile(
            $folder,
            $name,
            $queueId,
            true,
            $today
        )) {
            $eligible++;
            $todayFiles[] = $name;
        } elseif (preg_match(
            '/^[0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv$/D',
            $name
        )) {
            $otherDates++;
        } else {
            $ignored++;
        }
    }

    sort($todayFiles, SORT_STRING);

    echo
        "=== FILE DISCOVERY RESULTS ===\n";

    echo "TOTAL_ENTRIES: $total\n";
    echo "TODAY_CSV_FILES: $eligible\n";
    echo "OTHER_DATE_CSV_FILES: $otherDates\n";
    echo "IGNORED_ENTRIES: $ignored\n";

    foreach ($todayFiles as $i => $name) {
        // Do not print unique identifiers in full.
        echo "TODAY_FILE_" . ($i + 1) .
             ": " . $today . "_[ID].csv\n";
    }

    echo
        "=== IMPORT SAFETY ===\n";

    echo "SOURCE_ENABLED: " .
        ((int)$source['enabled'] === 1 ? 'YES' : 'NO') .
        "\n";

    echo "UPDATE_PERIOD_SECONDS: " .
        (int)$source['update_period_seconds'] .
        "\n";

    echo "DELETE_AFTER_IMPORT: " .
        ((int)$source['delete_after_import'] === 1
            ? 'YES' : 'NO') .
        "\n";

    echo "CSV_DOWNLOADED: NO\n";
    echo "JOBS_CREATED: NO\n";
    echo "FILES_DELETED: NO\n";
    echo "DATABASE_WRITES: NONE\n";

    echo "PASS: FTP FOLDER DISCOVERY\n";

} catch (Throwable $e) {
    // Do not expose URI, credentials, or server error details.
    fwrite(
        STDERR,
        "FAIL: " .
        ($e instanceof RuntimeException
            ? $e->getMessage()
            : 'DISCOVERY_INTERNAL_ERROR') .
        "\n"
    );
    exit(1);

} finally {
    if ($conn !== false) {
        @ftp_close($conn);
    }
}
