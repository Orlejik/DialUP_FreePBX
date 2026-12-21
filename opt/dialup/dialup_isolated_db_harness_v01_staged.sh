#!/bin/bash
set -euo pipefail
umask 077
ulimit -c 0

echo "=== PRIVATE DIALUP DATABASE HARNESS V01 ==="

systemctl is-active --quiet dialup-scheduler.service

if [ -e /opt/dialup/priority_cycle_v23_state_staged.json ] ||
   [ -L /opt/dialup/priority_cycle_v23_state_staged.json ]; then
    echo "BLOCKED: REAL JOURNAL EXISTS"
    exit 3
fi

unshare --mount --net --uts --ipc --pid --fork /bin/bash <<'SANDBOX'
set -euo pipefail
umask 077
ulimit -c 0

DB_PID=""

cleanup() {
    if [ -n "$DB_PID" ] && kill -0 "$DB_PID" 2>/dev/null; then
        timeout -k 1s 5s /usr/bin/mysqladmin \
            --no-defaults \
            --protocol=socket \
            --socket=/run/dialup-private-db/mysql.sock \
            --user=root shutdown >/dev/null 2>&1 || true

        if kill -0 "$DB_PID" 2>/dev/null; then
            kill "$DB_PID" 2>/dev/null || true
        fi

        wait "$DB_PID" 2>/dev/null || true
    fi
}

trap cleanup EXIT

mount --make-rprivate /

mount -t tmpfs -o size=256m,mode=0755 tmpfs /run
mount -t tmpfs -o size=48m,mode=1777 tmpfs /tmp
mount -t tmpfs -o size=16m,mode=0755 tmpfs /var/lib/mysql

for path in \
    /var/lib/asterisk \
    /var/spool/asterisk \
    /var/log/asterisk; do

    if [ -d "$path" ] && [ ! -L "$path" ]; then
        mount -t tmpfs -o size=16m,mode=0755 tmpfs "$path"
    fi
done

echo "PASS: PRIVATE FILESYSTEMS"
echo "PASS: NETWORK NAMESPACE ISOLATED"

DB=/run/dialup-private-db
DATA="$DB/data"
SOCKET="$DB/mysql.sock"

mkdir -p "$DATA"
chown -R mysql:mysql "$DB"
chmod 0750 "$DATA"

timeout -k 2s 35s /usr/bin/mysql_install_db \
    --no-defaults \
    --user=mysql \
    --basedir=/usr \
    --datadir="$DATA" \
    >"$DB/init.log" 2>&1 || {
        echo "FAIL: PRIVATE DATABASE INITIALIZATION"
        tail -n 20 "$DB/init.log"
        exit 4
    }

echo "PASS: PRIVATE DATABASE INITIALIZED"

/usr/libexec/mysqld \
    --no-defaults \
    --user=mysql \
    --basedir=/usr \
    --datadir="$DATA" \
    --socket="$SOCKET" \
    --pid-file="$DB/mysql.pid" \
    --log-error="$DB/mysql-error.log" \
    --skip-networking \
    --port=0 \
    --innodb-buffer-pool-size=16M \
    --key-buffer-size=8M \
    >"$DB/server-output.log" 2>&1 &

DB_PID=$!

READY=0

for attempt in $(seq 1 40); do
    if /usr/bin/mysqladmin \
        --no-defaults \
        --protocol=socket \
        --socket="$SOCKET" \
        --user=root ping >/dev/null 2>&1; then

        READY=1
        break
    fi

    if ! kill -0 "$DB_PID" 2>/dev/null; then
        break
    fi

    sleep 0.25
done

if [ "$READY" -ne 1 ]; then
    echo "FAIL: PRIVATE DATABASE STARTUP"
    tail -n 25 "$DB/mysql-error.log" 2>/dev/null || true
    exit 5
fi

echo "PASS: PRIVATE MARIADB STARTED"

echo
echo "=== CREATE MINIMAL TEST SCHEMA ==="

/usr/bin/mysql \
    --no-defaults \
    --protocol=socket \
    --socket="$SOCKET" \
    --user=root <<'SQL'

CREATE DATABASE asterisk CHARACTER SET utf8mb4;

CREATE USER 'dialup_sandbox'@'localhost'
IDENTIFIED BY 'sandbox-only-26850';

