<?php
// Dial Up Listener Completion ACK V01
// Staged orchestration helper. No direct DB or AMI access.
// PHP 7.4 compatible.

function dialupFlushTrackerCompletions(
    DialupChannelTrackerV04 $tracker,
    callable $persist,
    callable $apply
): array {
    $results = [];

    foreach ($tracker->getUnacknowledgedCompletions() as $item) {
        $callId = (int)$item['call_id'];
        $result = (string)$item['result'];

        $row = [
            'call_id' => $callId,
            'result' => $result
        ];

        try {
            // Persist must durably record or confirm the same result.
            $saved = $persist($callId, $result);

            if (
                !is_array($saved) ||
                ($saved['success'] ?? false) !== true ||
                !in_array(
                    $saved['status'] ?? '',
                    ['recorded', 'already_recorded'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Durable completion storage not confirmed'
                );
            }

            if (!$tracker->acknowledgeCompletion($callId, $result)) {
                throw new RuntimeException(
                    'Tracker acknowledgement rejected'
                );
            }

            $row['status'] = 'acknowledged';
            $row['storage_status'] = $saved['status'];

        } catch (Throwable $e) {
            // Never ACK when durable storage is unconfirmed.
            $row['status'] = 'retry_required';
            $row['error'] = $e->getMessage();
            $results[] = $row;
            continue;
        }

        try {
            // Failure here is handled by existing Pending Recovery.
            $row['apply'] = $apply($callId);

        } catch (Throwable $e) {
            $row['apply_error'] = $e->getMessage();
        }

        $results[] = $row;
    }

    return $results;
}