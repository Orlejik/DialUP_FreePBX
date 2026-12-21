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

echo "=== SAVE REAL FILES INSIDE PRIVATE MOUNT NAMESPACE ==="
for f in reservation.php live_test.php call_lifecycle.php ami_client.php; do
    test -f "/opt/dialup/$f"
    test ! -L "/opt/dialup/$f"
    cp "/opt/dialup/$f" "$COPY/$f.host932"
done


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
    cdr_cel_evidence_v01_staged.php \
    priority_manual_clearance_v01_sandbox_staged.php \
    priority_production_recovery_contract_v01_staged.sh \
    priority_production_clearance_preflight_v01_staged.sh \
    priority_live_channel_evidence_v01_staged.sh \
    priority_ami_channel_correlation_v01_staged.sh \
    priority_production_recovery_report_v03_staged.sh \
    priority_production_manual_recovery_gate_v02_staged.sh \
    priority_production_zero_call_scope_v02_staged.php \
    priority_production_manual_recovery_gate_v03_staged.sh \
    priority_production_reservation_evidence_v01_staged.php \
    priority_production_manual_recovery_gate_v04_staged.sh; do

    test -f "/opt/dialup/$name"
    test ! -L "/opt/dialup/$name"

    cp "/opt/dialup/$name" "$COPY/$name"
done

