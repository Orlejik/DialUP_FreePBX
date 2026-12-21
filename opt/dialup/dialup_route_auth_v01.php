#!/usr/bin/php
<?php

// Dial Up route authorization AGI v0.1.
// PHP 7.4 / MariaDB 5.5.
// Fail closed. Does not initiate calls.

function agiSetVariable(string $name, string $value): void
{
    echo "SET VARIABLE {$name} {$value}\n";
    fflush(STDOUT);
    fgets(STDIN);
}

// Read AGI environment.
$agi = [];

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);

    if ($line === '') {
        break;
    }

    $parts = explode(':', $line, 2);

    if (count($parts) === 2) {
        $agi[trim($parts[0])] = trim($parts[1]);
    }
}

$authorized = false;
$routeId = 0;

try {
    $callId = (int)($argv[1] ?? 0);
    $queueId = (int)($argv[2] ?? 0);

    if ($callId <= 0 || $queueId <= 0) {
        throw new RuntimeException('Invalid call or queue');
    }

    // Verify the Call ID inherited by the current Asterisk channel.
    echo "GET VARIABLE DIALUP_CALL_ID\n";
    fflush(STDOUT);

    $agiResponse = fgets(STDIN);

    if (!is_string($agiResponse) ||
        !preg_match(
            '/^200 result=1 \(([1-9][0-9]*)\)/',
            trim($agiResponse),
            $matches
        ) ||
        (int)$matches[1] !== $callId) {
        throw new RuntimeException(
            'Asterisk channel Call ID mismatch'
        );
    }

    require_once '/etc/freepbx.conf';
    require_once '/opt/dialup/channel_pool_guard_v01.php';

    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 3
        ]
    );

    $db->exec('SET SESSION innodb_lock_wait_timeout = 3');

    $config = dialupGetQueueChannelConfig($db, $queueId);

    if (empty($config['allowed'])) {
        throw new RuntimeException('Queue routing not authorized');
    }

    $stmt = $db->prepare("
        SELECT
            c.id,
            c.queue_id,
            c.status AS call_status,
            c.reservation_token,
            j.group_id,
            j.status AS job_status,
            cr.pool_id,
            cr.outbound_route_id,
            cr.state AS channel_state
        FROM dialup_calls c
        INNER JOIN dialup_jobs j
            ON j.id = c.job_id
        INNER JOIN dialup_channel_reservations cr
            ON cr.call_id = c.id
           AND cr.queue_id = c.queue_id
        INNER JOIN dialup_operator_state os
            ON os.job_id = c.job_id
           AND os.queue_id = c.queue_id
           AND os.extension = c.extension
           AND os.reservation_token = c.reservation_token
           AND os.state IN ('reserved', 'calling')
        WHERE c.id = ?
          AND c.queue_id = ?
        LIMIT 1
    ");

    $stmt->execute([$callId, $queueId]);
    $call = $stmt->fetch();

    if (!$call ||
        (int)$call['group_id'] !== $queueId ||
        !in_array($call['call_status'], [
            'originating', 'ringing'
        ], true) ||
        !in_array($call['job_status'], [
            'reserved', 'calling'
        ], true) ||
        !in_array($call['channel_state'], [
            'reserved', 'active'
        ], true) ||
        (int)$call['pool_id'] !== $config['pool_id'] ||
        (int)$call['outbound_route_id'] !== $config['route_id']) {
        throw new RuntimeException('Call authorization mismatch');
    }

    $routeId = (int)$config['route_id'];
    $authorized = true;

} catch (Throwable $e) {
    error_log(
        'DialUp route authorization denied: call=' .
        ($callId ?? 0) .
        ' queue=' . ($queueId ?? 0) .
        ' reason=' . $e->getMessage()
    );
}

// Never trust route identifiers supplied directly through AMI.
agiSetVariable(
    'DIALUP_ROUTE_AUTHORIZED',
    $authorized ? '1' : '0'
);

agiSetVariable(
    'DIALUP_AUTH_ROUTE_ID',
    $authorized ? (string)$routeId : '0'
);
