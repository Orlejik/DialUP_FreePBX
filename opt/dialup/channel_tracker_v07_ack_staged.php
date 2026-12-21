<?php

// Dial Up Channel Tracker v0.3
// In-memory AMI event correlation. No database writes.

class DialupChannelTrackerV04
{
    private $calls = [];
    private $channelToCall = [];

    public function process(array $event): array
    {
        $name = (string)($event['Event'] ?? '');
        $uniqueId = (string)($event['Uniqueid'] ?? '');
        $linkedId = (string)($event['Linkedid'] ?? '');
        $destId = (string)($event['DestUniqueid'] ?? '');
        $actionId = (string)($event['ActionID'] ?? '');

        $callId = null;

        foreach ([$uniqueId, $linkedId, $destId] as $id) {
            if (preg_match('/^dialup-([0-9]+)-[ab]$/D', $id, $m)) {
                $callId = (int)$m[1];
                break;
            }

            if ($id !== '' && isset($this->channelToCall[$id])) {
                $callId = $this->channelToCall[$id];
                break;
            }
        }

        if ($callId === null &&
            preg_match('/^dialup-call-([0-9]+)$/D', $actionId, $m)) {
            $callId = (int)$m[1];
        }

        if ($callId === null || $callId <= 0) {
            return ['matched' => false];
        }

        if (!isset($this->calls[$callId])) {
            $this->calls[$callId] = [
                'channels' => [],
                'seen_roots' => [],
                'originate_response' => null,
                'client_status' => null,
                'agent_status' => null,
                'completion_emitted' => false,
                'pending_result' => null,
                'client_answer_emitted' => false,
                'agent_connect_emitted' => false
            ];
        }

        $call =& $this->calls[$callId];

        foreach ([$uniqueId, $linkedId, $destId] as $id) {
            if ($id !== '') {
                $this->channelToCall[$id] = $callId;
            }
        }

        if ($name === 'Newchannel' && $uniqueId !== '') {
            $call['channels'][$uniqueId] = true;

            if ($uniqueId === "dialup-{$callId}-a" ||
                $uniqueId === "dialup-{$callId}-b") {
                $call['seen_roots'][$uniqueId] = true;
            }
        }

        if ($name === 'DialEnd') {
            $source = (string)($event['Channel'] ?? '');
            $dialStatus = strtoupper(
                (string)($event['DialStatus'] ?? '')
            );

            if ($dialStatus !== '') {
                if ($uniqueId === "dialup-{$callId}-b" &&
                    strpos($source, 'Local/') === 0) {
                    $call['client_status'] = $dialStatus;
                }

                if ($uniqueId === "dialup-{$callId}-a" &&
                    strpos($source, 'Local/') === 0) {
                    $call['agent_status'] = $dialStatus;
                }
            }
        }

        if ($name === 'OriginateResponse') {
            $call['originate_response'] =
                (string)($event['Response'] ?? '');
        }

        if ($name === 'Hangup' && $uniqueId !== '') {
            unset($call['channels'][$uniqueId]);
        }

        $clientAnsweredNow = false;
        $agentConnectedNow = false;

        if ($call['client_status'] === 'ANSWER' &&
            !$call['client_answer_emitted']) {
            $call['client_answer_emitted'] = true;
            $clientAnsweredNow = true;
        }

        if ($call['agent_status'] === 'ANSWER' &&
            $call['client_status'] === 'ANSWER' &&
            !$call['agent_connect_emitted']) {
            $call['agent_connect_emitted'] = true;
            $agentConnectedNow = true;
        }

        $result = null;

        if ($call['client_status'] === 'ANSWER') {
            if ($call['agent_status'] === 'ANSWER') {
                $result = 'completed';
            } elseif ($call['agent_status'] !== null) {
                $result = 'agent_no_answer';
            }
        } elseif ($call['client_status'] === 'BUSY') {
            $result = 'busy';
        } elseif ($call['client_status'] !== null) {
            $result = 'no_answer';
        }

        $allChannelsEnded =
            count($call['channels']) === 0 &&
            isset($call['seen_roots']["dialup-{$callId}-a"]) &&
            isset($call['seen_roots']["dialup-{$callId}-b"]);

        // A failed Originate may represent a completed dial attempt.
        // Accept only known terminal client DialEnd statuses.
        $knownClientFailure =
            $call['originate_response'] === 'Failure' &&
            in_array($call['client_status'], [
                'BUSY',
                'NOANSWER',
                'CANCEL'
            ], true);

        // Complete on the last Hangup OR a late OriginateResponse.
        // All terminal-state and channel checks remain mandatory.
        $completionConfirmed =
            in_array($name, ['Hangup', 'OriginateResponse'], true) &&
            $allChannelsEnded &&
            $result !== null &&
            (
                $call['originate_response'] === 'Success' ||
                $knownClientFailure
            ) &&
            !$call['completion_emitted'];

        if ($completionConfirmed) {
            // Keep completion unacknowledged until durable storage succeeds.
            $call['pending_result'] = $result;
        }

        return [
            'matched' => true,
            'call_id' => $callId,
            'event' => $name,
            'active_channels' => count($call['channels']),
            'client_status' => $call['client_status'],
            'agent_status' => $call['agent_status'],
            'result' => $result,
            'completion_confirmed' => $completionConfirmed,
            'client_answered_now' => $clientAnsweredNow,
            'agent_connected_now' => $agentConnectedNow
        ];
    }

    public function getUnacknowledgedCompletions(): array
    {
        $pending = [];

        foreach ($this->calls as $callId => $call) {
            if (
                !$call['completion_emitted'] &&
                $call['pending_result'] !== null
            ) {
                $pending[] = [
                    'call_id' => (int)$callId,
                    'result' => (string)$call['pending_result']
                ];
            }
        }

        return $pending;
    }

    public function acknowledgeCompletion(
        int $callId,
        string $result
    ): bool {
        if (
            !isset($this->calls[$callId]) ||
            $this->calls[$callId]['completion_emitted'] ||
            $this->calls[$callId]['pending_result'] !== $result
        ) {
            return false;
        }

        $this->calls[$callId]['completion_emitted'] = true;

        return true;
    }
}
