<?php
// PRIORITY_RECOVERY_ADMISSION_V01_STAGED
// Read-only verification. PHP 7.4.
// Does not release reservations or originate calls.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--check', '--self-test'], true)) {
    fwrite(STDERR, "Usage: --check|--self-test\n");
    exit(3);
}

function dialupRecoveryAdmissionSafe(
    array $state,
    int $maxId,
    int $active,
    int $limit
): bool {
    foreach (['active', 'uncertain', 'stale'] as $field) {
        if (!isset($state[$field]) ||
            !ctype_digit((string)$state[$field])) {
            return false;
        }
    }

    return $maxId >= 0 &&
        $active >= 0 &&
        $limit > 0 &&
        (int)$state['active'] === $active &&
        (int)$state['active'] <= $limit &&
        (int)$state['uncertain'] === 0 &&
        (int)$state['stale'] === 0;
}

echo "=== PRIORITY RECOVERY ADMISSION V01 ===\n";
echo "MODE: READ_ONLY\n";

if ($argv[1] === '--self-test') {
    $tests = [
        'HEALTHY' => [
            ['active' => '0', 'uncertain' => '0', 'stale' => '0'],
            14, 0, 5, true
        ],
        'RESERVED' => [
            ['active' => '1', 'uncertain' => '1', 'stale' => '0'],
            14, 1, 5, false
        ],
        'ORIGINATING' => [
            ['active' => '1', 'uncertain' => '1', 'stale' => '0'],
            14, 1, 5, false
        ],
        'STALE' => [
            ['active' => '1', 'uncertain' => '0', 'stale' => '1'],
            14, 1, 5, false
        ],
        'ACTIVE_MISMATCH' => [
            ['active' => '2', 'uncertain' => '0', 'stale' => '0'],
            14, 1, 5, false
        ],
        'LIMIT_EXCEEDED' => [
            ['active' => '6', 'uncertain' => '0', 'stale' => '0'],
            14, 6, 5, false
        ]
    ];

    foreach ($tests as $name => $test) {
        $actual = dialupRecoveryAdmissionSafe(
            $test[0], $test[1], $test[2], $test[3]
        );

        if ($actual !== $test[4]) {
            echo "FAIL: $name\n";
            exit(1);
        }

        echo "PASS: $name\n";
    }

    echo "PASS: RECOVERY ADMISSION 6/6\n";
    exit(0);
}

require_once '/etc/freepbx.conf';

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

    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
        throw new RuntimeException('Unexpected database');
    }

    $settings = $db->query("
        SELECT parallel_enabled, max_active_calls
        FROM dialup_dispatch_settings
        WHERE id=1
    ")->fetch();

    if (!$settings ||
        (int)$settings['parallel_enabled'] !== 1) {
        throw new RuntimeException('Dispatch configuration invalid');
    }

    $state = $db->query("
        SELECT
            COUNT(*) AS active,
            COALESCE(SUM(
                CASE
                    WHEN status IN ('reserved','originating')
                    THEN 1 ELSE 0
                END
            ),0) AS uncertain,
            COALESCE(SUM(
                CASE
                    WHEN updated_at <=
                         DATE_SUB(NOW(), INTERVAL 180 SECOND)
                    THEN 1 ELSE 0
                END
            ),0) AS stale
        FROM dialup_calls
        WHERE status NOT IN ('ended','failed')
    ")->fetch();

    $maxId = (int)$db->query("
        SELECT COALESCE(MAX(id),0) FROM dialup_calls
    ")->fetchColumn();

    $active = (int)$state['active'];
    $limit = (int)$settings['max_active_calls'];

    echo "CALL_MAX_ID: $maxId\n";
    echo "ACTIVE_CALLS: $active\n";
    echo "UNCERTAIN_CALLS: ".$state['uncertain']."\n";
    echo "STALE_CALLS: ".$state['stale']."\n";

    if (!dialupRecoveryAdmissionSafe(
        $state, $maxId, $active, $limit
    )) {
        throw new RuntimeException('Unsafe call state');
    }

    $script = '/opt/dialup/post_originate_recovery_v04_guard_staged.php';

    if (!is_file($script) ||
        hash_file('sha256', $script) !==
        '2f8d0e02b214a36b8e2d93d18ae00ead3f66c4490d9e47b20e4fd1ab7d7e1ba9') {
        throw new RuntimeException('Post-Originate guard mismatch');
    }

    $output = [];
    $rc = -1;

    exec(
        '/usr/bin/php '.escapeshellarg($script).
        ' --dry-run 2>&1',
        $output,
        $rc
    );

    if ($rc !== 0 ||
        !in_array('Candidates: 0', $output, true) ||
        !in_array(
            'NO POST-ORIGINATE RECOVERY CANDIDATES',
            $output,
            true
        )) {
        throw new RuntimeException('Post-Originate requires review');
    }

    echo "PASS: POST-ORIGINATE DRY RUN\n";
    echo "PASS: LIVE RECOVERY ADMISSION\n";
    echo "ADMISSION_RESULT: SAFE_AT_CHECK_TIME\n";
    echo "DISPATCH_AUTHORIZED: NO\n";
    echo "DATABASE_WRITES: NONE\n";
    echo "AMI_ORIGINATE: DISABLED\n";

} catch (Throwable $e) {
    echo "ADMISSION_RESULT: BLOCKED\n";
    echo "REASON: ".$e->getMessage()."\n";
    exit(1);
}