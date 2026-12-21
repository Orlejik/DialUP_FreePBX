<?php

require_once '/opt/dialup/channel_tracker_v07_ack_staged.php';
require_once '/opt/dialup/listener_completion_ack_v01_staged.php';
require_once '/opt/dialup/progress_handler.php';
require_once '/opt/dialup/completion_handler.php';
require_once '/opt/dialup/pending_completion.php';
require_once '/opt/dialup/pending_apply.php';
require_once '/opt/dialup/live_call_guard.php';
require_once '/opt/dialup/managed_call_guard_v01.php';
require_once '/opt/dialup/pending_recovery_v01.php';
require_once '/opt/dialup/listener_heartbeat_v01.php';
require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/listener_recovery.php';
// Dial Up AMI Event Listener v0.1
// Read-only diagnostic mode. No DB writes, no Originate.

$liveCompletionCallId = null;
$liveCompletionJobId = null;

if (PHP_SAPI === 'cli' && $argc === 3 &&
    preg_match(
        '/^--live-completion-call=([1-9][0-9]*)$/D',
        $argv[1],
        $callMatches
    ) &&
    preg_match(
        '/^--job-id=([1-9][0-9]*)$/D',
        $argv[2],
        $jobMatches
    )) {
    $liveCompletionCallId = (int)$callMatches[1];
    $liveCompletionJobId = (int)$jobMatches[1];
}

$validLegacyMode = PHP_SAPI === 'cli' &&
    $argc === 2 &&
    in_array($argv[1], [
        '--observe',
        '--test-reconnect',
        '--write-progress'
    ], true);

$managedQueueMode = PHP_SAPI === 'cli' &&
    $argc === 2 &&
    $argv[1] === '--managed-queues';

$validLiveMode = PHP_SAPI === 'cli' &&
    $argc === 3 &&
    $liveCompletionCallId !== null &&
    $liveCompletionJobId !== null;

if (!$validLegacyMode && !$validLiveMode && !$managedQueueMode) {
    fwrite(
        STDERR,
        "Usage: php ami_listener_v05.php --observe|--test-reconnect|--write-progress\n" .
        "   or: php ami_listener_v05.php --live-completion-call=ID --job-id=ID\n"
    );
    exit(1);
}
$lockFile = '/var/run/dialup-ami-listener.lock';
$lockHandle = fopen($lockFile, 'c');

if ($lockHandle === false ||
    !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another Dial Up Listener is already running.\n");
    exit(1);
}

echo "Dial Up Listener process lock acquired.\n";
$config = parse_ini_file('/etc/dialup/ami.ini');

if (!$config || !isset(
    $config['host'],
    $config['port'],
    $config['username'],
    $config['secret']
)) {
    throw new RuntimeException('Invalid AMI configuration');
}

$testReconnect = $argv[1] === '--test-reconnect';
$writeProgress = $argv[1] === '--write-progress';
$connectionNumber = 0;

