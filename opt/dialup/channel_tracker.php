<?php

// Dial Up Channel Tracker v0.2
// In-memory event correlation only. No database writes.

class DialupChannelTracker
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

            if (isset($this->channelToCall[$id])) {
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
                'originate_response' => null
            ];
        }

        foreach ([$uniqueId, $linkedId, $destId] as $id) {
            if ($id !== '') {
                $this->channelToCall[$id] = $callId;
            }
        }

        if ($name === 'Newchannel' && $uniqueId !== '') {
            $this->calls[$callId]['channels'][$uniqueId] = true;
        }

        if ($name === 'Hangup' && $uniqueId !== '') {
            unset($this->calls[$callId]['channels'][$uniqueId]);
        }

        if ($name === 'OriginateResponse') {
            $this->calls[$callId]['originate_response'] =
                (string)($event['Response'] ?? '');
        }

        return [
            'matched' => true,
            'call_id' => $callId,
            'event' => $name,
            'active_channels' => count($this->calls[$callId]['channels']),
            'originate_response' =>
                $this->calls[$callId]['originate_response'],
            'completion_confirmed' => false
        ];
    }
}
