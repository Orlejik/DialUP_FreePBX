<?php

require_once '/opt/dialup/pending_apply.php';

// Dial Up Live Test Controller.
// Executes at most one Originate per invocation.

function dialupLiveTest(
    PDO $db,
    DialupAmiClient $ami,
    array $job,
    string $extension
): array {
    $jobId = (int)$job['id'];

    $reservation = dialupReserve($db, $jobId, $extension);

    if (!$reservation['success']) {
        return $reservation;
    }

    $callId = (int)$reservation['call_id'];
    $token = $reservation['reservation_token'];

    try {
        $actionId = dialupPrepareOriginate($db, $callId, $token);

        if (!dialupMarkOriginateDispatch($db, $callId, $token)) {
            throw new RuntimeException('Cannot mark Originate dispatch');
        }

        $response = $ami->originateClient(
            $job['phone'],
            $extension,
            $job['event_id'],
            $jobId,
            $callId
        );

        if (($response['Response'] ?? '') === 'Success') {
            if (!dialupOriginateAccepted($db, $callId, $token)) {
                throw new RuntimeException('Cannot confirm Originate acceptance');
            }

            $pendingStatus = 'not_checked';

            try {
                $pendingDecision = dialupApplyPendingCompletion(
                    $db,
                    $callId
                );

                $pendingStatus = (string)$pendingDecision['status'];

            } catch (Throwable $pendingError) {
                $pendingStatus = 'recovery_required';

                error_log(
                    'DialUp pending completion ERROR: call=' .
                    $callId . ' error=' . $pendingError->getMessage()
                );
            }

            return [
                'success' => true,
                'call_id' => $callId,
                'action_id' => $actionId,
                'status' => 'originate_accepted',
                'pending_completion' => $pendingStatus
            ];
        }

        if (($response['Response'] ?? '') === 'Error') {
            if (!dialupOriginateRejected($db, $callId, $token)) {
                throw new RuntimeException('Cannot process Originate rejection');
            }

            return [
                'success' => false,
                'call_id' => $callId,
                'reason' => 'originate_rejected'
            ];
        }

        throw new RuntimeException('Unexpected AMI Originate response');

    } catch (Throwable $e) {
        error_log(
            'Dial Up call ' . $callId .
            ' requires reconciliation: ' . $e->getMessage()
        );

        return [
            'success' => false,
            'call_id' => $callId,
            'reason' => 'originate_state_uncertain'
        ];
    }
}
