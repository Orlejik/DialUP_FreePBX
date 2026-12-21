<?php
// Dial Up Stale Call Detector V01
// READ ONLY: no database updates, no Originate.

if ($argc !== 2 || $argv[1] !== '--dry-run') {
    fwrite(STDERR, "Usage: php stale_call_detector_v01.php --dry-run\n");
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
        TIMESTAMPDIFF(
            SECOND,
            COALESCE(c.updated_at, c.created_at),
            NOW()
        ) AS age_seconds,
        j.status AS job_status,
        os.state AS operator_state,
        pc.result AS pending_result,
        pc.applied_at AS pending_applied_at
    FROM dialup_calls c
    LEFT JOIN dialup_jobs j
        ON j.id = c.job_id
    LEFT JOIN dialup_operator_state os
        ON os.extension = c.extension
       AND os.job_id = c.job_id
       AND os.reservation_token = c.reservation_token
    LEFT JOIN dialup_pending_completions pc
        ON pc.call_id = c.id
    WHERE c.status IN (
        'reserved',
        'originating',
        'ringing',
        'client_answered',
        'agent_connected'
    )
    ORDER BY c.updated_at ASC
    LIMIT 200
";

$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

echo "DIAL UP STALE CALL DETECTOR V01\n";
echo "Mode: READ ONLY\n";
echo "Threshold: 180 seconds\n";
echo "Unfinished calls: " . count($rows) . "\n";

if (!$rows) {
    echo "NO UNFINISHED CALLS\n";
    exit(0);
}

// Fail closed if AMI is unavailable.
$ami = new DialupAmiClient();

try {
    $channels = $ami->coreShowChannels();
} finally {
    $ami->close();
}

$assessments = dialupAssessRecovery($db, $channels);
$assessmentMap = [];

foreach ($assessments as $assessment) {
    $assessmentMap[(int)$assessment['call_id']] = $assessment;
}

foreach ($rows as $row) {
    $callId = (int)$row['id'];
    $age = max(0, (int)$row['age_seconds']);
    $assessment = $assessmentMap[$callId] ?? null;

    $decision = dialupClassifyStaleCall($row, $assessment, 180);

    echo json_encode([
        'call_id' => $callId,
        'job_id' => (int)$row['job_id'],
        'queue_id' => (int)$row['queue_id'],
        'call_status' => $row['status'],
        'job_status' => $row['job_status'],
        'operator_state' => $row['operator_state'],
        'age_seconds' => $age,
        'action_prepared' => $row['action_id'] !== null,
        'pending_result' => $row['pending_result'],
        'decision' => $decision
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

echo "DRY RUN COMPLETE - NO CHANGES MADE\n";
