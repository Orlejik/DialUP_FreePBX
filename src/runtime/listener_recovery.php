<?php

require_once '/opt/dialup/reconciliation_logic.php';
require_once '/opt/dialup/bridge_reconciliation.php';
require_once '/opt/dialup/conversation_detector.php';

// Read-only recovery assessment.
// No database changes and no Originate.

function dialupAssessRecovery(
    PDO $db,
    array $channels
): array {
    $stmt = $db->query("
        SELECT id, job_id, queue_id, extension, status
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
    $results = [];

    foreach ($calls as $call) {
        $callId = (int)$call['id'];

        $state = dialupDetectCallState(
            $callId,
            (string)$call['status'],
            $channels
        );

        $bridges = dialupInspectActiveBridges(
            $callId,
            $channels
        );

        $conversation = dialupDetectConversation(
            $callId,
            (string)$call['extension'],
            $channels
        );

        $results[] = [
            'call_id' => $callId,
            'job_id' => (int)$call['job_id'],
            'extension' => (string)$call['extension'],
            'db_status' => (string)$call['status'],
            'reconciliation_state' => $state,
            'active_channels' => $bridges['matched_channels'],
            'shared_bridges' => count($bridges['shared_bridges']),
            'conversation_state' => $conversation['state'],
            'requires_review' => $state !== 'ACTIVE_CHANNELS_FOUND'
        ];
    }

    return $results;
}