GRANT ALL PRIVILEGES ON asterisk.*
TO 'dialup_sandbox'@'localhost';

CREATE TABLE asterisk.dialup_dispatch_settings (
    id INT NOT NULL PRIMARY KEY,
    parallel_enabled TINYINT NOT NULL,
    max_workers INT NOT NULL,
    max_active_calls INT NOT NULL
) ENGINE=InnoDB;

INSERT INTO asterisk.dialup_dispatch_settings
(id, parallel_enabled, max_workers, max_active_calls)
VALUES (1, 1, 2, 5);

CREATE TABLE asterisk.dialup_calls (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    status ENUM(
        'reserved',
        'originating',
        'ringing',
        'client_answered',
        'agent_connected',
        'ended',
        'failed'
    ) NOT NULL,
    ended_at DATETIME NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB;

SQL

echo "PASS: MINIMAL DIALUP TEST SCHEMA CREATED"

echo
echo "=== PHP PDO CONNECTION TEST ==="

/usr/bin/php \
    -d "pdo_mysql.default_socket=$SOCKET" <<'PHP'
<?php
error_reporting(E_ALL);

$amp_conf = [
    'AMPDBUSER' => 'dialup_sandbox',
    'AMPDBPASS' => 'sandbox-only-26850'
];

// Same DSN structure as Orchestrator V26.
// Explicit private socket is supplied via PHP configuration.
$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

$datadir = $db->query(
    'SELECT @@datadir'
)->fetchColumn();

$network = (int)$db->query(
    'SELECT @@skip_networking'
)->fetchColumn();

if (
    $datadir !== '/run/dialup-private-db/data/' ||
    $network !== 1
) {
    throw new RuntimeException(
        'BLOCKED: PDO CONNECTION NOT ISOLATED'
    );
}

$settings = $db->query("
    SELECT parallel_enabled,max_workers,max_active_calls
    FROM dialup_dispatch_settings
    WHERE id=1
")->fetch();

if (
    !$settings ||
    (int)$settings['parallel_enabled'] !== 1 ||
    (int)$settings['max_workers'] !== 2 ||
    (int)$settings['max_active_calls'] !== 5
) {
    throw new RuntimeException(
        'PRIVATE DISPATCH SETTINGS INVALID'
    );
}

$calls = (int)$db->query("
    SELECT COUNT(*) FROM dialup_calls
")->fetchColumn();

if ($calls !== 0) {
    throw new RuntimeException(
        'PRIVATE CALL TABLE NOT EMPTY'
    );
}

echo "PASS: V26-COMPATIBLE PDO CONNECTION\n";
echo "PASS: PDO CONNECTED TO PRIVATE MARIADB\n";
echo "PASS: TEST DISPATCH SETTINGS\n";
echo "PASS: ZERO TEST CALLS\n";
echo "PDO_DATADIR: {$datadir}\n";
echo "PDO_NETWORKING_DISABLED: YES\n";
PHP

echo
echo "=== PRIVATE DATABASE STATUS ==="

/usr/bin/mysql \
    --no-defaults \
    --protocol=socket \
    --socket="$SOCKET" \
    --user=root \
    --batch \
    --skip-column-names \
    --execute="
        SELECT 'PRIVATE_DB_VERSION', VERSION();
        SELECT 'PRIVATE_NETWORK_DISABLED', @@skip_networking;
    "

echo
echo "SANDBOX_DATABASE_RESULT: PASS"
echo "REAL_DIALUP_WORKERS: 0"
echo "AMI_ORIGINATE: NOT EXECUTED"
echo "PRODUCTION_DATABASE: NOT USED"

SANDBOX

echo
echo "=== HOST POSTCHECK ==="

systemctl is-active --quiet dialup-scheduler.service

if [ -e /opt/dialup/priority_cycle_v23_state_staged.json ] ||
   [ -L /opt/dialup/priority_cycle_v23_state_staged.json ]; then
    echo "FAIL: PRODUCTION JOURNAL APPEARED"
    exit 6
fi

echo "PASS: PRODUCTION SCHEDULER ACTIVE"
echo "PASS: PRODUCTION JOURNAL ABSENT"
echo "=== PRIVATE HARNESS V01 COMPLETE ==="
