<?php
// DIALUP QUEUE CONFIGURATION GUARD ISOLATED TEST
// PHP 7.4. Uses only session-local temporary tables.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ftp_queue_config_guard_v01.php';

function verifyGuard(
    bool $actual,
    bool $expected,
    string $label
): void {
    if ($actual !== $expected) {
        throw new RuntimeException('FAILED_' . $label);
    }

    echo "PASS: " . $label . "\n";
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

    $db->exec("
        CREATE TEMPORARY TABLE dialup_managed_queues (
            queue_id INT PRIMARY KEY,
            is_managed TINYINT NOT NULL
        ) ENGINE=InnoDB
    ");

    $db->exec("
        CREATE TEMPORARY TABLE dialup_group_settings (
            group_id INT PRIMARY KEY
        ) ENGINE=InnoDB
    ");

    $db->exec("
        CREATE TEMPORARY TABLE dialup_queue_sources (
            queue_id INT PRIMARY KEY,
            enabled TINYINT NOT NULL,
            uri_ciphertext TEXT NOT NULL,
            update_period_seconds INT NOT NULL,
            delete_after_import TINYINT NOT NULL
        ) ENGINE=InnoDB
    ");

    echo "PASS: THREE_SESSION_LOCAL_TABLES\n";

    $originalCipher = 'isolated-ciphertext-A';
    $period = 360;
    $delete = false;

    $db->exec("
        INSERT INTO dialup_managed_queues
        VALUES (115,1)
    ");

    $db->exec("
        INSERT INTO dialup_group_settings
        VALUES (115)
    ");

    $insert = $db->prepare("
        INSERT INTO dialup_queue_sources
        (queue_id, enabled, uri_ciphertext,
         update_period_seconds, delete_after_import)
        VALUES (115,1,?,?,?)
    ");

    $insert->execute([
        $originalCipher,
        $period,
        0
    ]);

    $check = function () use (
        $db,
        $originalCipher,
        $period,
        $delete
    ): bool {
        return dialupV03QueueSnapshotValid(
            $db,
            115,
            $originalCipher,
            $period,
            $delete
        );
    };

    echo "=== TEST CONFIGURATION CHANGES ===\n";

    verifyGuard($check(), true, 'ORIGINAL_CONFIG_ACCEPTED');

    $db->exec("
        UPDATE dialup_queue_sources
        SET enabled=0 WHERE queue_id=115
    ");
    verifyGuard($check(), false, 'DISABLED_SOURCE_BLOCKED');

    $db->exec("
        UPDATE dialup_queue_sources
        SET enabled=1 WHERE queue_id=115
    ");

    $db->exec("
        UPDATE dialup_queue_sources
        SET uri_ciphertext='isolated-ciphertext-B'
        WHERE queue_id=115
    ");
    verifyGuard($check(), false, 'FTP_SOURCE_CHANGE_BLOCKED');

    $db->exec("
        UPDATE dialup_queue_sources
        SET uri_ciphertext='isolated-ciphertext-A'
        WHERE queue_id=115
    ");

    $db->exec("
        UPDATE dialup_queue_sources
        SET update_period_seconds=600
        WHERE queue_id=115
    ");
    verifyGuard($check(), false, 'PERIOD_CHANGE_BLOCKED');

    $db->exec("
        UPDATE dialup_queue_sources
        SET update_period_seconds=360
        WHERE queue_id=115
    ");

    $db->exec("
        UPDATE dialup_queue_sources
        SET delete_after_import=1
        WHERE queue_id=115
    ");
    verifyGuard($check(), false, 'DELETE_SETTING_CHANGE_BLOCKED');

    $db->exec("
        UPDATE dialup_queue_sources
        SET delete_after_import=0
        WHERE queue_id=115
    ");

    $db->exec("
        UPDATE dialup_managed_queues
        SET is_managed=0 WHERE queue_id=115
    ");
    verifyGuard($check(), false, 'UNMANAGED_QUEUE_BLOCKED');

    $db->exec("
        UPDATE dialup_managed_queues
        SET is_managed=1 WHERE queue_id=115
    ");

    $db->exec("
        DELETE FROM dialup_group_settings
        WHERE group_id=115
    ");
    verifyGuard($check(), false, 'MISSING_GROUP_SETTINGS_BLOCKED');

    $db->exec("
        INSERT INTO dialup_group_settings
        VALUES (115)
    ");

    verifyGuard($check(), true, 'RESTORED_CONFIG_ACCEPTED');

    echo "=== FINAL TEST RESULT ===\n";
    echo "TESTS_PASSED=8\n";
    echo "TEMPORARY_TABLES=3\n";
    echo "PRODUCTION_DATABASE_WRITES=NONE\n";
    echo "FTP_OPERATIONS=NONE\n";
    echo "RESULT=PASS\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        "FAIL: " .
        ($e instanceof RuntimeException
            ? $e->getMessage()
            : get_class($e)) .
        "\n"
    );
    exit(1);
}
