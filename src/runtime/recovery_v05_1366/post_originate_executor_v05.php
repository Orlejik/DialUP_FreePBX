<?php

// Dial Up Post-Originate Recovery V04.
// Strict read-only candidate assessment.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--dry-run', '--execute'], true)) {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/reconciliation_logic.php';
require_once __DIR__ . '/agent_no_answer_evidence_v01.php';
require_once __DIR__ . '/post_originate_atomic_completion_v03.php';

$execute = $argv[1] === '--execute';

// Fail closed before any database operation.
if ($execute && !dialupPostOriginateExecutionGateReady()) {
    fwrite(STDERR, "EXECUTE BLOCKED: activation gate disabled\n");
    exit(3);
}

$db = FreePBX::Database();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
    throw new RuntimeException('Unexpected database');
}

$sql = "
SELECT
    c.id, c.job_id, c.queue_id, c.extension,
    c.status, c.action_id, c.reservation_token,
    c.started_at, c.answered_at, c.connected_at,
    c.ended_at, c.result, c.updated_at,
    TIMESTAMPDIFF(SECOND,c.updated_at,NOW()) AS age_seconds,
    j.status AS job_status,
    j.group_id AS job_group_id,
    os.state AS operator_state,
    os.extension AS operator_extension,
    os.reservation_token AS operator_reservation_token,
    os.job_id AS operator_job_id,
    os.queue_id AS operator_queue_id,
    mq.is_managed,
    pc.call_id AS pending_id
FROM dialup_calls c
LEFT JOIN dialup_jobs j ON j.id=c.job_id
LEFT JOIN dialup_operator_state os
    ON os.extension=c.extension
LEFT JOIN dialup_managed_queues mq
    ON mq.queue_id=c.queue_id
LEFT JOIN dialup_pending_completions pc
    ON pc.call_id=c.id
WHERE c.status='client_answered'
  AND c.updated_at <= DATE_SUB(NOW(),INTERVAL 180 SECOND)
ORDER BY c.updated_at
LIMIT 20
";

$candidates = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

echo "CANDIDATES=" . count($candidates) . PHP_EOL;

if (!$candidates) {
    echo "PASS: NO RECOVERY CANDIDATES\n";
    echo "DRY RUN COMPLETE - NO WRITES\n";
    exit(0);
}

// DIALUP_RECOVERY_FRESH_AMI_SNAPSHOT_V02
$readAmiSnapshot = static function (): array {
    $ami = new DialupAmiClient();

    try {
        $started = microtime(true);
        $channels = $ami->coreShowChannels();

        if (!is_array($channels) ||
            microtime(true) - $started > 5.0) {
            throw new RuntimeException('Unsafe AMI snapshot');
        }

        foreach ($channels as $channel) {
            if (!is_array($channel) ||
                (
                    empty($channel['Uniqueid']) &&
                    empty($channel['Linkedid'])
                )) {
                throw new RuntimeException(
                    'Incomplete AMI snapshot'
                );
            }
        }

        return [$started, $channels];

    } finally {
        $ami->close();
    }
};

list($start, $channels) = $readAmiSnapshot();

$cycleErrors = 0;

