<?php

// Dial Up Call Reconciliation v0.1
// Read-only diagnostic mode.

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/reconciliation_logic.php';
require_once '/opt/dialup/bridge_reconciliation.php';
require_once '/opt/dialup/conversation_detector.php';

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    $argv[1] !== '--dry-run') {
    fwrite(STDERR, "Usage: php reconciliation.php --dry-run\n");
    exit(1);
}

$db = FreePBX::Database();

$stmt = $db->query("
    SELECT id, job_id, queue_id, extension,
           status, started_at, action_id
    FROM dialup_calls
    WHERE status IN (
        'reserved',
        'originating',
        'ringing',
        'client_answered',
        'agent_connected'
    )
    ORDER BY id
");

$calls = $stmt->fetchAll(PDO::FETCH_ASSOC);

$ami = new DialupAmiClient();

try {
    $channels = $ami->coreShowChannels();
} finally {
    $ami->close();
}

echo "DIAL UP RECONCILIATION - DRY RUN\n";
echo "Unfinished calls: " . count($calls) . PHP_EOL;
echo "Asterisk channels: " . count($channels) . PHP_EOL;

foreach ($calls as $call) {
    $callId = (int)$call['id'];
    $matched = [];

    foreach ($channels as $channel) {
        $uniqueId = (string)($channel['Uniqueid'] ?? '');
        $linkedId = (string)($channel['Linkedid'] ?? '');

        $expected = [
            "dialup-{$callId}-a",
            "dialup-{$callId}-b"
        ];

        if (in_array($uniqueId, $expected, true) ||
            in_array($linkedId, $expected, true)) {
            $matched[] = $channel['Channel'] ?? $uniqueId;
        }
    }

    $state = dialupDetectCallState(
        $callId,
        (string)$call['status'],
        $channels
    );
    $bridgeInfo = dialupInspectActiveBridges($callId, $channels);

    $conversationInfo = dialupDetectConversation(
        $callId,
        (string)$call['extension'],
        $channels
    );

    $agentChannels = [];

    foreach ($bridgeInfo['channels'] as $channelInfo) {
        if (strpos(
            $channelInfo['channel'],
            'SIP/' . $call['extension'] . '-'
        ) === 0) {
            $agentChannels[] = $channelInfo['channel'];
        }
    }

    echo json_encode([
        'call_id' => $callId,
        'job_id' => $call['job_id'],
        'extension' => $call['extension'],
        'db_status' => $call['status'],
        'reconciliation_state' => $state,
        'matched_channels' => $matched,
        'active_channel_count' => $bridgeInfo['matched_channels'],
        'channel_details' => $bridgeInfo['channels'],
        'shared_bridges' => $bridgeInfo['shared_bridges'],
        'agent_channels' => $agentChannels,
        'conversation_state' => $conversationInfo['state'],
        'conversation_details' => $conversationInfo
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

echo "Dry run complete. No database changes.\n";
