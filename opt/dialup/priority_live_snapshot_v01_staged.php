<?php
// DIALUP_PRIORITY_LIVE_SNAPSHOT_V01
// STAGED / READ ONLY / PHP 7.4
// No AMI, Originate, reservations or DB writes.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once '/etc/freepbx.conf';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

echo "=== STEP 268.50.724 ===\n";
echo "LIVE PRIORITY SNAPSHOT V01 - READ ONLY\n";

$db->beginTransaction();

try {
    $config = $db->query("
        SELECT parallel_enabled, max_workers, max_active_calls
        FROM dialup_dispatch_settings
        WHERE id = 1
    ")->fetch();

    if (!$config) {
        throw new RuntimeException('Dispatch configuration missing');
    }

    $workers = (int)$config['max_workers'];
    $limit = (int)$config['max_active_calls'];

    if ((int)$config['parallel_enabled'] !== 1 ||
        $workers < 1 || $workers > 8 ||
        $limit < 1 || $limit > 100) {
        throw new RuntimeException('Invalid dispatch configuration');
    }

    $baseline = (int)$db->query("
        SELECT COALESCE(MAX(id), 0)
        FROM dialup_calls
    ")->fetchColumn();

    $globalActive = (int)$db->query("
        SELECT COUNT(*)
        FROM dialup_calls
        WHERE status NOT IN ('ended', 'failed')
    ")->fetchColumn();

    $queues = $db->query("
        SELECT
            q.queue_id,
            q.priority,
            q.max_active_calls,
            (
                SELECT COUNT(*)
                FROM dialup_calls c
                WHERE c.queue_id = q.queue_id
                  AND c.status NOT IN ('ended', 'failed')
            ) AS active_calls
        FROM dialup_queue_dispatch_settings q
        ORDER BY q.priority DESC, q.queue_id
    ")->fetchAll();

    $queueActiveTotal = 0;
    $seen = [];

    foreach ($queues as $q) {
        $id = (int)$q['queue_id'];
        $active = (int)$q['active_calls'];
        $queueLimit = (int)$q['max_active_calls'];

        if (isset($seen[$id]) ||
            $queueLimit < 1 || $queueLimit > 100 ||
            $active < 0 || $active > $queueLimit) {
            throw new RuntimeException(
                'Invalid queue snapshot: ' . $id
            );
        }

        $seen[$id] = true;
        $queueActiveTotal += $active;
    }

    $newCalls = $db->prepare("
        SELECT COUNT(*)
        FROM dialup_calls
        WHERE id > ?
    ");

    $newCalls->execute([$baseline]);
    $newCount = (int)$newCalls->fetchColumn();

    $db->rollBack();

    echo "WORKERS: $workers\n";
    echo "GLOBAL_LIMIT: $limit\n";
    echo "GLOBAL_ACTIVE: $globalActive\n";
    echo "FREE_SLOTS: " .
        max(0, $limit - $globalActive) . "\n";
    echo "BASELINE_CALL_ID: $baseline\n";

    foreach ($queues as $q) {
        echo sprintf(
            "QUEUE=%d PRIORITY=%d ACTIVE=%d LIMIT=%d\n",
            (int)$q['queue_id'],
            (int)$q['priority'],
            (int)$q['active_calls'],
            (int)$q['max_active_calls']
        );
    }

    echo "QUEUE_ACTIVE_TOTAL: $queueActiveTotal\n";
    echo "NEW_CALLS_IN_SNAPSHOT: $newCount\n";

    if ($queueActiveTotal !== $globalActive) {
        echo "SNAPSHOT: BLOCKED\n";
        echo "REASON: unaccounted_active_calls\n";
        exit(2);
    }

    if ($newCount !== 0) {
        echo "SNAPSHOT: BLOCKED\n";
        echo "REASON: unexpected_new_calls\n";
        exit(2);
    }

    echo "SNAPSHOT: PASS\n";
    echo "NOTE: Snapshot is not an execution authorization.\n";
    echo "DATABASE_WRITES: NONE\n";
    echo "AMI: NOT ACCESSED\n";
    echo "ORIGINATE: NOT EXECUTED\n";
    echo "PRODUCTION: UNCHANGED\n";
    echo "=== CHECK COMPLETE ===\n";

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    fwrite(
        STDERR,
        "SNAPSHOT BLOCKED: " .
        $e->getMessage() . "\n"
    );
    exit(1);
}
