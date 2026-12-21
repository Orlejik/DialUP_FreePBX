<?php

require_once '/opt/dialup/channel_tracker_v03.php';
require_once '/opt/dialup/completion_handler.php';
// Dial Up AMI Event Listener v0.1
// Read-only diagnostic mode. No DB writes, no Originate.

if (PHP_SAPI !== 'cli' || $argc !== 2 || $argv[1] !== '--observe') {
    fwrite(STDERR, "Usage: php ami_listener.php --observe\n");
    exit(1);
}

$config = parse_ini_file('/etc/dialup/ami.ini');

if (!$config || !isset(
    $config['host'],
    $config['port'],
    $config['username'],
    $config['secret']
)) {
    throw new RuntimeException('Invalid AMI configuration');
}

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

$tracker = new DialupChannelTrackerV03();
$deadline = time() + 300;
$packet = [];
$authenticated = false;

echo "Dial Up AMI listener: observation mode (30 seconds)\n";

while (time() < $deadline && !feof($socket)) {
    $line = fgets($socket);

    if ($line === false) {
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

    if (($packet['ActionID'] ?? '') === 'dialup-listener-login') {
        if (($packet['Response'] ?? '') !== 'Success') {
            fclose($socket);
            throw new RuntimeException('AMI listener authentication failed');
        }

        $authenticated = true;
        echo "AMI authentication successful\n";
    }

    if ($authenticated && isset($packet['Event'])) {
        $event = $packet['Event'];

        $tracking = $tracker->process($packet);

        if (!empty($tracking['completion_confirmed'])) {
            $decision = dialupHandleCompletion(
                FreePBX::Database(),
                (int)$tracking['call_id'],
                (string)$tracking['result'],
                false
            );

            echo "CALL " . $tracking['call_id'] .
                ": COMPLETION CHECK " .
                json_encode($decision, JSON_UNESCAPED_SLASHES) .
                PHP_EOL;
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

fclose($socket);
echo "Observation complete\n";
