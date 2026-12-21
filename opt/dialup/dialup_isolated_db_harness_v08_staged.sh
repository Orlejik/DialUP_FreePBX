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

echo
echo "=== PRIVATE PHP RUNTIME ==="

cat > /run/private-php.ini <<'INI861'
[PHP]
engine = On
display_errors = On
log_errors = Off
error_reporting = E_ALL
date.timezone = Europe/Chisinau
memory_limit = 128M
max_execution_time = 30
extension_dir = "/usr/lib64/php/modules"
extension = json.so
extension = ctype.so
extension = pdo.so
extension = mysqlnd.so
extension = pdo_mysql.so
pdo_mysql.default_socket = /var/lib/mysql/mysql.sock
INI861

mount --bind /run/private-php.ini /etc/php.ini
mount -t tmpfs -o size=4m,mode=0755 tmpfs /etc/php.d

/usr/bin/php -r '
if (
    !function_exists("json_encode") ||
    !in_array("mysql", PDO::getAvailableDrivers(), true)
) {
    exit(6);
}
echo "PASS: PRIVATE JSON AND PDO RUNTIME\n";
'

echo
echo "=== PRIVATE PLANNER DEPENDENCIES ==="

COPY=/run/private-planner-source
mkdir -p "$COPY"

for name in \
    priority_planner_v09_staged.php \
    priority_dispatch_plan_v03_staged.php \
    priority_allocation_v02_staged.php \
    priority_plan_transport_v01_staged.php \
    priority_orchestrator_v26_staged.php \
    engine_priority_v11_staged.php \
    priority_worker_collector_v02_staged.php \
    priority_worker_parser_v02_staged.php \
    priority_postwave_gate_v01_staged.php \
    priority_db_reconciliation_v01_staged.php \
    priority_watchdog_v01_staged.sh \
    priority_watchdog_v05_staged.sh \
    priority_cycle_recovery_inspector_v03_staged.php \
    priority_recovery_reconciliation_v02_staged.php \
    cdr_cel_evidence_v01_staged.php; do

    test -f "/opt/dialup/$name"
    test ! -L "/opt/dialup/$name"

    cp "/opt/dialup/$name" "$COPY/$name"
done

