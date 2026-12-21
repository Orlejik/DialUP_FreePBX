<?php
// DIALUP_PRIORITY_AMI_AVAILABILITY_V07
// STAGED / READ ONLY / PHP 7.4
// No Originate. No reservations. No database writes.

if (PHP_SAPI !== 'cli') {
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

echo "=== STEP 268.50.707 ===\n";
echo "AMI-AWARE PRIORITY AVAILABILITY V07\n";
echo "MODE: READ ONLY\n";

$queues = $db->query("
    SELECT q.queue_id, q.priority, g.enabled
    FROM dialup_queue_dispatch_settings q
    JOIN dialup_group_settings g
      ON g.group_id = q.queue_id
    ORDER BY q.priority DESC, q.queue_id
")->fetchAll();

$operatorStmt = $db->prepare("
    SELECT o.extension
    FROM dialup_operator_settings o
    LEFT JOIN dialup_operator_state s
      ON s.extension = o.extension
    WHERE o.queue_id = ?
      AND o.enabled = 1
      AND s.extension IS NULL
");

$ami = null;
$allAvailable = [];

try {
    $ami = new DialupAmiClient();

    foreach ($queues as $q) {
        $queueId = (string)$q['queue_id'];

        $operatorStmt->execute([$queueId]);

        $enabled = [];

        foreach ($operatorStmt->fetchAll() as $row) {
            $enabled[(string)$row['extension']] = true;
        }

        $available = [];
        $reason = 'OK';

        try {
            $members = $ami->queueStatus($queueId);

            foreach ($members as $member) {
                $location = (string)($member['Location'] ?? '');

                if (!preg_match(
                    '~^Local/([0-9]+)@from-queue/n$~D',
                    $location,
                    $match
                )) {
                    continue;
                }

                $extension = $match[1];

                if (!isset($enabled[$extension])) {
                    continue;
                }

                if (
                    !isset(
                        $member['Status'],
                        $member['InCall'],
                        $member['Paused']
                    ) ||
                    (int)$member['Status'] !== 1 ||
                    (int)$member['InCall'] !== 0 ||
                    (int)$member['Paused'] !== 0
                ) {
                    continue;
                }

                $state = $ami->extensionState($extension);

                if (
                    isset($state['Status']) &&
                    (string)$state['Status'] === '0'
                ) {
                    $available[$extension] = true;
                    $allAvailable[$extension][] = $queueId;
                }
            }

        } catch (Throwable $e) {
            $reason = 'AMI_CHECK_FAILED';
            $available = [];

            // Fail closed: do not use incomplete AMI information.
            echo "QUEUE $queueId: AMI ERROR: " .
                $e->getMessage() . "\n";

            // Stop on connection errors, rather than reuse
            // a potentially unsynchronized AMI session.
            throw $e;
        }

        echo sprintf(
            "QUEUE=%s PRIORITY=%d ENABLED=%d DB_FREE=%d AMI_AVAILABLE=%d STATUS=%s\n",
            $queueId,
            (int)$q['priority'],
            (int)$q['enabled'],
            count($enabled),
            count($available),
            $reason
        );

        echo "  AVAILABLE_EXTENSIONS: " .
            json_encode(array_keys($available)) . "\n";
    }

    $shared = [];

    foreach ($allAvailable as $extension => $memberQueues) {
        $memberQueues = array_values(array_unique($memberQueues));

        if (count($memberQueues) > 1) {
            $shared[$extension] = $memberQueues;
        }
    }

    echo "SHARED_AVAILABLE_OPERATORS: " .
        json_encode($shared) . "\n";

    echo "AMI_AVAILABILITY: CHECKED\n";
    echo "DATABASE_WRITES: NONE\n";
    echo "ORIGINATE: NOT EXECUTED\n";
    echo "PRODUCTION: UNCHANGED\n";
    echo "=== CHECK COMPLETE ===\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        "AMI AVAILABILITY BLOCKED: " .
        $e->getMessage() . "\n"
    );
    exit(1);

} finally {
    if ($ami !== null) {
        $ami->close();
    }
}
