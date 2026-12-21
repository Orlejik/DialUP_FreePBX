#!/bin/bash
# PRIORITY_WATCHDOG_V01_STAGED
# Observation only. No service, process or DB mutations.

set -euo pipefail

echo "=== PRIORITY WATCHDOG V01 ==="
echo "MODE: READ_ONLY"

ALERT=0

echo
echo "=== ACTIVE PRIORITY PROCESSES ==="

while read -r pid parent_pid proc_state age command; do
    [ -n "${pid:-}" ] || continue

    echo "PID=$pid PPID=$parent_pid STAT=$proc_state AGE_SECONDS=$age"

    if [ "$age" -ge 120 ]; then
        echo "ALERT: LONG_RUNNING_PRIORITY_PROCESS PID=$pid"
        ALERT=1
    fi
done < <(
    ps -eo pid=,ppid=,stat=,etimes=,args= |
    awk '$0 ~ /\/opt\/dialup\/(engine_priority_v[0-9]+|priority_orchestrator_v[0-9]+)_staged\.php/ && $5 ~ /(^|\/)php$/ { print $1, $2, $3, $4, $5 }'
)

echo
echo "=== CALL STATE MONITOR ==="

if ! /usr/bin/php <<'PHP'
<?php
require '/etc/freepbx.conf';

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
        throw new RuntimeException('Unexpected database');
    }

    $rows = $db->query("
        SELECT
            status,
            COUNT(*) AS total,
            SUM(
                CASE
                    WHEN updated_at <= DATE_SUB(NOW(), INTERVAL 180 SECOND)
                    THEN 1 ELSE 0
                END
            ) AS older_than_180_seconds
        FROM dialup_calls
        WHERE status NOT IN ('ended','failed')
        GROUP BY status
        ORDER BY status
    ")->fetchAll();

    $old = 0;

    foreach ($rows as $row) {
        $count = (int)$row['older_than_180_seconds'];
        $old += $count;

        echo 'CALL_STATUS='.$row['status'].
            ' TOTAL='.$row['total'].
            ' STALE='.$count.PHP_EOL;
    }

    echo 'STALE_CALLS_TOTAL='.$old.PHP_EOL;

    if ($old > 0) {
        echo "ALERT: STALE_CALLS_REQUIRE_RECONCILIATION\n";
        exit(2);
    }

    echo "PASS: NO STALE ACTIVE CALLS\n";

} catch (Throwable $e) {
    fwrite(STDERR, "WATCHDOG_DB_ERROR: ".$e->getMessage()."\n");
    exit(3);
}
PHP
then
    echo "ALERT: CALL_MONITOR_REQUIRES_ATTENTION"
    ALERT=1
fi

echo
echo "=== RECOVERY STATUS ==="

if [ -f /run/dialup-recovery-status.json ]; then
    /usr/bin/php -r '
        $data = json_decode(
            file_get_contents("/run/dialup-recovery-status.json"),
            true
        );

        if (!is_array($data)) {
            echo "RECOVERY_STATUS: INVALID\n";
            exit(2);
        }

        echo "RECOVERY_MODE: ".($data["mode"] ?? "unknown")."\n";
        echo "RECOVERY_RESULT: ".($data["result"] ?? "unknown")."\n";
        echo "RECOVERY_LAST_CHECK: ".($data["checked_at"] ?? "unknown")."\n";

        if (($data["result"] ?? "") !== "ok" ||
            !isset($data["checked_at_unix"]) ||
            time() - (int)$data["checked_at_unix"] > 600 ||
            (int)$data["checked_at_unix"] > time() + 60) {
            exit(2);
        }
    ' || ALERT=1
else
    echo "ALERT: RECOVERY_STATUS_MISSING"
    ALERT=1
fi

echo
if [ "$ALERT" -eq 0 ]; then
    echo "WATCHDOG_RESULT: HEALTHY"
else
    echo "WATCHDOG_RESULT: ATTENTION_REQUIRED"
fi

echo "PROCESS_TERMINATION: DISABLED"
echo "DATABASE_WRITES: DISABLED"
echo "AMI_ORIGINATE: DISABLED"
echo "=== PRIORITY WATCHDOG V01 COMPLETE ==="

exit "$ALERT"
