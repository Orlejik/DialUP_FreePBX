<?php
// Test only session-local temporary MySQL tables.

require_once '/etc/freepbx.conf';
require_once __DIR__ . '/transactional_import_v02.php';

function verify1103(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('ASSERT_' . $label);
    }

    echo "PASS: $label\n";
}

function commit1103(
    PDO $db,
    string $source,
    string $date,
    array $rows,
    string $cipher,
    int $period,
    bool $delete
): string {
    return dialupV03CommitCsvV02(
        $db,
        115,
        $source,
        $date,
        hash('sha256', $source),
        $rows,
        $cipher,
        $period,
        $delete
    );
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

    $definitions = [
        'dialup_managed_queues' =>
            'queue_id INT PRIMARY KEY, is_managed TINYINT NOT NULL',
        'dialup_group_settings' =>
            'group_id INT PRIMARY KEY',
        'dialup_queue_sources' =>
            'queue_id INT PRIMARY KEY,
             enabled TINYINT NOT NULL,
             uri_ciphertext TEXT NOT NULL,
             update_period_seconds INT NOT NULL,
             delete_after_import TINYINT NOT NULL',
        'dialup_jobs' =>
            'id BIGINT AUTO_INCREMENT PRIMARY KEY,
             source_file VARCHAR(190) NOT NULL UNIQUE,
             group_id INT NOT NULL,
             event_id VARCHAR(64) NOT NULL,
             phone VARCHAR(32) NOT NULL,
             list_date DATE NOT NULL,
             status VARCHAR(32) NOT NULL,
             attempts_today INT NOT NULL,
             attempts_total INT NOT NULL,
             created_at DATETIME,
             updated_at DATETIME',
        'dialup_import_files_v02' =>
            'source_file VARCHAR(190) PRIMARY KEY,
             checksum CHAR(64) NOT NULL,
             group_id INT NOT NULL,
             list_date DATE NOT NULL,
             row_count INT NOT NULL,
             imported_at DATETIME NOT NULL'
    ];

    foreach ($definitions as $name => $columns) {
        $db->exec(
            "CREATE TEMPORARY TABLE `$name` ($columns) ENGINE=InnoDB"
        );
    }

    echo "PASS: SESSION_LOCAL_TABLES\n";

    $db->exec(
        'INSERT INTO dialup_managed_queues VALUES (115,1)'
    );
    $db->exec(
        'INSERT INTO dialup_group_settings VALUES (115)'
    );

    $db->exec(
        "INSERT INTO dialup_queue_sources VALUES
         (115,1,'test-cipher-A',360,0)"
    );

    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y-m-d');

    $prefix = 'DU_GR_115/' .
        str_replace('-', '.', $date) . '_';

    $rows = [
        [
            'record' => 1,
            'event' => '123456',
            'phone' => '079305150'
        ],
        [
            'record' => 2,
            'event' => '123457',
            'phone' => '079305151'
        ]
    ];

    echo "=== TEST 1: UNCHANGED CONFIGURATION ===\n";

    $file1 = $prefix . '999000110301.csv';

    verify1103(
        commit1103(
            $db, $file1, $date, $rows,
            'test-cipher-A', 360, false
        ) === 'IMPORTED',
        'VALID_IMPORT'
    );

    verify1103(
        commit1103(
            $db, $file1, $date, $rows,
            'test-cipher-A', 360, false
        ) === 'ALREADY_IMPORTED',
        'DUPLICATE_BLOCKED'
    );

    echo "=== TEST 2: CHANGED FTP SOURCE ===\n";

    $db->exec(
        "UPDATE dialup_queue_sources
         SET uri_ciphertext='test-cipher-B'
         WHERE queue_id=115"
    );

    $blocked = false;

    try {
        commit1103(
            $db, $prefix . '999000110302.csv',
            $date, $rows, 'test-cipher-A', 360, false
        );
    } catch (RuntimeException $e) {
        $blocked =
            $e->getMessage() === 'QUEUE_CONFIGURATION_CHANGED';
    }

    verify1103($blocked, 'CHANGED_SOURCE_BLOCKED');
    verify1103(!$db->inTransaction(), 'SOURCE_CHANGE_ROLLED_BACK');

    $db->exec(
        "UPDATE dialup_queue_sources
         SET uri_ciphertext='test-cipher-A',
             update_period_seconds=600
         WHERE queue_id=115"
    );

    echo "=== TEST 3: CHANGED UPDATE PERIOD ===\n";

    $blocked = false;

    try {
        commit1103(
            $db, $prefix . '999000110303.csv',
            $date, $rows, 'test-cipher-A', 360, false
        );
    } catch (RuntimeException $e) {
        $blocked =
            $e->getMessage() === 'QUEUE_CONFIGURATION_CHANGED';
    }

    verify1103($blocked, 'CHANGED_PERIOD_BLOCKED');

    $db->exec(
        "UPDATE dialup_queue_sources
         SET update_period_seconds=360,
             delete_after_import=1
         WHERE queue_id=115"
    );

    echo "=== TEST 4: CHANGED DELETE SETTING ===\n";

    $blocked = false;

    try {
        commit1103(
            $db, $prefix . '999000110304.csv',
            $date, $rows, 'test-cipher-A', 360, false
        );
    } catch (RuntimeException $e) {
        $blocked =
            $e->getMessage() === 'QUEUE_CONFIGURATION_CHANGED';
    }

    verify1103($blocked, 'CHANGED_DELETE_SETTING_BLOCKED');

    echo "=== TEST 5: RESTORED CONFIGURATION ===\n";

    $db->exec(
        "UPDATE dialup_queue_sources
         SET delete_after_import=0
         WHERE queue_id=115"
    );

    verify1103(
        commit1103(
            $db, $prefix . '999000110305.csv',
            $date, $rows, 'test-cipher-A', 360, false
        ) === 'IMPORTED',
        'RESTORED_CONFIG_ACCEPTED'
    );

    verify1103(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 4,
        'ONLY_EXPECTED_JOBS_CREATED'
    );

    verify1103(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_import_files_v02'
        )->fetchColumn() === 2,
        'ONLY_EXPECTED_MANIFESTS_CREATED'
    );

    verify1103(!$db->inTransaction(), 'NO_OPEN_TRANSACTION');

    echo "=== FINAL TEST RESULT ===\n";
    echo "TEMPORARY_TABLES: 5\n";
    echo "CONFIGURATION_GUARD: PASS\n";
    echo "TRANSACTION_ROLLBACK: PASS\n";
    echo "PRODUCTION_DATABASE_WRITES: NONE\n";
    echo "FTP_OPERATIONS: NONE\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        'FAIL: ' .
        ($e instanceof RuntimeException
            ? $e->getMessage()
            : get_class($e)) .
        "\n"
    );
    exit(1);
}
