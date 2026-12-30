<?php

// Dial Up Conversation Detector v0.1
// Read-only analysis. No SQL or AMI actions.

function dialupDetectConversation(
    int $callId,
    string $extension,
    array $channels
): array {
    if ($callId <= 0 ||
        !preg_match('/^[0-9]{2,20}$/D', $extension)) {
        throw new InvalidArgumentException('Invalid call or extension');
    }

    $roots = [
        "dialup-{$callId}-a",
        "dialup-{$callId}-b"
    ];

    $matched = [];

    foreach ($channels as $channel) {
        $uniqueId = (string)($channel['Uniqueid'] ?? '');
        $linkedId = (string)($channel['Linkedid'] ?? '');

        if (!in_array($uniqueId, $roots, true) &&
            !in_array($linkedId, $roots, true)) {
            continue;
        }

        $matched[] = $channel;
    }

    $agentPrefix = 'SIP/' . $extension . '-';

    foreach ($matched as $agent) {
        $agentName = (string)($agent['Channel'] ?? '');
        $bridgeId = (string)($agent['BridgeId'] ?? '');

        if (strpos($agentName, $agentPrefix) !== 0 ||
            ($agent['ChannelStateDesc'] ?? '') !== 'Up' ||
            $bridgeId === '') {
            continue;
        }

        foreach ($matched as $client) {
            $clientName = (string)($client['Channel'] ?? '');

            if ($clientName === $agentName ||
                strpos($clientName, 'SIP/') !== 0 ||
                strpos($clientName, $agentPrefix) === 0 ||
                ($client['ChannelStateDesc'] ?? '') !== 'Up' ||
                ($client['BridgeId'] ?? '') !== $bridgeId) {
                continue;
            }

            return [
                'state' => 'CLIENT_AGENT_BRIDGED',
                'agent_channel' => $agentName,
                'client_channel' => $clientName,
                'bridge_id' => $bridgeId
            ];
        }
    }

    return [
        'state' => 'CONVERSATION_NOT_CONFIRMED',
        'matched_channels' => count($matched)
    ];
}
