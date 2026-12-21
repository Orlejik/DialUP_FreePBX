<?php
// DIALUP_FTP_SOURCE_LOADER_V01
// CLI read-only test. Never print credentials.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';
require_once __DIR__ . '/ftp_file_selector_v01.php';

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
        SELECT
            s.queue_id,
            s.enabled,
            s.uri_ciphertext,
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
        throw new RuntimeException(
            'QUEUE_115_SOURCE_NOT_FOUND'
        );
    }

    $queueId = (int)$source['queue_id'];

    $uri = dialupQueueSourceDecrypt(
        $source['uri_ciphertext'],
        $queueId,
        '/etc/dialup/queue_source.key'
    );

    $parsed = dialupQueueSourceParseUri($uri);

    if ($parsed['folder_queue_id'] !== $queueId) {
        throw new RuntimeException(
            'QUEUE_FOLDER_MISMATCH'
        );
    }

    $folder = basename(rtrim($parsed['path'], '/'));
    $today = dialupFtpToday();

    $sample = $today . '_1234567890123456.csv';

    $eligible = dialupFtpEligibleFile(
        $folder,
        $sample,
        $queueId,
        true,
        $today
    );

    if (!$eligible) {
        throw new RuntimeException(
            'TODAY_FILE_SELECTION_FAILED'
        );
    }

    echo "QUEUE_ID: " . $queueId . PHP_EOL;
    echo "SOURCE_CONFIGURED: YES\n";
    echo "DECRYPTION: PASS\n";
    echo "FOLDER: " . $folder . PHP_EOL;
    echo "QUEUE_FOLDER_MATCH: PASS\n";
    echo "TODAY: " . $today . PHP_EOL;
    echo "TODAY_FILE_FILTER: PASS\n";
    echo "UPDATE_PERIOD: " .
        (int)$source['update_period_seconds'] .
        " seconds\n";
    echo "DELETE_AFTER_IMPORT: " .
        ((int)$source['delete_after_import'] === 1
            ? 'YES' : 'NO') . PHP_EOL;
    echo "SOURCE_ENABLED: " .
        ((int)$source['enabled'] === 1
            ? 'YES' : 'NO') . PHP_EOL;

    unset($uri, $parsed);

    echo "PASS: ENCRYPTED SOURCE LOADER\n";

} catch (Throwable $e) {
    // Never print exception details that could contain secrets.
    fwrite(STDERR,
        "FAIL: SOURCE LOADER VALIDATION\n"
    );
    exit(1);
}