mount -t tmpfs -o size=32m,mode=0755 tmpfs /opt/dialup
cp "$COPY"/*.php /opt/dialup/

cat > "$COPY/freepbx.conf" <<'CONFIG861'
<?php
$amp_conf = [
    'AMPDBUSER' => 'dialup_sandbox',
    'AMPDBPASS' => 'sandbox-only-26850'
];
CONFIG861

mount --bind "$COPY/freepbx.conf" /etc/freepbx.conf

if [ -d /etc/dialup ] && [ ! -L /etc/dialup ]; then
    mount -t tmpfs -o size=4m,mode=0700 tmpfs /etc/dialup
fi

cat > /opt/dialup/ami_client.php <<'AMI861'
<?php
class DialupAmiClient
{
    public function queueStatus($queue)
    {
        if ((string)$queue !== '104') {
            throw new RuntimeException('UNKNOWN_TEST_QUEUE');
        }

        return [
            [
                'Location' => 'Local/10@from-queue/n',
                'Status' => 1,
                'InCall' => 0,
                'Paused' => 0
            ],
            [
                'Location' => 'Local/11@from-queue/n',
                'Status' => 1,
                'InCall' => 0,
                'Paused' => 0
            ]
        ];
    }

    public function extensionState($extension)
    {
        if (!in_array((string)$extension, ['10','11'], true)) {
            throw new RuntimeException('UNKNOWN_EXTENSION');
        }

        return ['Status' => '0'];
    }

    public function close()
    {
    }
}
AMI861

/usr/bin/php -l /opt/dialup/ami_client.php

echo "PASS: COMPLETE PLANNER DEPENDENCIES"
echo "PASS: PRIVATE FREEPBX CONFIGURATION"
echo "PASS: MOCK AMI"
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

test -S "$SOCKET"
test ! -e /var/lib/mysql/mysql.sock
test ! -L /var/lib/mysql/mysql.sock

ln -s "$SOCKET" /var/lib/mysql/mysql.sock

echo "PASS: PRIVATE DEFAULT MYSQL SOCKET"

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
echo "=== CREATE PLANNER TEST FIXTURE ==="

/usr/bin/mysql \
    --no-defaults \
    --protocol=socket \
    --socket="$SOCKET" \
    --user=root <<'SQL861'

ALTER TABLE asterisk.dialup_calls
ADD COLUMN queue_id INT NOT NULL DEFAULT 104,
ADD COLUMN job_id BIGINT UNSIGNED NULL;

CREATE TABLE asterisk.dialup_queue_dispatch_settings (
    queue_id INT PRIMARY KEY,
    priority INT NOT NULL,
    max_active_calls INT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE asterisk.dialup_group_settings (
    group_id INT PRIMARY KEY,
    enabled TINYINT NOT NULL,
    max_attempts_per_day INT NOT NULL,
    start_day INT NOT NULL,
    end_day INT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL
) ENGINE=InnoDB;

CREATE TABLE asterisk.dialup_managed_queues (
    queue_id INT PRIMARY KEY,
    is_managed TINYINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE asterisk.dialup_jobs (
    id BIGINT UNSIGNED PRIMARY KEY,
    group_id INT NOT NULL,
    status VARCHAR(20) NOT NULL,
    list_date DATE NOT NULL,
    attempts_today INT NOT NULL,
    next_attempt_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE asterisk.dialup_operator_settings (
    extension VARCHAR(20) PRIMARY KEY,
    queue_id INT NOT NULL,
    enabled TINYINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE asterisk.dialup_operator_state (
    extension VARCHAR(20) PRIMARY KEY
) ENGINE=InnoDB;

INSERT INTO asterisk.dialup_queue_dispatch_settings
VALUES (104,10,2);

INSERT INTO asterisk.dialup_group_settings
VALUES (104,1,3,1,7,'00:00:00','23:59:59');

INSERT INTO asterisk.dialup_managed_queues
VALUES (104,1);

INSERT INTO asterisk.dialup_jobs
VALUES
(200,104,'pending',CURDATE(),0,NULL),
(201,104,'pending',CURDATE(),0,NULL);

INSERT INTO asterisk.dialup_operator_settings
VALUES ('10',104,1),('11',104,1);

SQL861

echo "PASS: TWO-WORKER DATABASE FIXTURE"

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

echo
echo "=== VERIFY PRIVATE PDO ==="

/usr/bin/php <<'PDO861'
<?php
require '/etc/freepbx.conf';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$path = $db->query('SELECT @@datadir')->fetchColumn();
$network = (int)$db->query(
    'SELECT @@skip_networking'
)->fetchColumn();

if (
    $path !== '/run/dialup-private-db/data/' ||
    $network !== 1
) {
    throw new RuntimeException('UNSAFE_DATABASE_CONNECTION');
}

echo "PASS: PDO PRIVATE DATABASE\n";
PDO861

echo
echo "=== EXECUTE REAL PLANNER V09 ==="

RC=0

/usr/bin/timeout -k 2s 20s \
    /usr/bin/php \
    /opt/dialup/priority_planner_v09_staged.php \
    >"$DB/planner.out" \
    2>"$DB/planner.err" || RC=$?

echo "PLANNER_EXIT_CODE: $RC"

if [ "$RC" -ne 0 ]; then
    echo "FAIL: PLANNER EXECUTION"
    sed -n '1,25p' "$DB/planner.out"
    sed -n '1,35p' "$DB/planner.err"
    exit 8
fi

echo
echo "=== VALIDATE REAL PLANNER RESULT ==="

cat > "$DB/validate-plan.php" <<'VALIDATOR861'
<?php
require_once '/opt/dialup/priority_plan_transport_v01_staged.php';

$raw = file_get_contents('/run/dialup-private-db/planner.out');
$plan = json_decode($raw, true);

if (!is_array($plan) || json_last_error() !== JSON_ERROR_NONE) {
    throw new RuntimeException('INVALID_PLANNER_JSON');
}

if (
    !isset($plan['cycle_id'], $plan['assignments']) ||
    !is_string($plan['cycle_id']) ||
    !is_array($plan['assignments'])
) {
    throw new RuntimeException('MISSING_PLAN_FIELDS');
}

$assignments = $plan['assignments'];

if (
    $plan['version'] !== 1 ||
    $plan['workers'] !== 2 ||
    $plan['global_limit'] !== 5 ||
    count($assignments) !== 2 ||
    !isset($assignments[0], $assignments[1]) ||
    $assignments[0] !== 104 ||
    $assignments[1] !== 104
) {
    throw new RuntimeException('INCORRECT_WORKER_ASSIGNMENTS');
}

$check = dialupValidatePriorityPlan(
    $plan,
    $plan['cycle_id'],
    2,
    5,
    time()
);

if ($check['valid'] !== true) {
    throw new RuntimeException(
        'PLAN_VALIDATION_FAILED: '.$check['reason']
    );
}

echo "PASS: REAL PLANNER V09\n";
echo "PASS: TWO WORKER ASSIGNMENTS\n";
echo "PASS: PLAN TRANSPORT VALIDATION\n";
echo "WORKER_0_QUEUE: ".$assignments[0]."\n";
echo "WORKER_1_QUEUE: ".$assignments[1]."\n";
VALIDATOR861

/usr/bin/php -l "$DB/validate-plan.php"
/usr/bin/php "$DB/validate-plan.php"

echo
echo "SANDBOX_PLANNER_RESULT: PASS"

echo
echo "=== V26 PRIVATE DEPENDENCY VERIFICATION ==="

cd /opt/dialup

for name in \
    priority_orchestrator_v26_staged.php \
    engine_priority_v11_staged.php \
    priority_worker_collector_v02_staged.php \
    priority_worker_parser_v02_staged.php \
    priority_postwave_gate_v01_staged.php \
    priority_db_reconciliation_v01_staged.php; do

    cmp -s "$COPY/$name" "/opt/dialup/$name" || {
        echo "FAIL: PRIVATE COMPONENT MISMATCH: $name"
        exit 9
    }
done

/usr/bin/php -l priority_orchestrator_v26_staged.php

echo "PASS: V26 ORIGINAL SOURCES COPIED"

echo
echo "=== EXECUTE TWO FAIL-CLOSED SCENARIOS ==="

run_v26_case() {
    local name="$1"
    local expected="$2"
    local rc=0

    /usr/bin/timeout -k 2s 20s \
        /usr/bin/php \
        /opt/dialup/priority_orchestrator_v26_staged.php \
        --preview \
        >"$DB/$name.out" \
        2>"$DB/$name.err" || rc=$?

    echo
    echo "SCENARIO: $name"
    echo "V26_EXIT_CODE: $rc"

    grep -E \
        'PASS: LIVE PLANNER|PASS: PLAN VALIDATION|WORKERS:|CUTOVER_INTERLOCK:|CUTOVER_BLOCKED:|WORKER_LAUNCHED' \
        "$DB/$name.out" || true

    if [ -s "$DB/$name.err" ]; then
        echo "=== STDERR ==="
        sed -n '1,20p' "$DB/$name.err"
    fi

    case "$rc" in
        0|124|137|255)
            echo "FAIL: UNEXPECTED V26 EXIT CODE"
            return 10
            ;;
    esac

    if ! grep -Fq 'PASS: LIVE PLANNER' "$DB/$name.out" ||
       ! grep -Fq 'PASS: PLAN VALIDATION' "$DB/$name.out" ||
       ! grep -Fq 'WORKERS: 2' "$DB/$name.out" ||
       ! grep -Fq 'CUTOVER_INTERLOCK: REQUIRED' "$DB/$name.out" ||
       ! grep -Fq "CUTOVER_BLOCKED: $expected" "$DB/$name.out"; then

        echo "FAIL: EXPECTED INTERLOCK RESULT MISSING"
        return 11
    fi

    if grep -Eq 'Fatal error|Parse error' \
        "$DB/$name.out" "$DB/$name.err"; then

        echo "FAIL: PHP ERROR DETECTED"
        return 12
    fi

    if [ -e /opt/dialup/priority_cycle_v23_state_staged.json ] ||
       [ -L /opt/dialup/priority_cycle_v23_state_staged.json ]; then

        echo "FAIL: UNEXPECTED RECOVERY JOURNAL"
        return 13
    fi

    echo "PASS: $name"
}

echo
echo "=== CASE 1: MISSING PRIVATE SCHEDULER LOCK ==="

test ! -e /run/dialup-scheduler.lock

run_v26_case \
    LOCK_INVALID \
    SCHEDULER_LOCK_INVALID

echo
echo "=== CASE 2: BUSY PRIVATE SCHEDULER LOCK ==="

# These files exist only in the private /run tmpfs.
exec 9>/run/dialup-scheduler.lock

flock -n -x 9

: > /run/dialup-worker-pool.lock

echo "PASS: PRIVATE SCHEDULER LOCK HELD"

run_v26_case \
    LOCK_BUSY \
    SCHEDULER_LOCK_BUSY

exec 9>&-

echo
echo "PASS: V26 VALIDATED TWO NONEMPTY PLANS"
echo "PASS: MISSING LOCK BLOCKED EXECUTION"
echo "PASS: BUSY LOCK BLOCKED EXECUTION"
echo "PASS: NO UNRESOLVED RECOVERY JOURNAL"

echo
echo "V26_NONEMPTY_FAIL_CLOSED: PASS"
echo
echo "=== PRIVATE FIRST-WAVE ENVIRONMENT ==="

mount -t proc proc /proc

for f in priority_watchdog_v01_staged.sh priority_watchdog_v05_staged.sh; do
    cp "$COPY/$f" "/opt/dialup/$f"
done

printf '%s\n' \
'dca582e1fd5130ecb6a72a9e662e366b17277072496525b8ee45515a058f8106  /opt/dialup/priority_watchdog_v01_staged.sh' \
'68ab0ae139cb338d299874194f93004e6e8885129ecdb6bb6d358a0cb10de404  /opt/dialup/priority_watchdog_v05_staged.sh' \
'fadab06f4868624ddd295796096368bd1e0ac1685d33bf633fa11d800d290d99  /opt/dialup/engine_priority_v11_staged.php' |
sha256sum -c -

printf '%s\n' \
'#!/bin/sh' \
'if [ "$1" = "is-active" ] && [ "$2" = "--quiet" ] && [ "$3" = "dialup-scheduler.service" ]; then exit 3; fi' \
'exit 4' > /run/private-systemctl

chmod 0755 /run/private-systemctl
mount --bind /run/private-systemctl /usr/bin/systemctl

rc=0
/usr/bin/systemctl is-active --quiet dialup-scheduler.service || rc=$?
test "$rc" -eq 3

test -f /run/dialup-scheduler.lock
test -f /run/dialup-worker-pool.lock

echo "PASS: PRIVATE SCHEDULER INACTIVE"

echo
echo "=== PRIVATE DATABASE SCHEMA ==="

COLUMN_COUNT=$(
    /usr/bin/mysql --no-defaults \
        --batch --skip-column-names \
        --protocol=socket --socket="$SOCKET" \
        -u root asterisk \
        -e "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='asterisk' AND TABLE_NAME='dialup_calls' AND COLUMN_NAME='updated_at'"
)

case "$COLUMN_COUNT" in
    0)
        /usr/bin/mysql --no-defaults \
            --protocol=socket --socket="$SOCKET" \
            -u root asterisk \
            -e 'ALTER TABLE dialup_calls ADD COLUMN updated_at DATETIME NULL DEFAULT NULL'
        echo "PASS: UPDATED_AT CREATED"
        ;;
    1)
        echo "PASS: UPDATED_AT ALREADY EXISTS"
        ;;
    *)
        echo "FAIL: UNEXPECTED COLUMN COUNT"
        exit 20
        ;;
esac

/usr/bin/mysql --no-defaults \
    --protocol=socket --socket="$SOCKET" \
    -u root asterisk \
    -e 'SELECT updated_at FROM dialup_calls LIMIT 1'

echo "PASS: PRIVATE DATABASE SCHEMA"

printf '{"mode":"isolated","result":"ok","checked_at_unix":%s}\n' \
    "$(date +%s)" > /run/dialup-recovery-status.json

chmod 0600 /run/dialup-recovery-status.json

printf '%s\n' \
'<?php function dialupIsListenerReady(): bool { return true; }' \
> /opt/dialup/listener_heartbeat_v01.php

for f in reservation.php call_lifecycle.php live_test.php; do
    printf '%s\n' '<?php' > "/opt/dialup/$f"
done

echo "PASS: PRIVATE ENGINE FIXTURES"

echo
echo "=== WATCHDOG V05 ==="

wrc=0

timeout -k 2s 15s /bin/bash \
    /opt/dialup/priority_watchdog_v05_staged.sh \
    >"$DB/watchdog872.out" \
    2>"$DB/watchdog872.err" || wrc=$?

echo "WATCHDOG_EXIT_CODE: $wrc"

grep -E \
    'WATCHDOG_RESULT:|STALE_CALLS_TOTAL=|ALERT:' \
    "$DB/watchdog872.out" || true

if [ "$wrc" -ne 0 ] ||
   ! grep -Fxq 'WATCHDOG_RESULT: HEALTHY' "$DB/watchdog872.out" ||
   ! grep -Fxq 'STALE_CALLS_TOTAL=0' "$DB/watchdog872.out"; then
    echo "FAIL: WATCHDOG ADMISSION"
    cat "$DB/watchdog872.out"
    cat "$DB/watchdog872.err"
    exit 21
fi

echo "PASS: WATCHDOG ADMISSION"

echo
echo "=== ORIGINAL V26 FIRST WAVE ==="

vrc=0

timeout -k 3s 50s /usr/bin/php \
    /opt/dialup/priority_orchestrator_v26_staged.php \
    --preview \
    >"$DB/v26-872.out" \
    2>"$DB/v26-872.err" || vrc=$?

echo "V26_EXIT_CODE: $vrc"

grep -E \
    'CUTOVER_|WATCHDOG_|FIRST_WAVE:|CYCLE_JOURNAL:|STARTED_WORKER=|PARALLEL_PROCESSES_STARTED:|WORKER=[0-9]|GATE:|GATE_EXIT_CODE:|SECOND_WAVE_|^FAIL:' \
    "$DB/v26-872.out" || true

if [ -s "$DB/v26-872.err" ]; then
    echo "=== V26 STDERR ==="
    sed -n '1,50p' "$DB/v26-872.err"
fi

echo
echo "=== ASSERT GUARDED WORKER RESULTS ==="

if [ "$vrc" -ne 1 ]; then
    echo "FAIL: UNEXPECTED V26 EXIT CODE"
    tail -n 45 "$DB/v26-872.out"
    exit 22
fi

for expected in \
    'PASS: WATCHDOG ADMISSION' \
    'FIRST_WAVE: PARALLEL_SAFETY_VALIDATION' \
    'CYCLE_JOURNAL: CREATED' \
    'STARTED_WORKER=0 QUEUE=104' \
    'STARTED_WORKER=1 QUEUE=104' \
    'PARALLEL_PROCESSES_STARTED: 2' \
    'WORKER=0 EXIT=3' \
    'WORKER=1 EXIT=3' \
    'GATE: BLOCKED' \
    'PASS: ASSIGNED CYCLE SAFELY BLOCKED' \
    'SECOND_WAVE_AUTHORIZED: NO'; do

    if ! grep -Fq "$expected" "$DB/v26-872.out"; then
        echo "FAIL: MISSING RESULT: $expected"
        tail -n 50 "$DB/v26-872.out"
        exit 23
    fi
done

echo "PASS: TWO GUARDED WORKERS RETURNED EXIT 3"
echo "PASS: SECOND WAVE BLOCKED"

echo
echo "=== PRIVATE RECOVERY JOURNAL ==="

cat > "$DB/journal872.php" <<'PHP872'
<?php
$p = '/opt/dialup/priority_cycle_v23_state_staged.json';

if (!is_file($p) || is_link($p) || (fileperms($p) & 0077) !== 0) {
    throw new RuntimeException('JOURNAL_MISSING_OR_UNSAFE');
}

$d = json_decode(file_get_contents($p), true);
$a = $d['first_wave_assignments'] ?? [];

if (
    ($d['version'] ?? null) !== 23 ||
    ($d['manual_review_required'] ?? null) !== true ||
    ($d['reconciliation_required'] ?? null) !== true ||
    count($a) !== 2 ||
    ($a[0] ?? null) !== 104 ||
    ($a[1] ?? null) !== 104
) {
    throw new RuntimeException('JOURNAL_INVALID');
}

echo 'JOURNAL_PHASE: '.($d['phase'] ?? 'unknown').PHP_EOL;
echo "PASS: RECOVERY JOURNAL PRESERVED\n";
PHP872

/usr/bin/php -l "$DB/journal872.php"
/usr/bin/php "$DB/journal872.php"

echo "V26_GUARDED_FIRST_WAVE: PASS"
echo
echo "=== RECOVERY TEST 1: ORPHAN JOURNAL ==="

JOURNAL=/opt/dialup/priority_cycle_v23_state_staged.json

test -f "$JOURNAL"
test ! -L "$JOURNAL"

JOURNAL_BEFORE=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

wd_rc=0

timeout -k 2s 15s \
    /bin/bash \
    /opt/dialup/priority_watchdog_v05_staged.sh \
    >"$DB/recovery-watchdog.out" \
    2>"$DB/recovery-watchdog.err" || wd_rc=$?

echo "WATCHDOG_EXIT_CODE: $wd_rc"

grep -E \
    'WATCHDOG_RESULT:|ALERT:|CYCLE_JOURNAL_|STALE_CALLS_TOTAL=' \
    "$DB/recovery-watchdog.out" || true

if [ "$wd_rc" -ne 1 ] ||
   ! grep -Fxq \
       'ALERT: PRIORITY_CYCLE_JOURNAL_ORPHANED' \
       "$DB/recovery-watchdog.out" ||
   ! grep -Fxq \
       'WATCHDOG_RESULT: ATTENTION_REQUIRED' \
       "$DB/recovery-watchdog.out"; then

    echo "FAIL: ORPHAN JOURNAL NOT DETECTED"
    cat "$DB/recovery-watchdog.err"
    exit 31
fi

echo "PASS: WATCHDOG DETECTED ORPHAN JOURNAL"
echo "PASS: RECOVERY ATTENTION REQUIRED"

echo
echo "=== RECOVERY TEST 2: RESTART PROTECTION ==="

v26_rc=0

timeout -k 2s 25s \
    /usr/bin/php \
    /opt/dialup/priority_orchestrator_v26_staged.php \
    --preview \
    >"$DB/recovery-restart.out" \
    2>"$DB/recovery-restart.err" || v26_rc=$?

echo "V26_RESTART_EXIT_CODE: $v26_rc"

grep -E \
    'CYCLE_JOURNAL:|WATCHDOG_|CUTOVER_|RECOVERY_|FIRST_WAVE:|STARTED_WORKER=|^FAIL:' \
    "$DB/recovery-restart.out" || true

if [ -s "$DB/recovery-restart.err" ]; then
    echo "=== RESTART STDERR ==="
    sed -n '1,35p' "$DB/recovery-restart.err"
fi

if [ "$v26_rc" -ne 1 ]; then
    echo "FAIL: RESTART DID NOT FAIL CLOSED"
    exit 32
fi

if ! grep -Eq \
    '^FAIL:.*(JOURNAL|WATCHDOG|RECOVERY|UNRESOLVED)' \
    "$DB/recovery-restart.out"; then

    echo "FAIL: RECOVERY-RELATED BLOCK NOT CONFIRMED"
    exit 33
fi

if grep -q '^STARTED_WORKER=' \
    "$DB/recovery-restart.out"; then

    echo "FAIL: WORKER LAUNCHED DURING RECOVERY BLOCK"
    exit 34
fi

JOURNAL_AFTER=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

if [ "$JOURNAL_BEFORE" != "$JOURNAL_AFTER" ]; then
    echo "FAIL: RECOVERY JOURNAL MODIFIED"
    exit 35
fi

echo "PASS: V26 RESTART BLOCKED"
echo "PASS: NO ADDITIONAL WORKERS STARTED"
echo "PASS: RECOVERY JOURNAL UNCHANGED"

echo
echo "=== RECOVERY TEST RESULT ==="

echo "V26_ORPHAN_JOURNAL_RECOVERY_GUARD: PASS"
echo
echo "=== PRIVATE RECOVERY INSPECTOR ==="

JOURNAL=/opt/dialup/priority_cycle_v23_state_staged.json

test -f "$JOURNAL"
test ! -L "$JOURNAL"

BEFORE=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

irc=0

timeout -k 2s 15s /usr/bin/php \
    /opt/dialup/priority_cycle_recovery_inspector_v03_staged.php \
    "$JOURNAL" \
    >"$DB/inspector877.out" \
    2>"$DB/inspector877.err" || irc=$?

echo "INSPECTOR_EXIT_CODE: $irc"

grep -E \
'OWNER_PROCESS:|WORKER:|RECOVERY_STATUS:|AUTO_DELETE:' \
"$DB/inspector877.out" || true

if [ "$irc" -ne 2 ] ||
   ! grep -Fxq 'RECOVERY_STATUS: ORPHANED_JOURNAL' \
       "$DB/inspector877.out" ||
   ! grep -Fxq 'AUTO_DELETE: DISABLED' \
       "$DB/inspector877.out"; then

    echo "FAIL: RECOVERY INSPECTOR"
    cat "$DB/inspector877.out"
    cat "$DB/inspector877.err"
    exit 31
fi

echo "PASS: ORPHANED JOURNAL DETECTED"

echo
echo "=== PRIVATE DATABASE VERIFICATION ==="

DATADIR=$(
    /usr/bin/mysql \
        --batch --skip-column-names \
        --database=asterisk \
        --execute='SELECT @@datadir'
)

if [ "$DATADIR" != '/run/dialup-private-db/data/' ]; then
    echo "FAIL: MYSQL CLIENT NOT ISOLATED"
    exit 32
fi

echo "PASS: PRIVATE MYSQL CLIENT"

echo
echo "=== SCHEMA COMPATIBILITY ==="

COUNT=$(
    /usr/bin/mysql \
        --batch --skip-column-names \
        --database=asterisk \
        --execute="SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='asterisk' AND TABLE_NAME='dialup_calls' AND COLUMN_NAME='ended_at'"
)

if [ "$COUNT" = 0 ]; then
    /usr/bin/mysql \
        --database=asterisk \
        --execute='ALTER TABLE dialup_calls ADD COLUMN ended_at DATETIME NULL DEFAULT NULL'
elif [ "$COUNT" != 1 ]; then
    echo "FAIL: INVALID ENDED_AT SCHEMA"
    exit 33
fi

echo "PASS: RECONCILIATION SCHEMA READY"

echo
echo "=== PRIVATE PHP CTYPE VERIFICATION ==="

/usr/bin/php -r '
if (!extension_loaded("ctype") ||
    !function_exists("ctype_digit")) {
    exit(2);
}
echo "PASS: CTYPE ACTIVE IN SANDBOX\n";
'

echo
echo "=== ORIGINAL RECOVERY RECONCILIATION V02 ==="

rrc=0

timeout -k 2s 25s /usr/bin/php \
    /opt/dialup/priority_recovery_reconciliation_v02_staged.php \
    "$JOURNAL" \
    >"$DB/recon877.out" \
    2>"$DB/recon877.err" || rrc=$?

echo "RECONCILIATION_EXIT_CODE: $rrc"

grep -E \
'BASELINE_CALL_ID:|PASS:|ALERT:|RECOVERY_RECONCILIATION:|EVIDENCE_REVIEW_REQUIRED:|AUTO_DELETE:' \
"$DB/recon877.out" || true

if [ -s "$DB/recon877.err" ]; then
    echo "=== STDERR ==="
    cat "$DB/recon877.err"
fi

if [ "$rrc" -ne 2 ] ||
   ! grep -Fxq \
       'PASS: FIRST_WAVE_WORKER_CALL_BINDINGS' \
       "$DB/recon877.out" ||
   ! grep -Fxq \
       'PASS: BOTH_WAVE_CALL_SCOPE_MATCHES_JOURNAL' \
       "$DB/recon877.out" ||
   ! grep -Fxq \
       'RECOVERY_RECONCILIATION: MANUAL_REVIEW_REQUIRED' \
       "$DB/recon877.out" ||
   ! grep -Fxq \
       'AUTO_DELETE: DISABLED' \
       "$DB/recon877.out"; then

    echo "FAIL: RECOVERY RECONCILIATION"
    cat "$DB/recon877.out"
    exit 34
fi

AFTER=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

if [ "$BEFORE" != "$AFTER" ]; then
    echo "FAIL: RECOVERY JOURNAL MODIFIED"
    exit 35
fi

echo
echo "PASS: FIRST-WAVE WORKERS RECONCILED"
echo "PASS: DATABASE CALL SCOPE RECONCILED"
echo "PASS: RECOVERY JOURNAL UNCHANGED"
echo "PASS: MANUAL REVIEW STILL REQUIRED"

echo "V26_RECOVERY_RECONCILIATION: PASS"
echo
echo "=== PRIVATE MANUAL CLEARANCE TEST ==="

JOURNAL=/opt/dialup/priority_cycle_v23_state_staged.json
SCRIPT=/run/dialup-manual-clearance-878.php

test -f "$JOURNAL"
test ! -L "$JOURNAL"

cat > "$SCRIPT" <<'PHP878'
<?php
declare(strict_types=1);

function blockClearance(string $reason): void
{
    echo "CLEARANCE_RESULT: BLOCKED\n";
    echo "REASON: ".$reason."\n";
    exit(2);
}

if (
    $GLOBALS['argc'] !== 3 ||
    !preg_match('/^--cycle=([0-9a-f]{32})$/D', $GLOBALS['argv'][1], $cm) ||
    !preg_match('/^--sha=([0-9a-f]{64})$/D', $GLOBALS['argv'][2], $hm)
) {
    blockClearance('INVALID_MANUAL_CONFIRMATION');
}

$cycle = $cm[1];
$expectedHash = $hm[1];
$journal = '/opt/dialup/priority_cycle_v23_state_staged.json';

if (!is_dir('/run/dialup-private-db/data')) {
    blockClearance('SANDBOX_REQUIRED');
}

require '/etc/freepbx.conf';

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    if ($db->query('SELECT @@datadir')->fetchColumn() !==
        '/run/dialup-private-db/data/') {
        blockClearance('NOT_PRIVATE_DATABASE');
    }

    if ((int)$db->query('SELECT @@skip_networking')->fetchColumn() !== 1) {
        blockClearance('NETWORKING_NOT_DISABLED');
    }

    echo "PASS: ISOLATED DATABASE VERIFIED\n";

    $locks = [];

    foreach ([
        '/run/dialup-scheduler.lock',
        '/run/dialup-worker-pool.lock'
    ] as $path) {
        if (!is_file($path) || is_link($path)) {
            blockClearance('INVALID_CUTOVER_LOCK');
        }

        $handle = fopen($path, 'c+');

        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
            blockClearance('CUTOVER_LOCK_BUSY');
        }

        $locks[] = $handle;
    }

    $output = [];
    $rc = -1;

    exec(
        '/usr/bin/systemctl is-active --quiet '.
        'dialup-scheduler.service 2>&1',
        $output,
        $rc
    );

    if ($rc !== 3) {
        blockClearance('SCHEDULER_NOT_CONFIRMED_INACTIVE');
    }

    echo "PASS: EXCLUSIVE PRIVATE LOCKS HELD\n";

    if (
        !is_file($journal) ||
        is_link($journal) ||
        fileowner($journal) !== 0 ||
        (fileperms($journal) & 0077) !== 0 ||
        hash_file('sha256', $journal) !== $expectedHash
    ) {
        blockClearance('JOURNAL_INTEGRITY_MISMATCH');
    }

    $state = json_decode(file_get_contents($journal), true);

    if (
        !is_array($state) ||
        ($state['version'] ?? null) !== 23 ||
        ($state['cycle_id'] ?? null) !== $cycle ||
        ($state['phase'] ?? null) !== 'FIRST_WAVE_COLLECTING' ||
        ($state['manual_review_required'] ?? null) !== true ||
        ($state['reconciliation_required'] ?? null) !== true ||
        count($state['first_wave_assignments'] ?? []) !== 2 ||
        count($state['first_wave_call_ids'] ?? []) !== 0 ||
        count($state['second_wave_assignments'] ?? []) !== 0 ||
        count($state['second_wave_call_ids'] ?? []) !== 0
    ) {
        blockClearance('UNSUPPORTED_RECOVERY_SCOPE');
    }

    foreach (['first:0', 'first:1'] as $worker) {
        $record = $state['workers'][$worker] ?? [];

        if (
            ($record['state'] ?? null) !== 'exited' ||
            ($record['exit_code'] ?? null) !== 3 ||
            ($record['call_id'] ?? null) !== null
        ) {
            blockClearance('WORKER_RESULT_UNSAFE');
        }
    }

    echo "PASS: BOTH WORKERS GUARDED WITHOUT CALLS\n";

    $calls = (int)$db->query(
        'SELECT COUNT(*) FROM dialup_calls'
    )->fetchColumn();

    $inflight = (int)$db->query(
        "SELECT COUNT(*) FROM dialup_jobs ".
        "WHERE status IN ('reserved','calling')"
    )->fetchColumn();

    if ($calls !== 0 || $inflight !== 0) {
        blockClearance('ACTIVE_OR_UNRESOLVED_DATABASE_STATE');
    }

    echo "PASS: NO TEST CALLS OR INFLIGHT JOBS\n";

    $inspectorOutput = [];
    $inspectorRc = -1;

    exec(
        '/usr/bin/php '.
        '/opt/dialup/priority_cycle_recovery_inspector_v03_staged.php '.
        escapeshellarg($journal).' 2>&1',
        $inspectorOutput,
        $inspectorRc
    );

    if (
        $inspectorRc !== 2 ||
        !in_array(
            'RECOVERY_STATUS: ORPHANED_JOURNAL',
            $inspectorOutput,
            true
        ) ||
        in_array(
            'OWNER_PROCESS: POSSIBLY_ACTIVE',
            $inspectorOutput,
            true
        )
    ) {
        blockClearance('INSPECTOR_NOT_SAFE');
    }

    foreach ($inspectorOutput as $line) {
        if (
            strpos($line, 'WORKER: ') === 0 &&
            strpos($line, 'PROCESS=NOT_MATCHED') === false
        ) {
            blockClearance('WORKER_PROCESS_STILL_PRESENT');
        }
    }

    echo "PASS: OWNER AND WORKERS NOT ACTIVE\n";

    $reconOutput = [];
    $reconRc = -1;

    exec(
        '/usr/bin/php '.
        '/opt/dialup/priority_recovery_reconciliation_v02_staged.php '.
        escapeshellarg($journal).' 2>&1',
        $reconOutput,
        $reconRc
    );

    if (
        $reconRc !== 2 ||
        !in_array(
            'PASS: FIRST_WAVE_WORKER_CALL_BINDINGS',
            $reconOutput,
            true
        ) ||
        !in_array(
            'PASS: BOTH_WAVE_CALL_SCOPE_MATCHES_JOURNAL',
            $reconOutput,
            true
        ) ||
        !in_array(
            'RECOVERY_RECONCILIATION: MANUAL_REVIEW_REQUIRED',
            $reconOutput,
            true
        )
    ) {
        blockClearance('RECONCILIATION_NOT_VERIFIED');
    }

    echo "PASS: ORIGINAL RECONCILIATION VERIFIED\n";

    if (hash_file('sha256', $journal) !== $expectedHash) {
        blockClearance('JOURNAL_CHANGED_DURING_REVIEW');
    }

    $archiveDir = '/opt/dialup/recovery_archive_staged';

    if (is_link($archiveDir)) {
        blockClearance('ARCHIVE_DIRECTORY_UNSAFE');
    }

    if (!is_dir($archiveDir) &&
        !mkdir($archiveDir, 0700, false)) {
        blockClearance('ARCHIVE_CREATE_FAILED');
    }

    if ((fileperms($archiveDir) & 0077) !== 0) {
        blockClearance('ARCHIVE_PERMISSIONS_UNSAFE');
    }

    $archive = $archiveDir.'/'.$cycle.'-'.$expectedHash.'.json';

    if (file_exists($archive) || is_link($archive)) {
        blockClearance('ARCHIVE_ALREADY_EXISTS');
    }

    if (!rename($journal, $archive)) {
        blockClearance('ARCHIVE_RENAME_FAILED');
    }

    if (
        file_exists($journal) ||
        is_link($journal) ||
        hash_file('sha256', $archive) !== $expectedHash
    ) {
        blockClearance('ARCHIVE_VERIFICATION_FAILED');
    }

    echo "PASS: ORIGINAL JOURNAL ARCHIVED\n";
    echo "PASS: ARCHIVE HASH PRESERVED\n";
    echo "CLEARANCE_RESULT: ARCHIVED_SANDBOX_ONLY\n";
    echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";

} catch (Throwable $e) {
    blockClearance('VERIFICATION_EXCEPTION: '.$e->getMessage());
}
PHP878

/usr/bin/php -l "$SCRIPT"

CYCLE=$(
    /usr/bin/php -r '
    $s=json_decode(file_get_contents($argv[1]),true);
    echo $s["cycle_id"];
    ' "$JOURNAL"
)

HASH=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

echo
echo "=== TEST 1: INVALID CONFIRMATION ==="

bad_rc=0

/usr/bin/php "$SCRIPT" \
    "--cycle=$CYCLE" \
    "--sha=$(printf '%064d' 0)" \
    >"$DB/clearance-denied.out" 2>&1 || bad_rc=$?

echo "INVALID_CONFIRMATION_EXIT_CODE: $bad_rc"
cat "$DB/clearance-denied.out"

test "$bad_rc" -eq 2
grep -Fxq 'CLEARANCE_RESULT: BLOCKED' \
    "$DB/clearance-denied.out"
test -f "$JOURNAL"
test "$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)" = "$HASH"

echo "PASS: INVALID CONFIRMATION BLOCKED"
echo
echo "=== TEST 1B: BUSY WORKER-POOL LOCK ==="

busy_rc=0

(
    exec 9>>/run/dialup-worker-pool.lock
    flock -x 9

    /usr/bin/php "$SCRIPT" \
        "--cycle=$CYCLE" \
        "--sha=$HASH" \
        >"$DB/clearance-lock-busy.out" 2>&1
) || busy_rc=$?

echo "BUSY_LOCK_EXIT_CODE: $busy_rc"

grep -E \
'CLEARANCE_RESULT:|REASON:' \
"$DB/clearance-lock-busy.out" || true

test "$busy_rc" -eq 2

grep -Fxq 'REASON: CUTOVER_LOCK_BUSY' \
    "$DB/clearance-lock-busy.out"

test -f "$JOURNAL"
test "$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)" = "$HASH"

echo "PASS: BUSY LOCK BLOCKED CLEARANCE"

echo
echo "=== TEST 1C: INFLIGHT JOB ==="

JOB_INFO=$(
    /usr/bin/mysql --no-defaults \
        --batch --skip-column-names \
        --protocol=socket --socket="$SOCKET" \
        -u root asterisk \
        -e 'SELECT id,status FROM dialup_jobs ORDER BY id LIMIT 1'
)

IFS=$'\t' read -r JOB_ID JOB_STATUS <<< "$JOB_INFO"

if [[ ! "$JOB_ID" =~ ^[0-9]+$ ]] ||
   [[ ! "$JOB_STATUS" =~ ^[a-z_]+$ ]] ||
   [ "$JOB_STATUS" = calling ] ||
   [ "$JOB_STATUS" = reserved ]; then

    echo "FAIL: INVALID TEST JOB FIXTURE"
    exit 41
fi

/usr/bin/mysql --no-defaults \
    --protocol=socket --socket="$SOCKET" \
    -u root asterisk \
    -e "UPDATE dialup_jobs SET status='calling' WHERE id=$JOB_ID"

INFLIGHT=$(
    /usr/bin/mysql --no-defaults \
        --batch --skip-column-names \
        --protocol=socket --socket="$SOCKET" \
        -u root asterisk \
        -e "SELECT COUNT(*) FROM dialup_jobs WHERE id=$JOB_ID AND status='calling'"
)

test "$INFLIGHT" -eq 1
echo "PASS: PRIVATE INFLIGHT JOB FIXTURE"

inflight_rc=0

/usr/bin/php "$SCRIPT" \
    "--cycle=$CYCLE" \
    "--sha=$HASH" \
    >"$DB/clearance-inflight.out" 2>&1 || inflight_rc=$?

echo "INFLIGHT_JOB_EXIT_CODE: $inflight_rc"

grep -E \
'CLEARANCE_RESULT:|REASON:' \
"$DB/clearance-inflight.out" || true

test "$inflight_rc" -eq 2

grep -Fxq \
    'REASON: ACTIVE_OR_UNRESOLVED_DATABASE_STATE' \
    "$DB/clearance-inflight.out"

test -f "$JOURNAL"
test "$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)" = "$HASH"

echo "PASS: INFLIGHT JOB BLOCKED CLEARANCE"

echo
echo "=== RESTORE PRIVATE TEST FIXTURE ==="

/usr/bin/mysql --no-defaults \
    --protocol=socket --socket="$SOCKET" \
    -u root asterisk \
    -e "UPDATE dialup_jobs SET status='$JOB_STATUS' WHERE id=$JOB_ID"

REMAINING=$(
    /usr/bin/mysql --no-defaults \
        --batch --skip-column-names \
        --protocol=socket --socket="$SOCKET" \
        -u root asterisk \
        -e "SELECT COUNT(*) FROM dialup_jobs WHERE status IN ('reserved','calling')"
)

test "$REMAINING" -eq 0

echo "PASS: PRIVATE JOB STATE RESTORED"
echo "PASS: RECOVERY JOURNAL PRESERVED"
echo "CLEARANCE_NEGATIVE_GUARDS: PASS"


echo
echo "=== TEST 2: EXPLICIT PRIVATE CLEARANCE ==="

good_rc=0

/usr/bin/php "$SCRIPT" \
    "--cycle=$CYCLE" \
    "--sha=$HASH" \
    >"$DB/clearance-approved.out" 2>&1 || good_rc=$?

echo "MANUAL_CLEARANCE_EXIT_CODE: $good_rc"
cat "$DB/clearance-approved.out"

test "$good_rc" -eq 0

grep -Fxq \
    'CLEARANCE_RESULT: ARCHIVED_SANDBOX_ONLY' \
    "$DB/clearance-approved.out"

ARCHIVE="/opt/dialup/recovery_archive_staged/$CYCLE-$HASH.json"

test -f "$ARCHIVE"
test ! -L "$ARCHIVE"
test ! -e "$JOURNAL"

test "$(sha256sum "$ARCHIVE" | cut -d ' ' -f 1)" = "$HASH"

echo "PASS: PRIVATE JOURNAL CLEARED WITH AUDIT ARCHIVE"

echo
echo "=== TEST 3: WATCHDOG AFTER CLEARANCE ==="

wd_rc=0

timeout -k 2s 15s /bin/bash \
    /opt/dialup/priority_watchdog_v05_staged.sh \
    >"$DB/watchdog-after-clearance.out" 2>&1 || wd_rc=$?

echo "WATCHDOG_AFTER_CLEARANCE_EXIT_CODE: $wd_rc"

grep -E \
'WATCHDOG_RESULT:|CYCLE_JOURNAL_STATUS:|STALE_CALLS_TOTAL=' \
"$DB/watchdog-after-clearance.out" || true

test "$wd_rc" -eq 0
grep -Fxq 'WATCHDOG_RESULT: HEALTHY' \
    "$DB/watchdog-after-clearance.out"

echo "PASS: WATCHDOG HEALTHY AFTER CLEARANCE"

echo
echo "=== TEST 4: SAFE V26 RESTART ==="

vrc=0

timeout -k 3s 50s /usr/bin/php \
    /opt/dialup/priority_orchestrator_v26_staged.php \
    --preview \
    >"$DB/v26-restart-after-clearance.out" \
    2>"$DB/v26-restart-after-clearance.err" || vrc=$?

echo "V26_RESTART_EXIT_CODE: $vrc"

grep -E \
'CYCLE_JOURNAL:|STARTED_WORKER=|WORKER=[0-9]|GATE:|SECOND_WAVE_|^FAIL:' \
"$DB/v26-restart-after-clearance.out" || true

test "$vrc" -eq 1

grep -Fxq 'CYCLE_JOURNAL: CREATED' \
    "$DB/v26-restart-after-clearance.out"

grep -Fq 'WORKER=0 EXIT=3' \
    "$DB/v26-restart-after-clearance.out"

grep -Fq 'WORKER=1 EXIT=3' \
    "$DB/v26-restart-after-clearance.out"

grep -Fxq 'GATE: BLOCKED' \
    "$DB/v26-restart-after-clearance.out"

grep -Fxq 'SECOND_WAVE_AUTHORIZED: NO' \
    "$DB/v26-restart-after-clearance.out"

test -f "$JOURNAL"

test "$(sha256sum "$ARCHIVE" | cut -d ' ' -f 1)" = "$HASH"

echo "PASS: NEW V26 CYCLE ENTERED GUARDED FIRST WAVE"
echo "PASS: NEW CYCLE CREATED ITS OWN JOURNAL"
echo "PASS: PREVIOUS CYCLE AUDIT ARCHIVE UNCHANGED"

echo
echo "V26_PRIVATE_MANUAL_CLEARANCE: PASS"
echo "V26_SAFE_RESTART_AFTER_CLEARANCE: PASS"
echo "REAL_AMI_ORIGINATE: NOT EXECUTED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"

echo "AUTO_DELETE: DISABLED"
echo "CUTOVER_AUTHORIZED: NO"

echo "SECOND_WAVE_AUTHORIZED: NO"
echo "AMI_ORIGINATE: NOT EXECUTED"
echo "PRODUCTION_DATABASE: NOT USED"

echo "AMI_ORIGINATE: NOT EXECUTED"

echo "REAL_WORKERS_STARTED: 0"
echo "AMI_ORIGINATE: NOT EXECUTED"
echo "CUTOVER_AUTHORIZED: NO"
echo "REAL_AMI_CONNECTIONS: NONE"
echo "AMI_ORIGINATE: NOT EXECUTED"
echo "REAL_WORKERS_STARTED: 0"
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
