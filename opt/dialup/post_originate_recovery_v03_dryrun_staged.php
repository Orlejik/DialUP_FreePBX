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
            j.status AS job_status,
            os.state AS operator_state,
            mq.is_managed,
            pc.result AS pending_result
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

    foreach ($candidates as $call) {
        $callId = (int)$call['id'];
        $reasons = [];

        $channelState = dialupDetectCallState(
            $callId,
            (string)$call['status'],
            $channels
        );

        if ($channelState !==
            'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW') {
            $reasons[] = 'asterisk_channels_or_state';
        }

        if ((int)$call['is_managed'] !== 1) {
            $reasons[] = 'queue_not_managed';
        }

        if ($call['job_status'] !== 'calling') {
            $reasons[] = 'job_state_mismatch';
        }

        if ($call['operator_state'] !== 'calling') {
            $reasons[] = 'operator_state_mismatch';
        }

        if ($call['action_id'] !== "dialup-call-{$callId}") {
            $reasons[] = 'action_id_mismatch';
        }

        if (
            $call['started_at'] === null ||
            $call['ended_at'] !== null ||
            $call['result'] !== null
        ) {
            $reasons[] = 'call_lifecycle_mismatch';
        }

        if (
            !preg_match(
                '/^[a-f0-9]{32}$/D',
                (string)$call['reservation_token']
            )
        ) {
            $reasons[] = 'reservation_token_invalid';
        }

        if ($call['pending_result'] !== null) {
            $reasons[] = 'pending_completion_exists';
        }

        $data = $readEvidence($callId);
        $evidence = $data['evidence'];

        if (!in_array(
            $evidence['classification'],
            ['EVIDENCE_BUSY', 'EVIDENCE_NO_ANSWER'],
            true
        )) {
            $reasons[] = 'evidence_not_conclusive';
        }

        if (
            isset($evidence['ended_at']) &&
            $call['started_at'] !== null &&
            $evidence['ended_at'] < $call['started_at']
        ) {
            $reasons[] = 'terminal_time_before_start';
        }

        $decision = empty($reasons)
            ? 'EVIDENCE_READY_REQUIRES_LOCKED_RECHECK'
            : 'REQUIRES_REVIEW';

        echo json_encode([
            'call_id' => $callId,
            'job_id' => $call['job_id'],
            'queue_id' => $call['queue_id'],
            'call_status' => $call['status'],
            'channel_state' => $channelState,
            'classification' => $evidence['classification'],
            'terminal_time' => $evidence['ended_at'] ?? null,
            'decision' => $decision,
            'reasons' => $reasons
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