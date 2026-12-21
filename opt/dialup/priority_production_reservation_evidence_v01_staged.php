<?php
declare(strict_types=1);

const JOURNAL925 =
    '/opt/dialup/priority_cycle_v23_state_staged.json';

const SCOPE925 =
    '/opt/dialup/priority_production_zero_call_scope_v02_staged.php';

function run925(array $args): array
{
    $pipes = [];

    $p = proc_open(
        $args,
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ],
        $pipes
    );

    if (!is_resource($p)) {
        return [255, ''];
    }

    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    $rc = proc_close($p);

    return [
        $rc,
        is_string($out) ? $out : ''
    ];
}

function fail925(string $reason): void
{
    echo "BASELINE_EVIDENCE_RESULT: BLOCKED_".$reason."\n";
    echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO\n";
    echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";
    exit(2);
}

function assess925(
    int $baseline,
    int $maximum,
    int $newRows,
    int $activeRows
): string {
    if ($baseline < 0 ||
        $maximum < 0 ||
        $newRows < 0 ||
        $activeRows < 0) {
        return 'INVALID_COUNTERS';
    }

    if ($maximum < $baseline) {
        return 'BASELINE_HISTORY_REGRESSION';
    }

    if ($newRows !== 0 || $maximum > $baseline) {
        return 'NEW_RESERVATIONS_PRESENT';
    }

    if ($activeRows !== 0) {
        return 'UNRESOLVED_CALL_STATES';
    }

    return 'NO_POST_BASELINE_RESERVATIONS';
}

if (count($argv) !== 2 ||
    !in_array($argv[1], ['--check', '--selftest'], true)) {
    echo "BASELINE_EVIDENCE_RESULT: INVALID_ARGUMENTS\n";
    exit(3);
}

if ($argv[1] === '--selftest') {
    $cases = [
        'EMPTY_BASELINE' =>
            [0, 0, 0, 0, 'NO_POST_BASELINE_RESERVATIONS'],
        'UNCHANGED_BASELINE' =>
            [14, 14, 0, 0, 'NO_POST_BASELINE_RESERVATIONS'],
        'NEW_RESERVATION' =>
            [14, 15, 1, 0, 'NEW_RESERVATIONS_PRESENT'],
        'NEW_ROW_WITH_BAD_COUNT' =>
            [14, 15, 0, 0, 'NEW_RESERVATIONS_PRESENT'],
        'ACTIVE_CALL' =>
            [14, 14, 0, 1, 'UNRESOLVED_CALL_STATES'],
        'HISTORY_REGRESSION' =>
            [14, 12, 0, 0, 'BASELINE_HISTORY_REGRESSION'],
        'NEGATIVE_COUNTER' =>
            [14, 14, -1, 0, 'INVALID_COUNTERS']
    ];

    foreach ($cases as $name => $case) {
        $expected = array_pop($case);

        if (assess925(...$case) !== $expected) {
            echo "FAIL: ".$name."\n";
            exit(1);
        }

        echo "PASS: ".$name."\n";
    }

    echo "RESERVATION_EVIDENCE_SELFTEST: PASS\n";
    exit(0);
}

echo "=== RESERVATION BASELINE EVIDENCE V01 ===";
echo "\n";

echo "MODE: READ_ONLY\n";
echo "DATABASE_WRITES: NONE\n";
echo "JOURNAL_MODIFICATION: DISABLED\n";
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";

if (is_link(JOURNAL925)) {
    fail925('JOURNAL_SYMLINK');
}

if (!file_exists(JOURNAL925)) {
    echo "JOURNAL_STATUS: ABSENT\n";
    echo "BASELINE_EVIDENCE_RESULT: NOT_APPLICABLE\n";
    exit(2);
}

if (!is_file(JOURNAL925) ||
    filesize(JOURNAL925) === false ||
    filesize(JOURNAL925) < 1 ||
    filesize(JOURNAL925) > 1048576 ||
    fileowner(JOURNAL925) !== 0 ||
    (fileperms(JOURNAL925) & 0077) !== 0) {
    fail925('JOURNAL_METADATA');
}

$sourceHashes = [
    '/opt/dialup/reservation.php' =>
        'ba9445790a2a3562cdb03c19e102b0a4773c0bc5f35f15151c76f3766c5b3b7e',
    '/opt/dialup/live_test.php' =>
        '7ccbed78d083001ab8c355f037b39c37e419ff5e72652993c02ba7588e1206a9',
    '/opt/dialup/call_lifecycle.php' =>
        '92d3b4243149a6dbdd90fe4de7bd7e7346ab73326ad12567af23ff78803d4cbc',
    '/opt/dialup/ami_client.php' =>
        'af34bb6a256935174155ac36e32a8627693c7edcc6976f221f8d922d3a1ef3e1',
    SCOPE925 =>
        '2cd13a405cbd8493a4b86479d7226baa9b79a945ee7e8583637881950b6f881c'
];

foreach ($sourceHashes as $file => $expected) {
    if (!is_file($file) ||
        is_link($file) ||
        !hash_equals($expected, (string)hash_file('sha256', $file))) {
        fail925('SOURCE_INTEGRITY');
    }
}

