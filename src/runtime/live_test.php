<?php

require_once '/opt/dialup/pending_apply.php';
require_once '/opt/dialup/pre_originate_cancel_v01.php';

// Dial Up Live Test Controller.
// Executes at most one Originate per invocation.

function dialupLiveTest(
    PDO $db,
    DialupAmiClient $ami,
    array $job,
    string $extension
): array {
    $jobId = (int)$job['id'];

    // Fail closed before any reservation, attempt increment or Originate.
    try {
        if (!$ami->sipPeerAvailable($extension)) {
            return [
                'success' => false,
                'reason' => 'operator_unavailable',
                'extension' => $extension
            ];
        }
    } catch (Throwable $e) {
        error_log(
            'DialUp SIP availability check failed: extension=' .
            $extension . ' error=' . $e->getMessage()
        );

        return [
            'success' => false,
            'reason' => 'operator_unavailable',
            'extension' => $extension
        ];
    }

    $reservation = dialupReserve($db, $jobId, $extension);

    if (!$reservation['success']) {
        return $reservation;
    }

    $callId = (int)$reservation['call_id'];
    $token = $reservation['reservation_token'];

    try {
        $actionId = dialupPrepareOriginate($db, $callId, $token);

        // DIALUP_PRE_ORIGINATE_SIP_RECHECK_V01
        // Recheck immediately before dispatch.
        // No client Originate if the operator is unavailable.
        $sipAvailable = false;

        try {
            $sipAvailable = $ami->sipPeerAvailable($extension);
        } catch (Throwable $sipError) {
            error_log(
                'DialUp pre-originate SIP recheck failed: call=' .
                $callId . ' extension=' . $extension .
                ' error=' . $sipError->getMessage()
            );
        }

        if (!$sipAvailable) {
            if (!dialupCancelBeforeOriginate($db, $callId, $token)) {
                throw new RuntimeException(
                    'Pre-originate reservation cancellation conflict'
                );
            }

            return [
                'success' => false,
                'call_id' => $callId,
                'reason' => 'operator_unavailable',
                'extension' => $extension,
                'reservation_released' => true
            ];
        }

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
