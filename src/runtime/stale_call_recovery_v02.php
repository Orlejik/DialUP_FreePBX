<?php
// Dial Up Stale Call Recovery V02
// Phase 1: read-only candidate validation.
// No DB writes, no Originate, no operator release.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    $argv[1] !== '--dry-run') {
    fwrite(STDERR, "Only --dry-run is supported\n");
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/listener_recovery.php';
require_once '/opt/dialup/stale_call_policy_v01.php';

$db = FreePBX::Database();

if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
    throw new RuntimeException('Unexpected database');
}

$sql = "
    SELECT
        c.id,
        c.job_id,
        c.queue_id,
        c.extension,
        c.status,
        c.action_id,
        c.started_at,
        c.call_id,
        c.reservation_token,
        TIMESTAMPDIFF(
            SECOND,
            c.updated_at,
            NOW()
        ) AS age_seconds,
        j.status AS job_status,
        os.state AS operator_state,
        pc.result AS pending_result,
        pc.applied_at AS pending_applied_at
    FROM dialup_calls c
    LEFT JOIN dialup_jobs j
        ON j.id = c.job_id
       AND j.group_id = c.queue_id
    LEFT JOIN dialup_operator_state os
        ON os.extension = c.extension
       AND os.job_id = c.job_id
       AND os.queue_id = c.queue_id
       AND os.reservation_token = c.reservation_token
    LEFT JOIN dialup_pending_completions pc
        ON pc.call_id = c.id
    WHERE c.status = 'reserved'
      AND c.action_id IS NULL
      AND c.started_at IS NULL
      AND c.call_id IS NULL
      AND c.updated_at <= DATE_SUB(
          NOW(), INTERVAL 180 SECOND
      )
    ORDER BY c.updated_at ASC
    LIMIT 100
";

$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

echo "DIAL UP STALE CALL RECOVERY V02\n";
echo "Mode: READ ONLY\n";
echo "Pre-dispatch candidates: " . count($rows) . "\n";

if (!$rows) {
    echo "NO RECOVERY CANDIDATES\n";
    echo "DRY RUN COMPLETE - NO CHANGES MADE\n";
    exit(0);
}

// AMI must be available before classifying candidates.
// Any AMI failure blocks recovery assessment.
try {
    $ami = new DialupAmiClient();

    try {
        $channels = $ami->coreShowChannels();
    } finally {
        $ami->close();
    }
} catch (Throwable $e) {
    fwrite(STDERR, "AMI unavailable; recovery blocked\n");
    exit(1);
}

$assessments = dialupAssessRecovery($db, $channels);
$map = [];

foreach ($assessments as $assessment) {
    $map[(int)$assessment['call_id']] = $assessment;
}

$eligible = 0;
$review = 0;

foreach ($rows as $row) {
    $callId = (int)$row['id'];

    $decision = dialupClassifyStaleCall(
        $row,
        $map[$callId] ?? null,
        180
    );

    // Additional fail-closed checks.
    if (
        $row['action_id'] !== null ||
        $row['started_at'] !== null ||
        $row['call_id'] !== null ||
        $row['pending_result'] !== null
    ) {
        $decision = 'REQUIRES_REVIEW';
    }

    if ($decision === 'PRE_DISPATCH_REVIEW_CANDIDATE') {
        $eligible++;
    } else {
        $review++;
    }

    echo json_encode([
        'call_id' => $callId,
        'job_id' => (int)$row['job_id'],
        'queue_id' => (int)$row['queue_id'],
        'age_seconds' => (int)$row['age_seconds'],
        'job_status' => $row['job_status'],
        'operator_state' => $row['operator_state'],
        'decision' => $decision
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

echo "Pre-dispatch review candidates: {$eligible}\n";
echo "Other review required: {$review}\n";
echo "DRY RUN COMPLETE - NO CHANGES MADE\n";