echo "SOURCE_INTEGRITY: PASS\n";

$shaBefore = hash_file('sha256', JOURNAL925);

if (!is_string($shaBefore)) {
    fail925('JOURNAL_HASH');
}

[$scopeRc, $scopeOut] = run925([
    '/usr/bin/timeout', '-k', '2s', '15s',
    '/usr/bin/php', SCOPE925, '--check'
]);

if ($scopeRc !== 2 ||
    strpos($scopeOut, "SCOPE_RESULT: ZERO_CALL_CANDIDATE\n") === false ||
    strpos(
        $scopeOut,
        "JOURNAL_SHA256: ".$shaBefore."\n"
    ) === false ||
    strpos(
        $scopeOut,
        "INDEPENDENT_CALL_ABSENCE_PROVEN: NO\n"
    ) === false) {
    fail925('ZERO_CALL_SCOPE');
}

echo "ZERO_CALL_SCOPE: VERIFIED_CANDIDATE\n";

$raw = file_get_contents(JOURNAL925);

if (!is_string($raw)) {
    fail925('JOURNAL_READ');
}

$data = json_decode($raw, true);

if (!is_array($data) ||
    !isset($data['baseline_call_id']) ||
    !is_int($data['baseline_call_id']) ||
    $data['baseline_call_id'] < 0 ||
    !isset($data['baseline_active_call_count']) ||
    !is_int($data['baseline_active_call_count']) ||
    $data['baseline_active_call_count'] !== 0 ||
    !is_string($data['created_at_utc'] ?? null) ||
    !is_string($data['updated_at_utc'] ?? null)) {
    fail925('BASELINE_METADATA');
}

try {
    $created = new DateTimeImmutable($data['created_at_utc']);
    $updated = new DateTimeImmutable($data['updated_at_utc']);
} catch (Throwable $e) {
    fail925('INVALID_TIMESTAMP');
}

if ($created->getOffset() !== 0 ||
    $updated->getOffset() !== 0 ||
    $updated < $created ||
    $created->getTimestamp() > time() + 60) {
    fail925('TIMESTAMP_CONSISTENCY');
}

$baseline = $data['baseline_call_id'];

echo "BASELINE_CALL_ID: ".$baseline."\n";
echo "BASELINE_ACTIVE_CALL_COUNT: 0\n";
echo "JOURNAL_SHA256: ".$shaBefore."\n";

[$serviceRc, $serviceOut] = run925([
    '/usr/bin/timeout', '-k', '2s', '8s',
    '/usr/bin/systemctl', 'show', 'dialup-scheduler.service',
    '-p', 'ActiveState', '-p', 'SubState', '-p', 'MainPID'
]);

if ($serviceRc !== 0 ||
    !preg_match('/^ActiveState=inactive$/m', $serviceOut) ||
    !preg_match('/^SubState=dead$/m', $serviceOut) ||
    !preg_match('/^MainPID=0$/m', $serviceOut)) {
    fail925('SCHEDULER_NOT_ISOLATED');
}

echo "SCHEDULER_ISOLATION: VERIFIED_INACTIVE\n";

$sql = "
SELECT
    COALESCE((SELECT MAX(id)
        FROM asterisk.dialup_calls),0),
    (SELECT COUNT(*)
        FROM asterisk.dialup_calls
        WHERE id > ".$baseline."),
    (SELECT COUNT(*)
        FROM asterisk.dialup_calls
        WHERE status NOT IN ('ended','failed'))
";

[$mysqlRc, $mysqlOut] = run925([
    '/usr/bin/timeout', '-k', '2s', '18s',
    '/usr/bin/mysql',
    '--batch',
    '--raw',
    '--skip-column-names',
    '--connect-timeout=3',
    '--execute='.$sql
]);

if ($mysqlRc !== 0 ||
    !preg_match(
        '/^([0-9]+)\t([0-9]+)\t([0-9]+)\s*$/D',
        trim($mysqlOut),
        $m
    )) {
    fail925('DATABASE_READ');
}

$maximum = (int)$m[1];
$newRows = (int)$m[2];
$activeRows = (int)$m[3];

echo "DATABASE_MAX_CALL_ID: ".$maximum."\n";
echo "POST_BASELINE_RESERVATIONS: ".$newRows."\n";
echo "UNRESOLVED_CALL_STATES: ".$activeRows."\n";
echo "DATABASE_READ: PASS\n";

if (hash_file('sha256', JOURNAL925) !== $shaBefore) {
    fail925('JOURNAL_CHANGED');
}

$result = assess925(
    $baseline,
    $maximum,
    $newRows,
    $activeRows
);

if ($result !== 'NO_POST_BASELINE_RESERVATIONS') {
    fail925($result);
}

echo "BASELINE_EVIDENCE_RESULT: NO_POST_BASELINE_RESERVATIONS\n";
echo "RESERVATION_EVIDENCE: POSITIVE\n";
echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO\n";
echo "REQUIRES_MANUAL_REVIEW: YES\n";
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";

exit(2);
