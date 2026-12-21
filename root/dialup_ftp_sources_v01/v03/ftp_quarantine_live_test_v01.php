<?php
// DIALUP_FTP_QUARANTINE_LIVE_TEST_V01
// Operates only on unique, self-created .tmp files.
// Never touches production CSV files or database rows.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';

$conn = false;
$tmp = false;
$original = null;
$quarantine = null;
$uploaded = false;
$renamed = false;
$cleaned = false;

function testAssert($condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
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

    $stmt = $db->prepare("
        SELECT s.uri_ciphertext
        FROM dialup_queue_sources s
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = s.queue_id
        WHERE s.queue_id = 115
          AND mq.is_managed = 1
    ");

    $stmt->execute();
    $ciphertext = $stmt->fetchColumn();

    testAssert(
        is_string($ciphertext) && $ciphertext !== '',
        'QUEUE_115_SOURCE_FOUND'
    );

    $uri = dialupQueueSourceDecrypt(
        $ciphertext,
        115,
        '/etc/dialup/queue_source.key'
    );

    $cfg = dialupQueueSourceParseUri($uri);
    unset($uri);

    testAssert(
        (int)$cfg['folder_queue_id'] === 115 &&
        basename(rtrim($cfg['path'], '/')) === 'DU_GR_115',
        'QUEUE_FOLDER_VALID'
    );

    $conn = @ftp_connect(
        $cfg['host'],
        (int)$cfg['port'],
        10
    );

    testAssert($conn !== false, 'FTP_CONNECTED');

    @ftp_set_option($conn, FTP_TIMEOUT_SEC, 15);

    testAssert(
        @ftp_login(
            $conn,
            $cfg['username'],
            $cfg['password']
        ),
        'FTP_AUTHENTICATED'
    );

    unset($cfg['password']);

    testAssert(@ftp_pasv($conn, true), 'FTP_PASSIVE_MODE');

    $folder = rtrim($cfg['path'], '/');

    // Random names cannot match the production CSV selector.
    $token = bin2hex(random_bytes(16));
    $name = '.dialup-v03-test-' . $token . '.tmp';
    $renamedName = $name . '.quarantine';

    $original = $folder . '/' . $name;
    $quarantine = $folder . '/' . $renamedName;

    testAssert(
        @ftp_size($conn, $original) < 0 &&
        @ftp_size($conn, $quarantine) < 0,
        'UNIQUE_TEST_PATHS_AVAILABLE'
    );

    $tmp = tempnam(sys_get_temp_dir(), 'du_ftp_test_');

    testAssert($tmp !== false, 'LOCAL_TEMP_CREATED');

    $content = "DIALUP_V03_QUARANTINE_TEST\n" .
        $token . "\n";

    testAssert(
        file_put_contents($tmp, $content) === strlen($content),
        'LOCAL_TEST_DATA_READY'
    );

    $checksum = hash_file('sha256', $tmp);

    echo "=== FTP WRITE TEST ===\n";

    testAssert(
        @ftp_put(
            $conn,
            $original,
            $tmp,
            FTP_BINARY
        ),
        'TEST_FILE_UPLOADED'
    );
    $uploaded = true;

    testAssert(
        @ftp_size($conn, $original) === strlen($content),
        'UPLOAD_SIZE_VERIFIED'
    );

    testAssert(
        @ftp_rename($conn, $original, $quarantine),
        'QUARANTINE_RENAME_SUPPORTED'
    );
    $renamed = true;

    testAssert(
        @ftp_size($conn, $original) < 0,
        'ORIGINAL_TEST_PATH_ABSENT'
    );

    testAssert(
        @ftp_size($conn, $quarantine) === strlen($content),
        'QUARANTINE_FILE_PRESENT'
    );

    $download = tempnam(sys_get_temp_dir(), 'du_ftp_verify_');
    testAssert($download !== false, 'VERIFY_TEMP_CREATED');

    try {
        testAssert(
            @ftp_get(
                $conn,
                $download,
                $quarantine,
                FTP_BINARY
            ),
            'QUARANTINE_DOWNLOAD'
        );

        testAssert(
            hash_equals(
                $checksum,
                hash_file('sha256', $download)
            ),
            'SHA256_MATCH_AFTER_RENAME'
        );
    } finally {
        @unlink($download);
    }

    echo "=== TEST FILE CLEANUP ===\n";

    testAssert(
        @ftp_delete($conn, $quarantine),
        'TEST_QUARANTINE_DELETED'
    );
    $cleaned = true;

    testAssert(
        @ftp_size($conn, $quarantine) < 0,
        'TEST_QUARANTINE_ABSENT'
    );

    echo "=== FINAL TEST RESULT ===\n";
    echo "FTP_UPLOAD: PASS\n";
    echo "FTP_RENAME: PASS\n";
    echo "FTP_DOWNLOAD: PASS\n";
    echo "SHA256_VERIFY: PASS\n";
    echo "FTP_DELETE: PASS\n";
    echo "TEST_FILES_REMAINING: NO\n";
    echo "PRODUCTION_CSV_MODIFIED: NO\n";
    echo "DATABASE_WRITES: NONE\n";
    echo "RESULT: PASS\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        "TEST_FAILED: " . $e->getMessage() . "\n"
    );
    exit(1);

} finally {
    if ($conn !== false) {
        // Cleanup only our uniquely named test files.
        // Never touch any *.csv files.
        if (!$cleaned) {
            $cleanupOk = true;

            if ($renamed && $quarantine !== null) {
                $size = @ftp_size($conn, $quarantine);

                if ($size >= 0) {
                    $cleanupOk =
                        (@ftp_delete($conn, $quarantine))
                        && $cleanupOk;
                }
            }

            if ($uploaded && $original !== null) {
                $size = @ftp_size($conn, $original);

                if ($size >= 0) {
                    $cleanupOk =
                        (@ftp_delete($conn, $original))
                        && $cleanupOk;
                }
            }

            if (!$cleanupOk) {
                fwrite(
                    STDERR,
                    "WARNING: TEST_FILE_CLEANUP_FAILED\n"
                );
                fwrite(
                    STDERR,
                    "MANUAL_CHECK_FOLDER: DU_GR_115\n"
                );
                fwrite(
                    STDERR,
                    "TEST_FILENAME_TOKEN: " . $token . "\n"
                );
            }
        }

        @ftp_close($conn);
    }

    if ($tmp !== false) {
        @unlink($tmp);
    }
}