$cdrQuery = $db->prepare("
    SELECT uniqueid,linkedid,disposition,billsec
    FROM asteriskcdrdb.cdr FORCE INDEX (uniqueid)
    WHERE uniqueid IN (?,?)
    LIMIT 21
");

$celQuery = $db->prepare("
    SELECT id,eventtype,eventtime,uniqueid,linkedid,channame
    FROM asteriskcdrdb.cel FORCE INDEX (linkedid_index)
    WHERE linkedid=?
    ORDER BY id
    LIMIT 101
");

foreach ($candidates as $call) {
    $id = (int)$call['id'];
    $reasons = [];

    $expectedAction = "dialup-call-{$id}";

    if ((int)$call['is_managed'] !== 1 ||
        $call['job_status'] !== 'calling' ||
        $call['operator_state'] !== 'calling' ||
        (string)$call['job_group_id'] !== (string)$call['queue_id'] ||
        (string)$call['operator_queue_id'] !== (string)$call['queue_id'] ||
        (string)$call['operator_job_id'] !== (string)$call['job_id']) {
        $reasons[] = 'reservation_state_mismatch';
    }

    $call['pending_count'] = ($call['pending_id'] === null ? 0 : 1);

    $token = (string)$call['reservation_token'];

    if (!preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !hash_equals($token, (string)$call['operator_reservation_token'])) {
        $reasons[] = 'reservation_token_mismatch';
    }

    if ($call['action_id'] !== $expectedAction ||
        $call['started_at'] === null ||
        $call['answered_at'] === null ||
        $call['connected_at'] !== null ||
        $call['ended_at'] !== null ||
        $call['result'] !== null ||
        $call['pending_id'] !== null ||
        (int)$call['age_seconds'] < 180) {
        $reasons[] = 'call_lifecycle_mismatch';
    }

    $amiState = dialupDetectCallState(
        $id,
        (string)$call['status'],
        $channels
    );

    if ($amiState !== 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW') {
        $reasons[] = 'asterisk_channels_or_state';
    }

    $classification = 'NOT_EVALUATED';
    $terminalTime = null;

    // Query CDR/CEL only if basic safety conditions passed.
    if (!$reasons) {
        $cdrQuery->execute([
            "dialup-{$id}-a",
            "dialup-{$id}-b"
        ]);
        $cdr = $cdrQuery->fetchAll(PDO::FETCH_ASSOC);

        $celQuery->execute(["dialup-{$id}-a"]);
        $cel = $celQuery->fetchAll(PDO::FETCH_ASSOC);

        $evidence = dialupClassifyAgentNoAnswer(
            $id,
            (string)$call['extension'],
            $cdr,
            $cel
        );

        $classification = $evidence['classification'];
        $terminalTime = $evidence['ended_at'] ?? null;

        if ($classification !== 'EVIDENCE_AGENT_NO_ANSWER') {
            $reasons[] = $evidence['reason'];
        }

        if ($terminalTime === null ||
            $terminalTime < $call['started_at'] ||
            $terminalTime < $call['answered_at'] ||
            !dialupAgentRecoveryTerminalTimeReady(
                (string)$terminalTime,
                (string)$db->query(
                    'SELECT NOW()'
                )->fetchColumn()
            )) {
            $reasons[] = 'terminal_time_invalid';
        }
    }

    $atomicStatus = 'not_executed';

    // Refresh AMI after CDR/CEL validation.
    if (!$reasons) {
        try {
            list($start, $freshChannels) =
                $readAmiSnapshot();

            $amiState = dialupDetectCallState(
                $id,
                (string)$call['status'],
                $freshChannels
            );

            if ($amiState !==
                'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW') {
                $reasons[] = 'fresh_ami_state_unsafe';
            }

            if (microtime(true) - $start > 5.0) {
                $reasons[] = 'fresh_ami_snapshot_expired';
            }

        } catch (Throwable $e) {
            $cycleErrors++;
            $reasons[] = 'fresh_ami_snapshot_failed';

            error_log(
                'Dial Up Recovery AMI Call ' . $id .
                ': ' . $e->getMessage()
            );
        }
    }

    if ($execute && !$reasons) {
        try {
            $atomicResult = dialupApplyPostOriginateAtomic(
                $db,
                $id,
                $call,
                $evidence,
                $amiState,
                $start,
                true
            );

            $atomicStatus = $atomicResult['status'] ?? 'unknown';

            if ($atomicStatus !== 'applied') {
                $reasons[] = 'atomic_recheck_rejected';

                if ($atomicStatus === 'requires_review') {
                    $reasons = array_merge(
                        $reasons,
                        $atomicResult['reasons'] ?? []
                    );
                } else {
                    $cycleErrors++;
                }
            }
        } catch (Throwable $e) {
            $atomicStatus = 'error';
            $cycleErrors++;
            $reasons[] = 'atomic_execution_failed';

            error_log(
                'Dial Up Recovery Call ' . $id .
                ': ' . $e->getMessage()
            );
        }
    }

    echo json_encode([
        'call_id' => $id,
        'job_id' => (int)$call['job_id'],
        'ami_state' => $amiState,
        'classification' => $classification,
        'terminal_time' => $terminalTime,
        'atomic_status' => $atomicStatus,
        'decision' => $reasons
            ? 'REQUIRES_REVIEW'
            : ($execute
                ? 'RECOVERY_APPLIED'
                : 'EVIDENCE_READY_REQUIRES_LOCKED_RECHECK'),
        'reasons' => $reasons
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

echo $execute ? "EXECUTION COMPLETE\n" : "DRY RUN COMPLETE - NO WRITES\n";

echo "RECOVERY_ERRORS=" . $cycleErrors . PHP_EOL;
exit($cycleErrors > 0 ? 1 : 0);
