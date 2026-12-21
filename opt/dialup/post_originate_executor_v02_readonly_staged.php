<?php
// Post-Originate Executor V01
// Read-only diagnostic implementation.
// No execute mode, no Originate, no production changes.

if (
    PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], [
        '--historical-test',
        '--dry-run'
    ], true)
) {
    fwrite(STDERR, "Usage: --historical-test|--dry-run\n");
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/reconciliation_logic.php';
require_once '/opt/dialup/cdr_cel_evidence_v01_staged.php';
require_once '/opt/dialup/post_originate_locked_guard_v02_staged.php';

function dialupExecutorV01Assess(PDO $db, int $callId): array
{
    $callSql = "
        SELECT id, job_id, queue_id, extension,
               reservation_token, action_id,
               status, result, started_at, ended_at,
               answered_at, connected_at,
               updated_at,
               TIMESTAMPDIFF(
                   SECOND, updated_at, NOW()
               ) AS age_seconds
        FROM dialup_calls
        WHERE id = ?
    ";

    $stmt = $db->prepare($callSql);
    $stmt->execute([$callId]);
    $initial = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$initial) {
        return [
            'call_id' => $callId,
            'decision' => 'REQUIRES_REVIEW',
            'reasons' => ['call_not_found']
        ];
    }

    $stmt = $db->prepare("
        SELECT calldate, uniqueid, linkedid,
               disposition, billsec
        FROM asteriskcdrdb.cdr
        WHERE uniqueid IN (?, ?)
        LIMIT 21
    ");

    $stmt->execute([
        "dialup-{$callId}-a",
        "dialup-{$callId}-b"
    ]);

    $cdr = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $db->prepare("
        SELECT eventtype, eventtime, uniqueid, linkedid
        FROM asteriskcdrdb.cel
        WHERE linkedid = ?
        ORDER BY id ASC
        LIMIT 101
    ");

    $stmt->execute(["dialup-{$callId}-a"]);
    $cel = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $evidence = dialupClassifyCdrCelEvidence(
        $callId,
        $cdr,
        $cel
    );

    $ami = null;
    $snapshotAt = microtime(true);

    try {
        $ami = new DialupAmiClient();
        $channels = $ami->coreShowChannels();
    } finally {
        if ($ami !== null) {
            $ami->close();
        }
    }

    if (!is_array($channels)) {
        throw new RuntimeException('Invalid AMI snapshot');
    }

    foreach ($channels as $channel) {
        if (
            !is_array($channel) ||
            (
                empty($channel['Uniqueid']) &&
                empty($channel['Linkedid'])
            )
        ) {
            throw new RuntimeException('Incomplete AMI snapshot');
        }
    }

    $amiState = dialupDetectCallState(
        $callId,
        (string)$initial['status'],
        $channels
    );

    $db->exec(
        'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
    );

    $db->beginTransaction();

    try {
        // Lock order: Call -> Pending -> Operator -> Job.

        $stmt = $db->prepare($callSql . ' FOR UPDATE');
        $stmt->execute([$callId]);
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$locked) {
            throw new RuntimeException('Locked Call missing');
        }

        $stmt = $db->prepare("
            SELECT call_id
            FROM dialup_pending_completions
            WHERE call_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$callId]);
        $pending = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("
            SELECT extension, job_id, queue_id,
                   state, reservation_token
            FROM dialup_operator_state
            WHERE extension = ?
            FOR UPDATE
        ");

        $stmt->execute([$locked['extension']]);
        $operator = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("
            SELECT id, status, group_id
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");

        $stmt->execute([$locked['job_id']]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("
            SELECT is_managed
            FROM dialup_managed_queues
            WHERE queue_id = ?
        ");

        $stmt->execute([$locked['queue_id']]);
        $managed = $stmt->fetchColumn();

        $locked['pending_count'] = count($pending);
        $locked['operator_state'] = $operator['state'] ?? null;
        $locked['operator_extension'] = $operator['extension'] ?? null;
        $locked['operator_job_id'] = $operator['job_id'] ?? null;
        $locked['operator_queue_id'] = $operator['queue_id'] ?? null;
        $locked['operator_reservation_token'] =
            $operator['reservation_token'] ?? null;
        $locked['job_status'] = $job['status'] ?? null;
        $locked['job_group_id'] = $job['group_id'] ?? null;
        $locked['is_managed'] = $managed;

        $databaseNow = (string)$db->query(
            'SELECT NOW()'
        )->fetchColumn();

        $snapshotAge = microtime(true) - $snapshotAt;

        $assessment = dialupAssessPostOriginateLockedRecheck(
            $initial,
            $locked,
            $evidence,
            $amiState,
            $databaseNow,
            $snapshotAge
        );

        return [
            'call_id' => $callId,
            'call_status' => $locked['status'],
            'job_status' => $locked['job_status'],
            'operator_state' => $locked['operator_state'],
            'pending_count' => $locked['pending_count'],
            'ami_state' => $amiState,
            'classification' => $evidence['classification'],
            'decision' => $assessment['decision'],
            'proposed_result' => $assessment['result'] ?? null,
            'reasons' => $assessment['reasons']
        ];

    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

try {
    $db = FreePBX::Database();
    $db->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
        throw new RuntimeException('Unexpected database');
    }

    $db->exec('SET SESSION innodb_lock_wait_timeout = 2');

    echo "=== POST-ORIGINATE EXECUTOR V01 ===\n";
    echo "MODE: READ ONLY\n";

    if ($argv[1] === '--historical-test') {
        $ids = [13, 14];
    } else {
        $stmt = $db->query("
            SELECT id
            FROM dialup_calls
            WHERE status IN (
                'originating',
                'ringing',
                'client_answered',
                'agent_connected'
            )
              AND updated_at <= DATE_SUB(
                  NOW(), INTERVAL 180 SECOND
              )
            ORDER BY updated_at, id
            LIMIT 20
        ");

        $ids = array_map(
            'intval',
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    echo 'Candidates: ' . count($ids) . PHP_EOL;

    $ready = 0;
    $review = 0;
    $errors = 0;

    foreach ($ids as $callId) {
        try {
            $result = dialupExecutorV01Assess($db, $callId);

            echo json_encode(
                $result,
                JSON_UNESCAPED_SLASHES
            ) . PHP_EOL;

            if ($result['decision'] === 'LOCKED_RECHECK_PASSED') {
                $ready++;
            } else {
                $review++;
            }

            if (
                $argv[1] === '--historical-test' &&
                $result['decision'] !== 'REQUIRES_REVIEW'
            ) {
                throw new RuntimeException(
                    'Finished historical Call incorrectly accepted'
                );
            }

        } catch (Throwable $e) {
            $errors++;
            echo "CALL {$callId}: ERROR_REQUIRES_REVIEW: " .
                $e->getMessage() . PHP_EOL;
        }
    }

    echo "SUMMARY ready={$ready} review={$review} errors={$errors}\n";
    echo "ALL TRANSACTIONS ROLLED BACK\n";
    echo "NO DATABASE WRITES\n";
    echo "NO CALLS INITIATED\n";

    if ($errors !== 0) {
        exit(1);
    }

    echo "PASS: EXECUTOR V01 READ-ONLY TEST\n";

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    fwrite(STDERR, "FAIL: {$e->getMessage()}\n");
    exit(1);
}