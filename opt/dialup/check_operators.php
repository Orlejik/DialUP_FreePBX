<?php

// Dial Up - read-only operator diagnostics
// PHP 7.4 compatible. No Originate or DB writes.

if (PHP_SAPI !== 'cli' || !in_array('--check-operators', $argv, true)) {
    fwrite(STDERR, "Usage: php check_operators.php --check-operators\n");
    exit(1);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

$stmt = $db->prepare("
    SELECT extension, enabled
    FROM dialup_operator_settings
    WHERE queue_id = ?
");

$ami = new DialupAmiClient();

foreach (['104', '115'] as $queue) {
    echo "\nQUEUE {$queue}\n";

    try {
        $stmt->execute([$queue]);
        $settings = [];

        foreach ($stmt->fetchAll() as $row) {
            $settings[(string)$row['extension']] = (int)$row['enabled'];
        }

        $members = $ami->queueStatus($queue);

        foreach ($members as $member) {
            $location = (string)($member['Location'] ?? '');

            if (!preg_match('~^Local/([0-9]+)@from-queue/n$~D', $location, $matches)) {
                echo "  UNKNOWN MEMBER: {$location}\n";
                continue;
            }

            $ext = $matches[1];
            $enabled = ($settings[$ext] ?? 0) === 1;

            $status = isset($member['Status']) ? (int)$member['Status'] : -1;
            $inCall = isset($member['InCall']) ? (int)$member['InCall'] : -1;
            $paused = isset($member['Paused']) ? (int)$member['Paused'] : -1;

            $statusName = [
                0 => 'Unknown',
                1 => 'Idle',
                2 => 'In use',
                3 => 'Busy',
                4 => 'Invalid',
                5 => 'Unavailable',
                6 => 'Ringing',
                7 => 'Ring in use',
                8 => 'On hold'
            ][$status] ?? 'Unknown';

            $extensionIdle = false;
            $extensionStatus = 'Not checked';

            if ($enabled && $status === 1 && $inCall === 0 && $paused === 0) {
                try {
                    $state = $ami->extensionState($ext);
                    $extensionStatus = (string)($state['StatusText'] ?? 'Unknown');
                    $extensionIdle = isset($state['Status']) && (int)$state['Status'] === 0;
                } catch (Throwable $e) {
                    $extensionStatus = 'AMI ERROR';
                    error_log('Dial Up extension check failed: ' . $e->getMessage());
                }
            }

            $available = $enabled
                && $status === 1
                && $inCall === 0
                && $paused === 0
                && $extensionIdle;

            printf(
                "  Ext %-5s | DialUp %-3s | Asterisk %-12s | InCall=%d | Paused=%d | Extension=%s | %s\n",
                $ext,
                $enabled ? 'ON' : 'OFF',
                $statusName,
                $inCall,
                $paused,
                $extensionStatus,
                $available ? 'AVAILABLE' : 'BLOCKED'
            );
        }
    } catch (Throwable $e) {
        echo "  ERROR: unable to check queue\n";
        error_log('Dial Up queue diagnostic error: ' . $e->getMessage());
    }
}

$ami->close();

echo "\nREAD-ONLY CHECK COMPLETE\n";
