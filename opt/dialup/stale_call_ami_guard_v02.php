<?php
// Dial Up Stale Call AMI Guard V02
// Production recovery entry point.
// NOT connected to Scheduler or Listener.

require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/stale_call_release_v01.php';

function dialupReleaseStalePreDispatchChecked(
    PDO $db,
    int $callId
): array {
    if ($callId <= 0) {
        throw new InvalidArgumentException('Invalid Call ID');
    }

    if ($db->inTransaction()) {
        throw new RuntimeException('Transaction already active');
    }

    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
        throw new RuntimeException('Production database required');
    }

    // Obtain fresh AMI data before starting the DB transaction.
    $started = microtime(true);
    $ami = null;

    try {
        $ami = new DialupAmiClient();
        $channels = $ami->coreShowChannels();
    } catch (Throwable $e) {
        error_log(
            'DialUp Recovery AMI verification failed: ' .
            $e->getMessage()
        );

        return ['status' => 'ami_unavailable'];
    } finally {
        if ($ami !== null) {
            $ami->close();
        }
    }

    $elapsed = microtime(true) - $started;

    // A slow snapshot is not trusted for recovery.
    if ($elapsed > 5.0) {
        return [
            'status' => 'ami_snapshot_too_slow',
            'elapsed_seconds' => round($elapsed, 3)
        ];
    }

    if (!is_array($channels)) {
        return ['status' => 'invalid_ami_snapshot'];
    }

    foreach ($channels as $channel) {
        if (
            !is_array($channel) ||
            (
                !isset($channel['Uniqueid']) &&
                !isset($channel['Linkedid'])
            )
        ) {
            return ['status' => 'invalid_ami_snapshot'];
        }
    }

    // Transactional function rechecks the locked Call,
    // Job, operator reservation and pending completion.
    return dialupReleaseStalePreDispatch(
        $db,
        $callId,
        $channels
    );
}
