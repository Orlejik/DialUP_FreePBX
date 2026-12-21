<?php
// Dial Up Post-Originate Recovery V03
// READ ONLY: historical-test and dry-run only.
// No UPDATE, DELETE, INSERT or Originate.

if (
    PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--historical-test', '--dry-run'], true)
) {
    fwrite(STDERR, "Usage: --historical-test|--dry-run\n");
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/cdr_cel_evidence_v01_staged.php';
require_once '/opt/dialup/post_originate_guard_v01_staged.php';
require_once '/opt/dialup/reconciliation_logic.php';
require_once '/opt/dialup/ami_client.php';

try {
    $db = FreePBX::Database();
    $db->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
        throw new RuntimeException('Unexpected database');
    }

    $readEvidence = function (int $callId) use ($db): array {
        $cdrStmt = $db->prepare("
            SELECT calldate, uniqueid, linkedid,
                   disposition, billsec
            FROM asteriskcdrdb.cdr
            WHERE uniqueid IN (?, ?)
            LIMIT 21
        ");

        $cdrStmt->execute([
            "dialup-{$callId}-a",
            "dialup-{$callId}-b"
        ]);

        $cdr = $cdrStmt->fetchAll(PDO::FETCH_ASSOC);

        $celStmt = $db->prepare("
            SELECT eventtype, eventtime, uniqueid, linkedid
            FROM asteriskcdrdb.cel
            WHERE linkedid = ?
            ORDER BY id ASC
            LIMIT 101
        ");

        $celStmt->execute(["dialup-{$callId}-a"]);
        $cel = $celStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'cdr_count' => count($cdr),
            'cel_count' => count($cel),
            'evidence' => dialupClassifyCdrCelEvidence(
                $callId,
                $cdr,
                $cel
            )
        ];
    };

    echo "=== POST-ORIGINATE RECOVERY V03 ===\n";
    echo "MODE: READ ONLY\n";

    if ($argv[1] === '--historical-test') {
        $expected = [
            13 => 'EVIDENCE_NO_ANSWER',
            14 => 'EVIDENCE_BUSY',
            11 => 'REQUIRES_REVIEW',
            10 => 'REQUIRES_REVIEW'
        ];

        foreach ($expected as $callId => $classification) {
            $data = $readEvidence($callId);
            $actual = $data['evidence']['classification'];

            echo json_encode([
                'call_id' => $callId,
                'cdr_rows' => $data['cdr_count'],
                'cel_rows' => $data['cel_count'],
                'classification' => $actual,
                'reason' => $data['evidence']['reason']
            ], JSON_UNESCAPED_SLASHES) . PHP_EOL;

            if ($actual !== $classification) {
                throw new RuntimeException(
                    "Historical test failed: Call {$callId}"
                );
            }

            echo "PASS: Call {$callId}\n";
        }

        echo "PASS: HISTORICAL RECOVERY TESTS\n";
        echo "NO DATABASE CHANGES\n";
        exit(0);
    }

    // Query only aged, post-Originate unfinished calls.
    $stmt = $db->query("
        SELECT
            c.id,
            c.job_id,
            c.queue_id,
            c.extension,
            c.status,
            c.action_id,
            c.started_at,
            c.ended_at,
            c.result,
            c.reservation_token,
            TIMESTAMPDIFF(SECOND, c.updated_at, NOW()) AS age_seconds,
            j.status AS job_status,
            j.group_id AS job_group_id,
            os.state AS operator_state,
            os.extension AS operator_extension,
            os.job_id AS operator_job_id,
            os.queue_id AS operator_queue_id,
            os.reservation_token AS operator_reservation_token,
            mq.is_managed,
            pc.result AS pending_result,
            CASE WHEN pc.call_id IS NULL THEN 0 ELSE 1 END AS pending_count
        FROM dialup_calls c
        LEFT JOIN dialup_jobs j
            ON j.id = c.job_id
           AND j.group_id = c.queue_id
        LEFT JOIN dialup_operator_state os
            ON os.extension = c.extension
           AND os.job_id = c.job_id
           AND os.queue_id = c.queue_id
           AND os.reservation_token = c.reservation_token
        LEFT JOIN dialup_managed_queues mq
            ON mq.queue_id = c.queue_id
        LEFT JOIN dialup_pending_completions pc
            ON pc.call_id = c.id
        WHERE c.status IN (
            'originating',
            'ringing',
            'client_answered',
            'agent_connected'
        )
          AND c.updated_at <= DATE_SUB(
              NOW(), INTERVAL 180 SECOND
          )
        ORDER BY c.updated_at ASC, c.id ASC
        LIMIT 20
    ");

    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "Candidates: " . count($candidates) . "\n";

    if (!$candidates) {
        echo "NO POST-ORIGINATE RECOVERY CANDIDATES\n";
        echo "DRY RUN COMPLETE - NO CHANGES\n";
        exit(0);
    }

    // Fresh Asterisk channel snapshot. Fail closed on errors.
    $ami = null;
    $started = microtime(true);

    try {
        $ami = new DialupAmiClient();
        $channels = $ami->coreShowChannels();
    } finally {
        if ($ami !== null) {
            $ami->close();
        }
    }

    $snapshotSeconds = microtime(true) - $started;

    if (
        $snapshotSeconds > 5.0 ||
        !is_array($channels)
    ) {
        throw new RuntimeException(
            'AMI snapshot unavailable or too slow'
        );
    }

    foreach ($channels as $channel) {
        if (
            !is_array($channel) ||
            (
                empty($channel['Uniqueid']) &&
                empty($channel['Linkedid'])
            )
        ) {
            throw new RuntimeException('Invalid AMI channel data');
        }
    }

    echo "AMI channels observed: " . count($channels) . "\n";

    $databaseNow = (string)$db->query(
        'SELECT NOW()'
    )->fetchColumn();

    echo "Database time: {$databaseNow}\n";

    foreach ($candidates as $call) {
        $callId = (int)$call['id'];

        $channelState = dialupDetectCallState(
            $callId,
            (string)$call['status'],
            $channels
        );

        $data = $readEvidence($callId);
        $evidence = $data['evidence'];

        $assessment = dialupAssessPostOriginateSafety(
            $call,
            $evidence,
            $channelState,
            $databaseNow
        );

        echo json_encode([
            'call_id' => $callId,
            'job_id' => $call['job_id'],
            'queue_id' => $call['queue_id'],
            'call_status' => $call['status'],
            'job_status' => $call['job_status'],
            'operator_state' => $call['operator_state'],
            'age_seconds' => $call['age_seconds'],
            'pending_count' => $call['pending_count'],
            'channel_state' => $channelState,
            'cdr_rows' => $data['cdr_count'],
            'cel_rows' => $data['cel_count'],
            'classification' => $evidence['classification'],
            'decision' => $assessment['decision'],
            'proposed_result' => $assessment['result'] ?? null,
            'terminal_time' => $assessment['ended_at'] ?? null,
            'reasons' => $assessment['reasons']
        ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
    echo "DRY RUN COMPLETE - NO CHANGES\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        "RECOVERY CHECK FAILED: " . $e->getMessage() . "\n"
    );
    exit(1);
}