mount -t tmpfs -o size=32m,mode=0755 tmpfs /opt/dialup
cp "$COPY"/*.php /opt/dialup/
cp "$COPY/priority_production_recovery_contract_v01_staged.sh" /opt/dialup/
for name in \
    priority_production_clearance_preflight_v01_staged.sh \
    priority_live_channel_evidence_v01_staged.sh \
    priority_ami_channel_correlation_v01_staged.sh \
    priority_production_recovery_report_v03_staged.sh \
    priority_production_manual_recovery_gate_v02_staged.sh \
    priority_production_zero_call_scope_v02_staged.php \
    priority_production_manual_recovery_gate_v03_staged.sh \
    priority_production_reservation_evidence_v01_staged.php \
    priority_production_manual_recovery_gate_v04_staged.sh; do
    cp "$COPY/$name" "/opt/dialup/$name"
done
printf '%s\n' '6128efc41c68052d0365ce185339b678913ac51fe5d176a895d1ad285aa31b3b  /opt/dialup/priority_production_recovery_contract_v01_staged.sh' | sha256sum -c -
echo "PASS: ORIGINAL RECOVERY CONTRACT COPIED INTO SANDBOX"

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

    public function coreShowChannels()
    {
        return [];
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
cat >/run/private-systemctl <<'SYSTEMCTL906'
#!/bin/sh
case "${1:-}" in
    is-active) exit 3 ;;
    show)
        printf '%s\n' \
            'ActiveState=inactive' \
            'SubState=dead' \
            'MainPID=0'
        ;;
    *) exit 4 ;;
esac
SYSTEMCTL906
chmod 0755 /run/private-systemctl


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

cp /opt/dialup/priority_manual_clearance_v01_sandbox_staged.php "$SCRIPT"
printf '%s  %s\n' '86a4f88b4636ef2bceba1ca67ff59b2c4b8e1c1e320d5b4ca6398fa5ba11f9a2' "$SCRIPT" | sha256sum -c -
echo "PASS: VERSIONED SANDBOX CLEARANCE SOURCE"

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
echo
echo "=== PRODUCTION CONTRACT: ORPHAN JOURNAL TEST ==="

CONTRACT=/opt/dialup/priority_production_recovery_contract_v01_staged.sh

printf '%s\n' \
'6128efc41c68052d0365ce185339b678913ac51fe5d176a895d1ad285aa31b3b  /opt/dialup/priority_production_recovery_contract_v01_staged.sh' |
sha256sum -c -

test -f "$JOURNAL"
test ! -L "$JOURNAL"

BEFORE=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

contract_rc=0

timeout -k 2s 45s \
    /bin/bash "$CONTRACT" --check \
    >"$DB/contract886.out" \
    2>"$DB/contract886.err" || contract_rc=$?

echo "CONTRACT_EXIT_CODE: $contract_rc"

grep -E \
'^RECOVERY_STATUS:|^RECOVERY_RECONCILIATION:|^CONTRACT_RESULT:|^JOURNAL_PRESERVATION:|^MANUAL_CLEARANCE_AUTHORIZED:|^DISPATCH_AUTHORIZED:' \
"$DB/contract886.out" || true

if [ -s "$DB/contract886.err" ]; then
    echo "=== CONTRACT STDERR ==="
    cat "$DB/contract886.err"
fi

if [ "$contract_rc" -ne 2 ]; then
    echo "FAIL: CONTRACT DID NOT BLOCK RECOVERY"
    cat "$DB/contract886.out"
    exit 41
fi

for expected in \
    'RECOVERY_STATUS: ORPHANED_JOURNAL' \
    'RECOVERY_RECONCILIATION: MANUAL_REVIEW_REQUIRED' \
    'JOURNAL_PRESERVATION: REQUIRED' \
    'CONTRACT_RESULT: PENDING_MANUAL_RECOVERY' \
    'MANUAL_CLEARANCE_AUTHORIZED: NO' \
    'AUTO_DELETE: DISABLED' \
    'DISPATCH_AUTHORIZED: NO'; do

    if ! grep -Fxq "$expected" "$DB/contract886.out"; then
        echo "FAIL: MISSING CONTRACT RESULT: $expected"
        cat "$DB/contract886.out"
        exit 42
    fi
done

AFTER=$(sha256sum "$JOURNAL" | cut -d ' ' -f 1)

if [ "$BEFORE" != "$AFTER" ]; then
    echo "FAIL: CONTRACT MODIFIED JOURNAL"
    exit 43
fi

echo "PASS: ORPHAN JOURNAL DETECTED"
echo "PASS: DATABASE RECONCILIATION EXECUTED"
echo "PASS: MANUAL RECOVERY REQUIRED"
echo "PASS: RECOVERY JOURNAL UNCHANGED"
echo "PASS: CLEARANCE AND DISPATCH BLOCKED"

echo "PRODUCTION_CONTRACT_ORPHAN_TEST: PASS"
echo
echo "=== FINAL MANUAL RECOVERY INTEGRATION V11 ==="

GATE=/opt/dialup/priority_production_manual_recovery_gate_v02_staged.sh
REPORT=/opt/dialup/priority_production_recovery_report_v03_staged.sh
PREFLIGHT=/opt/dialup/priority_production_clearance_preflight_v01_staged.sh

printf '%s\n' \
'168b1584a3b5e77f42d1f8233cf3c6cda83ca93f597fd84f7b620a2c2a360963  /opt/dialup/priority_production_manual_recovery_gate_v02_staged.sh' \
'6a722b7a27b7318053e03294ab6d3837309384303901a8b0a53b4cd9d97d08be  /opt/dialup/priority_production_recovery_report_v03_staged.sh' |
sha256sum -c -

test -f "$JOURNAL"
test ! -L "$JOURNAL"

BEFORE906=$(sha256sum "$JOURNAL" | awk '{print $1}')

echo
echo "=== VERIFY PRIVATE DATABASE BEFORE SCHEMA UPDATE ==="

PRIVATE_DB_STATE=$(
    /usr/bin/mysql --no-defaults \
        --protocol=socket --socket="$SOCKET" \
        -u root --batch --skip-column-names \
        -e 'SELECT @@datadir,@@skip_networking'
)

printf '%s\n' "$PRIVATE_DB_STATE"

grep -Fq '/run/dialup-private-db/data/' <<< "$PRIVATE_DB_STATE"
grep -Eq $'\t1$' <<< "$PRIVATE_DB_STATE"

echo "PASS: ISOLATED DATABASE VERIFIED"

echo
echo "=== CREATE MISSING PRIVATE PREFLIGHT TABLES ==="

/usr/bin/mysql --no-defaults \
    --protocol=socket --socket="$SOCKET" \
    -u root asterisk <<'SQL906'
CREATE TABLE IF NOT EXISTS dialup_pending_completions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    call_id BIGINT UNSIGNED NOT NULL,
    applied_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dialup_channel_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    state VARCHAR(32) NOT NULL,
    released_at DATETIME NULL
) ENGINE=InnoDB;
SQL906

TABLE_COUNT906=$(
    /usr/bin/mysql --no-defaults \
        --protocol=socket --socket="$SOCKET" \
        -u root --batch --skip-column-names \
        -e "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA='asterisk'
            AND TABLE_NAME IN
            ('dialup_pending_completions',
             'dialup_channel_reservations')"
)

test "$TABLE_COUNT906" -eq 2

echo "PASS: TWO PRIVATE PREFLIGHT TABLES CREATED"

echo
echo "=== VERIFY DEFAULT MYSQL CLIENT IS PRIVATE ==="

DEFAULT_DB_STATE=$(
    /usr/bin/mysql --batch --skip-column-names \
        --database=asterisk \
        --execute='SELECT @@datadir,@@skip_networking'
)

printf '%s\n' "$DEFAULT_DB_STATE"

grep -Fq '/run/dialup-private-db/data/' <<< "$DEFAULT_DB_STATE"
grep -Eq $'\t1$' <<< "$DEFAULT_DB_STATE"

echo "PASS: PREFLIGHT MYSQL CLIENT IS PRIVATE"

echo
echo "=== PRIVATE ASTERISK CLI ==="

cat >/run/private-asterisk906 <<'ASTERISK906'
#!/bin/sh
if [ "$#" -ne 2 ] || [ "$1" != "-rx" ]; then
    exit 3
fi

case "$2" in
    "core show channels count")
        printf '%s\n' \
            '0 active channels' \
            '0 active calls' \
            '0 calls processed'
        ;;
    "core show channels concise")
        exit 0
        ;;
    *)
        exit 3
        ;;
esac
ASTERISK906

chmod 0755 /run/private-asterisk906
test -f /usr/sbin/asterisk
mount --bind /run/private-asterisk906 /usr/sbin/asterisk

echo "PASS: PRIVATE ASTERISK CLI INSTALLED"

echo
echo "=== PRIVATE SCHEDULER STATE ==="

PRIVATE_SYSTEMD906=$(
    /usr/bin/systemctl show dialup-scheduler.service \
        -p ActiveState -p SubState -p MainPID
)

printf '%s\n' "$PRIVATE_SYSTEMD906"

for required in \
    'ActiveState=inactive' \
    'SubState=dead' \
    'MainPID=0'; do
    grep -Fxq "$required" <<< "$PRIVATE_SYSTEMD906"
done

echo "PASS: PRIVATE SCHEDULER INACTIVE"

echo
echo "=== DATABASE PREFLIGHT ==="

PRE_RC=0

timeout -k 2s 25s \
    bash "$PREFLIGHT" --check \
    >"$DB/preflight906.out" 2>&1 || PRE_RC=$?

echo "PREFLIGHT_EXIT_CODE: $PRE_RC"

grep -E \
'^DATABASE_READ:|^CALLS_NONTERMINAL=|^PENDING_UNAPPLIED=|^CHANNEL_UNRELEASED=|^JOBS_INFLIGHT=|^PREFLIGHT_RESULT:' \
"$DB/preflight906.out" || true

if [ "$PRE_RC" -ne 2 ] ||
   ! grep -Fxq 'DATABASE_READ: PASS' \
       "$DB/preflight906.out"; then

    echo "FAIL: PRIVATE DATABASE PREFLIGHT"
    tail -n 55 "$DB/preflight906.out"
    exit 61
fi

echo "PASS: PRIVATE DATABASE PREFLIGHT"

echo
echo "=== UNIFIED RECOVERY REPORT V03 ==="

REPORT_RC=0

timeout -k 3s 90s \
    bash "$REPORT" --check \
    >"$DB/report906.out" 2>&1 || REPORT_RC=$?

echo "REPORT_EXIT_CODE: $REPORT_RC"

grep -E \
'^DATABASE_READ:|^AMI_CORE_SHOW_CHANNELS:|^SCHEDULER_ISOLATION:|^CONTRACT_RESULT:|^REPORT_RESULT:|^REPORT_BLOCKER:' \
"$DB/report906.out" || true

test "$REPORT_RC" -eq 2

for required in \
    'DATABASE_READ: PASS' \
    'AMI_CORE_SHOW_CHANNELS: SUCCESS' \
    'SCHEDULER_ISOLATION: VERIFIED_INACTIVE' \
    'CONTRACT_RESULT: PENDING_MANUAL_RECOVERY' \
    'REPORT_RESULT: PENDING_MANUAL_RECOVERY'; do

    if ! grep -Fxq "$required" "$DB/report906.out"; then
        echo "FAIL: RECOVERY REPORT EXPECTATION: $required"
        tail -n 65 "$DB/report906.out"
        exit 62
    fi
done

echo "PASS: REPORT V03 PENDING MANUAL RECOVERY"

echo
echo "=== MANUAL RECOVERY GATE V02 ==="

GATE_RC=0

timeout -k 3s 110s \
    bash "$GATE" --check \
    >"$DB/gate906.out" 2>&1 || GATE_RC=$?

echo "GATE_EXIT_CODE: $GATE_RC"

grep -E \
'^LOCK=|^EXCLUSIVE_RECOVERY_LOCKS:|^UNIFIED_REPORT_EXIT_CODE:|^RECOVERY_EVIDENCE:|^RECOVERY_GATE_RESULT:|^BLOCKER:' \
"$DB/gate906.out" || true

test "$GATE_RC" -eq 2

for required in \
    'EXCLUSIVE_RECOVERY_LOCKS: HELD_DURING_EVIDENCE' \
    'UNIFIED_REPORT_EXIT_CODE: 2' \
    'RECOVERY_EVIDENCE: COLLECTED' \
    'RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED' \
    'OPERATOR_APPROVAL: NOT_OBTAINED' \
    'PRODUCTION_CLEARANCE_AUTHORIZED: NO' \
    'JOURNAL_DELETION: DISABLED'; do

    if ! grep -Fxq "$required" "$DB/gate906.out"; then
        echo "FAIL: MANUAL GATE EXPECTATION: $required"
        tail -n 65 "$DB/gate906.out"
        exit 63
    fi
done

for lock in \
    /var/run/dialup-scheduler.lock \
    /run/dialup-worker-pool.lock \
    /run/dialup-priority-orchestrator-staged.lock; do

    grep -Fxq \
        "LOCK=$lock STATUS=EXCLUSIVE_HELD" \
        "$DB/gate906.out"
done

echo "PASS: ALL THREE RECOVERY LOCKS HELD"
echo "PASS: MANUAL RECOVERY REVIEW REACHED"
echo
echo "=== ZERO-CALL GATE V03 INTEGRATION ==="

SCOPE913=/opt/dialup/priority_production_zero_call_scope_v02_staged.php
GATE913=/opt/dialup/priority_production_manual_recovery_gate_v03_staged.sh

test -f "$JOURNAL"
test ! -L "$JOURNAL"

HASH913_BEFORE=$(sha256sum "$JOURNAL" | awk '{print $1}')

echo
echo "=== DIRECT ZERO-CALL CLASSIFICATION ==="

SCOPE913_RC=0

/usr/bin/php "$SCOPE913" --check \
    >"$DB/scope913.out" 2>&1 || SCOPE913_RC=$?

echo "SCOPE_EXIT_CODE: $SCOPE913_RC"

grep -E \
'^SCOPE_CLASSIFICATION:|^SCOPE_RESULT:|^INDEPENDENT_CALL_ABSENCE_PROVEN:' \
"$DB/scope913.out" || true

if [ "$SCOPE913_RC" -ne 2 ] ||
   ! grep -Fxq \
       'SCOPE_RESULT: ZERO_CALL_CANDIDATE' "$DB/scope913.out" ||
   ! grep -Fxq \
       "JOURNAL_SHA256: $HASH913_BEFORE" "$DB/scope913.out"; then

    echo "FAIL: ZERO_CALL_SCOPE_CLASSIFICATION"
    cat "$DB/scope913.out"
    exit 71
fi

echo "PASS: PRIVATE ZERO-CALL CANDIDATE"

echo
echo "=== INTEGRATED MANUAL RECOVERY GATE V03 ==="

GATE913_RC=0

timeout -k 3s 110s \
    bash "$GATE913" --check \
    >"$DB/gate913.out" 2>&1 || GATE913_RC=$?

echo "GATE_V03_EXIT_CODE: $GATE913_RC"

grep -E \
'^LOCK=|^EXCLUSIVE_RECOVERY_LOCKS:|^ZERO_CALL_SCOPE_EXIT_CODE:|^SCOPE_RESULT:|^ZERO_CALL_SCOPE_VERIFICATION:|^UNIFIED_REPORT_EXIT_CODE:|^RECOVERY_GATE_RESULT:|^BLOCKER:' \
"$DB/gate913.out" || true

if [ "$GATE913_RC" -ne 2 ]; then
    echo "FAIL: GATE_EXIT_CODE_UNEXPECTED"
    tail -n 70 "$DB/gate913.out"
    exit 72
fi

for EXPECTED in \
    'EXCLUSIVE_RECOVERY_LOCKS: HELD_DURING_EVIDENCE' \
    'ZERO_CALL_SCOPE_EXIT_CODE: 2' \
    'SCOPE_RESULT: ZERO_CALL_CANDIDATE' \
    'ZERO_CALL_SCOPE_VERIFICATION: PASS' \
    'ZERO_CALL_SCOPE_STATUS: CANDIDATE_ONLY' \
    'UNIFIED_REPORT_EXIT_CODE: 2' \
    'RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED' \
    'OPERATOR_APPROVAL: NOT_OBTAINED' \
    'PRODUCTION_CLEARANCE_AUTHORIZED: NO' \
    'JOURNAL_DELETION: DISABLED'; do

    if ! grep -Fxq "$EXPECTED" "$DB/gate913.out"; then
        echo "FAIL: GATE_EXPECTATION: $EXPECTED"
        tail -n 75 "$DB/gate913.out"
        exit 73
    fi
done

for LOCK in \
    /var/run/dialup-scheduler.lock \
    /run/dialup-worker-pool.lock \
    /run/dialup-priority-orchestrator-staged.lock; do

    grep -Fxq \
        "LOCK=$LOCK STATUS=EXCLUSIVE_HELD" \
        "$DB/gate913.out"
done

test -f "$JOURNAL"
test ! -L "$JOURNAL"

HASH913_AFTER=$(sha256sum "$JOURNAL" | awk '{print $1}')

test "$HASH913_BEFORE" = "$HASH913_AFTER"

echo "PASS: ALL THREE EXCLUSIVE LOCKS VERIFIED"
echo "PASS: ZERO-CALL SCOPE VERIFIED UNDER LOCKS"
echo "PASS: ORIGINAL JOURNAL PRESERVED"
echo "PASS: MANUAL CLEARANCE STILL BLOCKED"

echo "MANUAL_RECOVERY_GATE_V03_SANDBOX: PASS"
echo
echo "=== GATE V04 PRIVATE INTEGRATION TEST ==="

GATE932=/opt/dialup/priority_production_manual_recovery_gate_v04_staged.sh

mysql932() {
    timeout -k 2s 18s /usr/bin/mysql --no-defaults \
        --protocol=socket --socket="$SOCKET" --user=root \
        --batch --skip-column-names --execute="$1"
}

DB932=$(mysql932 "SELECT @@datadir, @@skip_networking;")
printf '%s\n' "$DB932"

grep -Fq '/run/dialup-private-db/data/' <<< "$DB932"
grep -Eq $'\t1$' <<< "$DB932"

echo "PASS: PRIVATE DATABASE ISOLATED"

HASH932=$(sha256sum "$JOURNAL" | awk '{print $1}')

mkdir -p /run/dialup-mocks932
chmod 0700 /run/dialup-mocks932

for f in reservation.php live_test.php call_lifecycle.php ami_client.php; do
    cp "/opt/dialup/$f" "/run/dialup-mocks932/$f"
    cp "$COPY/$f.host932" "/opt/dialup/$f"
done

printf '%s\n' \
'7ccbed78d083001ab8c355f037b39c37e419ff5e72652993c02ba7588e1206a9  /opt/dialup/live_test.php' \
'ba9445790a2a3562cdb03c19e102b0a4773c0bc5f35f15151c76f3766c5b3b7e  /opt/dialup/reservation.php' \
'92d3b4243149a6dbdd90fe4de7bd7e7346ab73326ad12567af23ff78803d4cbc  /opt/dialup/call_lifecycle.php' \
'af34bb6a256935174155ac36e32a8627693c7edcc6976f221f8d922d3a1ef3e1  /opt/dialup/ami_client.php' |
sha256sum -c -

echo "PASS: ORIGINAL SOURCES VERIFIED PRIVATELY"

cat >/run/dialup-private-hook932.php <<'PHPHOOK932'
<?php
$p = '/opt/dialup/priority_production_manual_recovery_gate_v04_staged.sh';
$s = file_get_contents($p);

$anchor = 'echo "=== UNIFIED RECOVERY EVIDENCE ==="';

$hook = <<<'HOOK932'
test -f /run/dialup-mocks932/ami_client.php || exit 2
cp /run/dialup-mocks932/ami_client.php /opt/dialup/ami_client.php
echo "SANDBOX_AMI_MOCK_RESTORED: YES"
HOOK932;

if (!is_string($s) ||
    hash('sha256', $s) !== '18e9b5c7ac407d6d430dc4ebfd5455ae64bef1158ccfae3dd2e4da6fa859ae10' ||
    substr_count($s, $anchor) !== 1) {
    fwrite(STDERR, "FAIL: PRIVATE_HOOK_VERIFICATION\n");
    exit(1);
}

$s = str_replace($anchor, $hook."\n".$anchor, $s);

if (file_put_contents($p, $s) !== strlen($s)) {
    exit(2);
}

echo "PASS: PRIVATE AMI HOOK\n";
PHPHOOK932

php /run/dialup-private-hook932.php
bash -n "$GATE932"

echo
echo "=== POSITIVE CASE ==="

PRC932=0
timeout -k 3s 115s bash "$GATE932" --check \
    >"$DB/gate932-positive.out" 2>&1 || PRC932=$?

echo "POSITIVE_GATE_EXIT_CODE: $PRC932"

grep -E \
'^POST_BASELINE_RESERVATIONS:|^BASELINE_EVIDENCE_RESULT:|^RESERVATION_EVIDENCE_VERIFICATION:|^SANDBOX_AMI_MOCK_RESTORED:|^AMI_CORE_SHOW_CHANNELS:|^RECOVERY_GATE_RESULT:' \
"$DB/gate932-positive.out" || true

test "$PRC932" -eq 2

for x in \
    'EXCLUSIVE_RECOVERY_LOCKS: HELD_DURING_EVIDENCE' \
    'ZERO_CALL_SCOPE_VERIFICATION: PASS' \
    'POST_BASELINE_RESERVATIONS: 0' \
    'RESERVATION_EVIDENCE_VERIFICATION: PASS' \
    'SANDBOX_AMI_MOCK_RESTORED: YES' \
    'AMI_CORE_SHOW_CHANNELS: SUCCESS' \
    'RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED' \
    'PRODUCTION_CLEARANCE_AUTHORIZED: NO'; do

    grep -Fxq "$x" "$DB/gate932-positive.out" || {
        echo "FAIL: POSITIVE_EXPECTATION: $x"
        tail -n 80 "$DB/gate932-positive.out"
        exit 81
    }
done

for lock in \
    /var/run/dialup-scheduler.lock \
    /run/dialup-worker-pool.lock \
    /run/dialup-priority-orchestrator-staged.lock; do
    grep -Fxq \
        "LOCK=$lock STATUS=EXCLUSIVE_HELD" \
        "$DB/gate932-positive.out"
done

echo "PASS: GATE V04 POSITIVE"

echo
echo "=== NEGATIVE CASE: PRIVATE NEW CALL ROW ==="

for f in reservation.php live_test.php call_lifecycle.php ami_client.php; do
    cp "$COPY/$f.host932" "/opt/dialup/$f"
done

BASE932=$(php -r '
$j=json_decode(file_get_contents(
    "/opt/dialup/priority_cycle_v23_state_staged.json"
),true);
if (!is_array($j) || !is_int($j["baseline_call_id"] ?? null)) {
    exit(2);
}
echo $j["baseline_call_id"];
')

MAX932=$(mysql932 \
    'SELECT COALESCE(MAX(id),0) FROM asterisk.dialup_calls;')

echo "JOURNAL_BASELINE: $BASE932"
echo "PRIVATE_MAX_BEFORE: $MAX932"

test "$BASE932" = "$MAX932"

echo "=== PRIVATE MINIMAL SCHEMA CHECK ==="

SCHEMA932=$(mysql932 "
SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION)
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA='asterisk'
AND TABLE_NAME='dialup_calls';
")

echo "PRIVATE_CALL_COLUMNS: $SCHEMA932"

echo "=== INSERT ONLY INTO PRIVATE MYSQL ==="

NEW932=$(mysql932 "
INSERT INTO asterisk.dialup_calls
(status,ended_at,updated_at,queue_id,job_id)
VALUES ('failed',NOW(),NOW(),104,200);
SELECT LAST_INSERT_ID();
")

[[ "$NEW932" =~ ^[1-9][0-9]*$ ]]
test "$NEW932" -gt "$BASE932"

echo "PRIVATE_NEW_CALL_ID: $NEW932"

NRC932=0
timeout -k 3s 60s bash "$GATE932" --check \
    >"$DB/gate932-negative.out" 2>&1 || NRC932=$?

echo "NEGATIVE_GATE_EXIT_CODE: $NRC932"

grep -E \
'^POST_BASELINE_RESERVATIONS:|^BASELINE_EVIDENCE_RESULT:|^BLOCKER:|^RECOVERY_GATE_RESULT:' \
"$DB/gate932-negative.out" || true

test "$NRC932" -eq 2

grep -Fxq \
    'BASELINE_EVIDENCE_RESULT: BLOCKED_NEW_RESERVATIONS_PRESENT' \
    "$DB/gate932-negative.out"

grep -Fxq \
    'BLOCKER: RESERVATION_BASELINE_NOT_VERIFIED' \
    "$DB/gate932-negative.out"

grep -Fxq \
    'RECOVERY_GATE_RESULT: BLOCKED' \
    "$DB/gate932-negative.out"

if grep -Fxq 'RESERVATION_EVIDENCE_VERIFICATION: PASS' \
    "$DB/gate932-negative.out"; then
    echo "FAIL: NEGATIVE_FALSE_POSITIVE"
    exit 82
fi

echo "PASS: GATE V04 NEGATIVE"

DELETED932=$(mysql932 "
DELETE FROM asterisk.dialup_calls
WHERE id=$NEW932 AND status='failed';
SELECT ROW_COUNT();
")

test "$DELETED932" = 1
test "$(sha256sum "$JOURNAL" | awk '{print $1}')" = "$HASH932"

for f in reservation.php live_test.php call_lifecycle.php ami_client.php; do
    cp "/run/dialup-mocks932/$f" "/opt/dialup/$f"
done

echo "PASS: PRIVATE ROW REMOVED"
echo "PASS: JOURNAL UNCHANGED"
echo "PASS: SANDBOX MOCKS RESTORED"

echo "MANUAL_RECOVERY_GATE_V04_POSITIVE_SANDBOX: PASS"
echo "MANUAL_RECOVERY_GATE_V04_NEGATIVE_SANDBOX: PASS"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"

echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "CUTOVER_AUTHORIZED: NO"


echo
echo "=== JOURNAL PRESERVATION ==="

test -f "$JOURNAL"
test ! -L "$JOURNAL"

AFTER906=$(sha256sum "$JOURNAL" | awk '{print $1}')

test "$BEFORE906" = "$AFTER906"

echo "PASS: RECOVERY JOURNAL UNCHANGED"
echo "PASS: AUTOMATIC CLEARANCE BLOCKED"

echo
echo "MANUAL_RECOVERY_GATE_POSITIVE_SANDBOX: PASS"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "CUTOVER_AUTHORIZED: NO"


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