while (true) {
    try {

$socket = @fsockopen(
    $config['host'],
    (int)$config['port'],
    $errno,
    $errstr,
    5
);

if (!$socket) {
    throw new RuntimeException("AMI connection failed: $errstr");
}

stream_set_timeout($socket, 1);

$banner = fgets($socket);

if ($banner === false ||
    strpos($banner, 'Asterisk Call Manager/') !== 0) {
    fclose($socket);
    throw new RuntimeException('Invalid AMI banner');
}

$request =
    "Action: Login\r\n" .
    "ActionID: dialup-listener-login\r\n" .
    "Username: {$config['username']}\r\n" .
    "Secret: {$config['secret']}\r\n" .
    "Events: call\r\n\r\n";

fwrite($socket, $request);

$tracker = new DialupChannelTrackerV04();

$lastAckRetry = time();

$persistTrackerCompletion = function (
    int $callId,
    string $result
) use ($managedQueueMode): array {

    if (!$managedQueueMode) {
        throw new RuntimeException(
            'ACK persistence requires managed queue mode'
        );
    }

    $db = FreePBX::Database();

    if (!dialupIsManagedCall($db, $callId)) {
        throw new RuntimeException(
            "Managed completion guard rejected call {$callId}"
        );
    }

    $stmt = $db->prepare("
        SELECT reservation_token
        FROM dialup_calls
        WHERE id = ?
    ");

    $stmt->execute([$callId]);
    $token = $stmt->fetchColumn();

    if (!is_string($token) || $token === '') {
        throw new RuntimeException(
            "Missing reservation token for call {$callId}"
        );
    }

    return dialupRecordPendingCompletion(
        $db,
        $callId,
        $token,
        $result
    );
};

$applyTrackerCompletion = function (int $callId): array {
    return dialupApplyPendingCompletion(
        FreePBX::Database(),
        $callId
    );
};

$flushTrackerCompletions = function () use (
    $tracker,
    $persistTrackerCompletion,
    $applyTrackerCompletion
): void {

    try {
        $rows = dialupFlushTrackerCompletions(
            $tracker,
            $persistTrackerCompletion,
            $applyTrackerCompletion
        );

        foreach ($rows as $row) {
            echo "TRACKER ACK: " .
                json_encode(
                    $row,
                    JSON_UNESCAPED_SLASHES
                ) . PHP_EOL;

            if (($row['status'] ?? '') === 'retry_required') {
                error_log(
                    'DialUp completion persistence retry required: call=' .
                    ($row['call_id'] ?? 'unknown')
                );
            }

            if (isset($row['apply_error'])) {
                error_log(
                    'DialUp completion apply deferred: call=' .
                    ($row['call_id'] ?? 'unknown') .
                    ' error=' . $row['apply_error']
                );
            }
        }

    } catch (Throwable $e) {
        error_log(
            'DialUp Tracker ACK flush ERROR: ' .
            $e->getMessage()
        );
    }
};
// Continuous observation; reconnect logic will be added separately.
$packet = [];
$authenticated = false;
$lastPing = time();
$pendingPing = null;
$pingSentAt = null;
$lastPendingRecovery = time();

echo "Dial Up AMI listener v0.6: continuous observation\n";

while (!feof($socket)) {

    // Retry unacknowledged completions every 10 seconds.
    if ($authenticated &&
        $managedQueueMode &&
        time() - $lastAckRetry >= 10) {

        $lastAckRetry = time();
        $flushTrackerCompletions();
    }
    if ($authenticated && $managedQueueMode &&
        time() - $lastPendingRecovery >= 30) {

        $lastPendingRecovery = time();

        try {
            $recovered = dialupRecoverPendingCompletions(
                FreePBX::Database()
            );

            foreach ($recovered as $result) {
                echo "PERIODIC RECOVERY: " .
                    json_encode(
                        $result,
                        JSON_UNESCAPED_SLASHES
                    ) . PHP_EOL;
            }
        } catch (Throwable $e) {
            error_log(
                "DialUp periodic recovery ERROR: " .
                $e->getMessage()
            );
        }
    }

    if ($authenticated) {
        if ($pendingPing !== null &&
            time() - $pingSentAt >= 10) {
            echo "AMI Ping timeout. Reconnecting...\n";
            break;
        }

        if ($pendingPing === null &&
            time() - $lastPing >= 30) {
            $pendingPing = 'dialup-ping-' . time();
            $pingSentAt = time();
            $request = "Action: Ping\r\n" .
                "ActionID: {$pendingPing}\r\n\r\n";

            if (@fwrite($socket, $request) === false) {
                echo "AMI Ping send failed.\n";
                break;
            }

            $lastPing = time();
        }
    }
    $line = fgets($socket);

    if ($line === false) {
        $meta = stream_get_meta_data($socket);

        if (feof($socket) || empty($meta['timed_out'])) {
            echo "AMI connection lost. Reconnecting...\n";
            break;
        }

        continue;
    }

    $line = rtrim($line, "\r\n");

    if ($line !== '') {
        $pos = strpos($line, ':');

        if ($pos !== false) {
            $packet[substr($line, 0, $pos)] =
                ltrim(substr($line, $pos + 1));
        }

        continue;
    }

    if (!$packet) {
        continue;
    }

if ($pendingPing !== null &&
    ($packet['ActionID'] ?? '') === $pendingPing) {
    if (($packet['Response'] ?? '') === 'Success' &&
        ($packet['Ping'] ?? '') === 'Pong') {
        echo "AMI Pong received: {$pendingPing}\n";

        if ($managedQueueMode) {
            try {
                dialupWriteListenerHeartbeat('managed-queues');
            } catch (Throwable $heartbeatError) {
                error_log(
                    'DialUp heartbeat ERROR: ' .
                    $heartbeatError->getMessage()
                );
            }
        }

            if ($testReconnect && $connectionNumber === 2) {
                echo "RECONNECT TEST PASSED\n";
                fclose($socket);
                exit(0);
            }
        $pendingPing = null;
        $pingSentAt = null;
    } else {
        echo "AMI Ping failed. Reconnecting...\n";
        break;
    }
}
if (($packet['ActionID'] ?? '') === 'dialup-listener-login') {
        if (($packet['Response'] ?? '') !== 'Success') {
            fclose($socket);
            throw new RuntimeException('AMI listener authentication failed');
        }

        $authenticated = true;
        $connectionNumber++;
        echo "AMI authentication successful\n";

        if (!$testReconnect) {
            if ($managedQueueMode) {
                try {
                    $pendingRecovery = dialupRecoverPendingCompletions(
                        FreePBX::Database()
                    );

                    foreach ($pendingRecovery as $result) {
                        echo "PENDING RECOVERY: " .
                            json_encode(
                                $result,
                                JSON_UNESCAPED_SLASHES
                            ) . PHP_EOL;
                    }
                } catch (Throwable $e) {
                    error_log(
                        "DialUp pending recovery ERROR: " .
                        $e->getMessage()
                    );
                }
            }

            $recoveryAmi = null;

            try {
                $recoveryAmi = new DialupAmiClient();
                $recoveryChannels = $recoveryAmi->coreShowChannels();

                $recoveryResults = dialupAssessRecovery(
                    FreePBX::Database(),
                    $recoveryChannels
                );

                echo "RECOVERY: unfinished_calls=" .
                    count($recoveryResults) .
                    " asterisk_channels=" .
                    count($recoveryChannels) . PHP_EOL;

                foreach ($recoveryResults as $recoveryResult) {
                    echo "RECOVERY: " .
                        json_encode(
                            $recoveryResult,
                            JSON_UNESCAPED_SLASHES
                        ) . PHP_EOL;
                }
            } catch (Throwable $e) {
                error_log(
                    "DialUp recovery assessment ERROR: " .
                    $e->getMessage()
                );
            } finally {
                if ($recoveryAmi !== null) {
                    $recoveryAmi->close();
                }
            }
        }

        if ($testReconnect && $connectionNumber === 1) {
            echo "TEST: Closing own AMI connection...\n";
            break;
        }

        if ($testReconnect && $connectionNumber === 2) {
            $lastPing = time() - 30;
        }
    }

    if ($authenticated && isset($packet['Event'])) {
        $event = $packet['Event'];

        $tracking = $tracker->process($packet);
        foreach ([
            'client_answered_now' => 'client_answered',
            'agent_connected_now' => 'agent_connected'
        ] as $eventKey => $stage) {
            if (empty($tracking[$eventKey])) {
                continue;
            }

            try {
                $progressCallId = (int)$tracking['call_id'];

                $executeProgress = $writeProgress;

                if ($managedQueueMode) {
                    $executeProgress = dialupIsManagedCall(
                        FreePBX::Database(),
                        $progressCallId
                    );
                }

                if ($liveCompletionCallId !== null) {
                    $executeProgress = false;

                    if ($progressCallId === $liveCompletionCallId) {
                        $executeProgress = dialupIsAllowedLiveCall(
                            FreePBX::Database(),
                            $progressCallId,
                            $liveCompletionJobId
                        );

                        if (!$executeProgress) {
                            error_log(
                                "DialUp LIVE progress blocked: call=" .
                                $progressCallId
                            );
                        }
                    }
                }

                $decision = dialupHandleProgress(
                    FreePBX::Database(),
                    $progressCallId,
                    $stage,
                    $executeProgress
                );

                echo "CALL " . $tracking['call_id'] .
                    ": PROGRESS " . $stage . " " .
                    json_encode($decision) . PHP_EOL;

                if ($executeProgress &&
                    ($decision['status'] ?? '') !== 'updated') {
                    error_log(
                        "DialUp progress not updated: call=" .
                        $tracking['call_id'] .
                        " stage=" . $stage .
                        " decision=" . json_encode($decision)
                    );
                }
            } catch (Throwable $e) {
                error_log(
                    "DialUp progress DB ERROR: call=" .
                    $tracking['call_id'] .
                    " stage=" . $stage .
                    " error=" . $e->getMessage()
                );
            }
        }

        // Managed calls use durable completion ACK.
        // Legacy diagnostic modes retain their existing behavior.
        if ($managedQueueMode &&
            !empty($tracking['completion_confirmed'])) {

            $flushTrackerCompletions();

            // Prevent the old direct-completion path from
            // processing the same event a second time.
            $tracking['completion_confirmed'] = false;
        }

        if (!empty($tracking['completion_confirmed'])) {
            $completionCallId = (int)$tracking['call_id'];
            $isLiveCompletion = false;

            if ($managedQueueMode) {
                try {
                    $isLiveCompletion = dialupIsManagedCall(
                        FreePBX::Database(),
                        $completionCallId
                    );

                    if (!$isLiveCompletion) {
                        error_log(
                            "DialUp managed completion blocked: call=" .
                            $completionCallId
                        );
                    }
                } catch (Throwable $guardError) {
                    error_log(
                        "DialUp managed completion guard ERROR: " .
                        $guardError->getMessage()
                    );
                }
            }

            if ($liveCompletionCallId !== null &&
                $completionCallId === $liveCompletionCallId) {
                try {
                    $isLiveCompletion = dialupIsAllowedLiveCall(
                        FreePBX::Database(),
                        $completionCallId,
                        $liveCompletionJobId
                    );

                    if (!$isLiveCompletion) {
                        error_log(
                            "DialUp LIVE completion blocked: call=" .
                            $completionCallId
                        );
                    }
                } catch (Throwable $guardError) {
                    error_log(
                        "DialUp LIVE completion guard ERROR: " .
                        $guardError->getMessage()
                    );
                }
            }

            try {
                if ($isLiveCompletion) {
                    $db = FreePBX::Database();

                    $stmt = $db->prepare("
                        SELECT reservation_token
                        FROM dialup_calls
                        WHERE id = ?
                    ");
                    $stmt->execute([$completionCallId]);
                    $token = $stmt->fetchColumn();

                    if (!is_string($token) || $token === '') {
                        throw new RuntimeException(
                            'Live completion call not found'
                        );
                    }

                    $record = dialupRecordPendingCompletion(
                        $db,
                        $completionCallId,
                        $token,
                        (string)$tracking['result']
                    );

                    $apply = dialupApplyPendingCompletion(
                        $db,
                        $completionCallId
                    );

                    echo "CALL {$completionCallId}: LIVE COMPLETION " .
                        json_encode([
                            'record' => $record,
                            'apply' => $apply
                        ], JSON_UNESCAPED_SLASHES) . PHP_EOL;

                } else {
                    $decision = dialupHandleCompletion(
                        FreePBX::Database(),
                        $completionCallId,
                        (string)$tracking['result'],
                        false
                    );

                    echo "CALL {$completionCallId}: COMPLETION CHECK " .
                        json_encode(
                            $decision,
                            JSON_UNESCAPED_SLASHES
                        ) . PHP_EOL;
                }

            } catch (Throwable $e) {
                error_log(
                    "DialUp completion DB ERROR: call=" .
                    $completionCallId .
                    " error=" . $e->getMessage()
                );
            }
        }

        if (!empty($tracking['matched'])) {
            echo "TRACKER: call_id=" . $tracking['call_id'] .
                " event=" . $tracking['event'] .
                " active_channels=" . $tracking['active_channels'] .
                "\n";
        }

        $uniqueId = (string)($packet['Uniqueid'] ?? '');
        $linkedId = (string)($packet['Linkedid'] ?? '');
        $actionId = (string)($packet['ActionID'] ?? '');

        // Track channels associated with Dial Up calls.
        // This is diagnostic state held only in listener memory.
        if (!isset($dialupChannelIds)) {
            $dialupChannelIds = [];
        }

        $destUniqueId = (string)($packet['DestUniqueid'] ?? '');

        $isDialup =
            preg_match('/^dialup-[0-9]+-[ab]$/D', $uniqueId) === 1 ||
            preg_match('/^dialup-[0-9]+-[ab]$/D', $linkedId) === 1 ||
            preg_match('/^dialup-call-[0-9]+$/D', $actionId) === 1 ||
            isset($dialupChannelIds[$uniqueId]) ||
            isset($dialupChannelIds[$linkedId]) ||
            isset($dialupChannelIds[$destUniqueId]);

        if ($isDialup) {
            foreach ([$uniqueId, $linkedId, $destUniqueId] as $id) {
                if ($id !== '') {
                    $dialupChannelIds[$id] = true;
                }
            }
        }

        if ($isDialup && in_array($event, [
            'OriginateResponse',
            'Newchannel',
            'DialBegin',
            'DialEnd',
            'Newstate',
            'BridgeEnter',
            'BridgeLeave',
            'Hangup'
        ], true)) {
            echo json_encode([
                'event' => $event,
                'channel' => $packet['Channel'] ?? null,
                'uniqueid' => $packet['Uniqueid'] ?? null,
                'linkedid' => $packet['Linkedid'] ?? null,
                'action_id' => $packet['ActionID'] ?? null,
                'dialstatus' => $packet['DialStatus'] ?? null,
                'channel_state' => $packet['ChannelStateDesc'] ?? null,
                'dest_channel' => $packet['DestChannel'] ?? null,
                'dest_uniqueid' => $packet['DestUniqueid'] ?? null,
                'bridge_uniqueid' => $packet['BridgeUniqueid'] ?? null,
                'cause' => $packet['Cause'] ?? null,
                'cause_text' => $packet['Cause-txt'] ?? null,
                'response' => $packet['Response'] ?? null,
                'reason' => $packet['Reason'] ?? null
            ], JSON_UNESCAPED_SLASHES) . "\n";
        }
    }

    $packet = [];
}

echo "AMI connection closed. Reconnecting in 5 seconds...\n";

    } catch (Throwable $e) {
        fwrite(STDERR, "AMI listener error: " .
            $e->getMessage() . PHP_EOL);
    }

    if (isset($socket) && is_resource($socket)) {
        fclose($socket);
    }

    unset($dialupChannelIds);
    sleep(5);
}
