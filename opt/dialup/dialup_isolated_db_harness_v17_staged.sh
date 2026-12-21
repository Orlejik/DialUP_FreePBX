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
    priority_production_manual_recovery_gate_v04_staged.sh \
    priority_production_manual_recovery_gate_v05_staged.sh \
    priority_manual_clearance_v02_sandbox_staged.sh \
    priority_production_manual_archive_v01_staged.sh \
    priority_production_manual_archive_v03_staged.sh; do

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
    priority_production_manual_recovery_gate_v04_staged.sh \
    priority_production_manual_recovery_gate_v05_staged.sh \
    priority_manual_clearance_v02_sandbox_staged.sh \
    priority_production_manual_archive_v01_staged.sh \
    priority_production_manual_archive_v03_staged.sh; do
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

cat > /run/dialup-test945.b64 <<'B64TEST945'
c2V0IC1ldW8gcGlwZWZhaWwKCmVjaG8KZWNobyAiPT09IFBSSVZBVEUgTUFOVUFMIEFSQ0hJVkUg
SU5URUdSQVRJT04gPT09IgoKOiAiJHtTT0NLRVQ6P1BSSVZBVEVfU09DS0VUX1JFUVVJUkVEfSIK
OiAiJHtDT1BZOj9QUklWQVRFX1NPVVJDRV9ESVJFQ1RPUllfUkVRVUlSRUR9Igo6ICIke0RCOj9Q
UklWQVRFX0RBVEFCQVNFX0RJUkVDVE9SWV9SRVFVSVJFRH0iCgp0ZXN0ICIkU09DS0VUIiA9IC9y
dW4vZGlhbHVwLXByaXZhdGUtZGIvbXlzcWwuc29jawp0ZXN0ICIkQ09QWSIgPSAvcnVuL3ByaXZh
dGUtcGxhbm5lci1zb3VyY2UKClRPT0w5NDU9L29wdC9kaWFsdXAvcHJpb3JpdHlfbWFudWFsX2Ns
ZWFyYW5jZV92MDJfc2FuZGJveF9zdGFnZWQuc2gKSjk0NT0vb3B0L2RpYWx1cC9wcmlvcml0eV9j
eWNsZV92MjNfc3RhdGVfc3RhZ2VkLmpzb24KCmZvciBQOTQ1IGluIC9vcHQvZGlhbHVwIC9ydW4g
L3Zhci9saWIvbXlzcWw7IGRvCiAgICBhd2sgLXYgcD0iJFA5NDUiICcKICAgICAgICAkNT09cCAm
JiAvIC0gdG1wZnMgLyB7Zm91bmQ9MX0KICAgICAgICBFTkQge2V4aXQgIWZvdW5kfQogICAgJyAv
cHJvYy9zZWxmL21vdW50aW5mbwpkb25lCgpEQlBST09GOTQ1PSQoCiAgICAvdXNyL2Jpbi9teXNx
bCAtLW5vLWRlZmF1bHRzIFwKICAgICAgICAtLXByb3RvY29sPXNvY2tldCAtLXNvY2tldD0iJFNP
Q0tFVCIgXAogICAgICAgIC0tdXNlcj1yb290IC0tYmF0Y2ggLS1za2lwLWNvbHVtbi1uYW1lcyBc
CiAgICAgICAgLS1leGVjdXRlPSJTRUxFQ1QgQEBkYXRhZGlyLEBAc2tpcF9uZXR3b3JraW5nOyIK
KQoKZ3JlcCAtRnEgJy9ydW4vZGlhbHVwLXByaXZhdGUtZGIvZGF0YS8nIDw8PCAiJERCUFJPT0Y5
NDUiCmdyZXAgLUVxICQnXHQxJCcgPDw8ICIkREJQUk9PRjk0NSIKCmVjaG8gIlBBU1M6IFNIQVJF
RCBQUklWQVRFIFNIRUxMIENPTlRFWFQiCmVjaG8gIlBBU1M6IFBSSVZBVEUgRklMRVNZU1RFTSBB
TkQgREFUQUJBU0UgVkVSSUZJRUQiCgp0ZXN0IC1mICIkSjk0NSIKdGVzdCAhIC1MICIkSjk0NSIK
CkhBU0g5NDU9JChzaGEyNTZzdW0gIiRKOTQ1IiB8IGF3ayAne3ByaW50ICQxfScpCgpDWUNMRTk0
NT0kKHBocCAtciAnCiAgICAkaj1qc29uX2RlY29kZShmaWxlX2dldF9jb250ZW50cygKICAgICAg
ICAiL29wdC9kaWFsdXAvcHJpb3JpdHlfY3ljbGVfdjIzX3N0YXRlX3N0YWdlZC5qc29uIgogICAg
KSx0cnVlKTsKCiAgICAkYz1pc19hcnJheSgkaikgPyAoJGpbImN5Y2xlX2lkIl0gPz8gbnVsbCkg
OiBudWxsOwoKICAgIGlmICghaXNfc3RyaW5nKCRjKSB8fAogICAgICAgIHByZWdfbWF0Y2goIi9e
WzAtOWEtZl17MzJ9JC9EIiwkYykhPT0xIHx8CiAgICAgICAgKCRqWyJ2ZXJzaW9uIl0gPz8gbnVs
bCkhPT0yMykgewogICAgICAgIGV4aXQoMik7CiAgICB9CgogICAgZWNobyAkYzsKJykKCkRFU1Q5
NDU9Ii9vcHQvZGlhbHVwL3JlY292ZXJ5X2FyY2hpdmVfc3RhZ2VkLyRDWUNMRTk0NS0kSEFTSDk0
NS5qc29uIgoKdGVzdCAhIC1lICIkREVTVDk0NSIKdGVzdCAhIC1MICIkREVTVDk0NSIKCm1rZGly
IC1wIC9ydW4vYXJjaGl2ZTk0NS9tb2NrcwpjaG1vZCAwNzAwIC9ydW4vYXJjaGl2ZTk0NSAvcnVu
L2FyY2hpdmU5NDUvbW9ja3MKCmVjaG8KZWNobyAiPT09IFBSRVBBUkUgT1JJR0lOQUwgU09VUkNF
UyBJTiBQUklWQVRFIE5BTUVTUEFDRSA9PT0iCgpmb3IgRjk0NSBpbiByZXNlcnZhdGlvbi5waHAg
bGl2ZV90ZXN0LnBocCBjYWxsX2xpZmVjeWNsZS5waHAgYW1pX2NsaWVudC5waHA7IGRvCiAgICB0
ZXN0IC1mICIkQ09QWS8kRjk0NS5ob3N0OTMyIgogICAgY3AgIi9vcHQvZGlhbHVwLyRGOTQ1IiAi
L3J1bi9hcmNoaXZlOTQ1L21vY2tzLyRGOTQ1IgogICAgY3AgIiRDT1BZLyRGOTQ1Lmhvc3Q5MzIi
ICIvb3B0L2RpYWx1cC8kRjk0NSIKZG9uZQoKcHJpbnRmICclc1xuJyBcCidiYTk0NDU3OTBhMmEz
NTYyY2RiMDNjMTllMTAyYjBhNDc3M2MwYmM1ZjM1ZjE1MTUxYzc2ZjM3NjZjNWIzYjdlICAvb3B0
L2RpYWx1cC9yZXNlcnZhdGlvbi5waHAnIFwKJzdjY2JlZDc4ZDA4MzAwMWFiOGMzNTVmMDM3YjM5
YzM3ZTQxOWZmNWU3MjY1Mjk5M2MwMmJhNzU4OGUxMjA2YTkgIC9vcHQvZGlhbHVwL2xpdmVfdGVz
dC5waHAnIFwKJzkyZDNiNDI0MzE0OWE2ZGJkZDkwZmU0ZGU3YmQ3ZTczNDZhYjczMzI2YWQxMjU2
N2FmMjNmZjc4ODAzZDRjYmMgIC9vcHQvZGlhbHVwL2NhbGxfbGlmZWN5Y2xlLnBocCcgXAonYWYz
NGJiNmEyNTY5MzUxNzQxNTVhYzM2ZTMyYTg2Mjc2OTNjN2VkY2M2OTc2ZjIyMWY4ZDkyMmQzYTFl
ZjNlMSAgL29wdC9kaWFsdXAvYW1pX2NsaWVudC5waHAnIHwKc2hhMjU2c3VtIC1jIC0KCnRlc3Qg
LXggL3J1bi9wcml2YXRlLWFzdGVyaXNrOTA2CgpjYXQgPiAvcnVuL2FyY2hpdmU5NDUvYXN0ZXJp
c2sgPDwnQVNUOTQ1JwojIS9iaW4vYmFzaApzZXQgLWV1byBwaXBlZmFpbAoKaWYgWyAiJCMiIC1l
cSAyIF0gJiYKICAgWyAiJDEiID0gIi1yeCIgXSAmJgogICBbICIkMiIgPSAiY29yZSBzaG93IGNo
YW5uZWxzIGNvdW50IiBdOyB0aGVuCgogICAgaWYgWyAtZiAvcnVuL2FyY2hpdmU5NDUvYWN0aXZl
IF07IHRoZW4KICAgICAgICBwcmludGYgJzEgYWN0aXZlIGNoYW5uZWxzXG4xIGFjdGl2ZSBjYWxs
c1xuJwogICAgZWxzZQogICAgICAgIHByaW50ZiAnMCBhY3RpdmUgY2hhbm5lbHNcbjAgYWN0aXZl
IGNhbGxzXG4nCiAgICBmaQoKICAgIGV4aXQgMApmaQoKZXhlYyAvcnVuL3ByaXZhdGUtYXN0ZXJp
c2s5MDYgIiRAIgpBU1Q5NDUKCmNobW9kIDA3MDAgL3J1bi9hcmNoaXZlOTQ1L2FzdGVyaXNrCmJh
c2ggLW4gL3J1bi9hcmNoaXZlOTQ1L2FzdGVyaXNrCgptb3VudCAtLWJpbmQgL3J1bi9hcmNoaXZl
OTQ1L2FzdGVyaXNrIC91c3Ivc2Jpbi9hc3RlcmlzawoKZWNobyAiUEFTUzogUFJJVkFURSBBU1RF
UklTSyBGSVhUVVJFIElOU1RBTExFRCIKCmVjaG8KZWNobyAiPT09IFNBTkRCT1gtT05MWSBHQVRF
IEhPT0tTID09PSIKCmNhdCA+IC9ydW4vYXJjaGl2ZTk0NS9wYXRjaC5waHAgPDwnUEhQX1BBVENI
OTQ1Jwo8P3BocApkZWNsYXJlKHN0cmljdF90eXBlcz0xKTsKCiRwPScvb3B0L2RpYWx1cC9wcmlv
cml0eV9tYW51YWxfY2xlYXJhbmNlX3YwMl9zYW5kYm94X3N0YWdlZC5zaCc7CiRzPWZpbGVfZ2V0
X2NvbnRlbnRzKCRwKTsKCmlmICghaXNfc3RyaW5nKCRzKSB8fAogICAgaGFzaCgnc2hhMjU2Jywk
cykhPT0KICAgICdjZmZjYWExNDA5ZDU3ZTgxODhhMGZmMmZhY2RkOTE0OGU1M2VkNTIyNjA0ZTZj
MGIxYTVjZDZmMzdjZmY0NDQ0JykgewogICAgZXhpdCgyKTsKfQoKJHJlcG9ydD0nZWNobyAiPT09
IFVOSUZJRUQgUkVDT1ZFUlkgRVZJREVOQ0UgPT09Iic7CiRmaW5hbD0nZWNobyAiPT09IEZJTkFM
IFJFU0VSVkFUSU9OIFJFQ0hFQ0sgVU5ERVIgTE9DS1MgPT09Iic7CiRhcmNoaXZlPSdlY2hvICI9
PT0gTE9DSy1IRUxEIFNBTkRCT1ggQVJDSElWRSA9PT0iJzsKCmZvcmVhY2ggKFskcmVwb3J0LCRm
aW5hbCwkYXJjaGl2ZV0gYXMgJGFuY2hvcikgewogICAgaWYgKHN1YnN0cl9jb3VudCgkcywkYW5j
aG9yKSE9PTEpIHsKICAgICAgICBmd3JpdGUoU1RERVJSLCJGQUlMOiBQUklWQVRFX1BBVENIX0FO
Q0hPUlxuIik7CiAgICAgICAgZXhpdCgyKTsKICAgIH0KfQoKJHJlcG9ydEhvb2s9PDw8J1JFUE9S
VDk0NScKY3AgL3J1bi9hcmNoaXZlOTQ1L21vY2tzL2FtaV9jbGllbnQucGhwIC9vcHQvZGlhbHVw
L2FtaV9jbGllbnQucGhwCmVjaG8gIlNBTkRCT1hfQU1JX01PQ0tfUkVTVE9SRUQ6IFlFUyIKUkVQ
T1JUOTQ1OwoKJGZpbmFsSG9vaz08PDwnRklOQUw5NDUnCmNwIC9ydW4vcHJpdmF0ZS1wbGFubmVy
LXNvdXJjZS9hbWlfY2xpZW50LnBocC5ob3N0OTMyIFwKICAgIC9vcHQvZGlhbHVwL2FtaV9jbGll
bnQucGhwCgpwcmludGYgJyVzXG4nIFwKJ2FmMzRiYjZhMjU2OTM1MTc0MTU1YWMzNmUzMmE4NjI3
NjkzYzdlZGNjNjk3NmYyMjFmOGQ5MjJkM2ExZWYzZTEgIC9vcHQvZGlhbHVwL2FtaV9jbGllbnQu
cGhwJyB8CnNoYTI1NnN1bSAtYyAtIHx8IGV4aXQgMgoKZWNobyAiU0FOREJPWF9PUklHSU5BTF9B
TUlfU09VUkNFX1JFU1RPUkVEOiBZRVMiCkZJTkFMOTQ1OwoKJGxvY2tIb29rPTw8PCdMT0NLOTQ1
Jwpmb3IgTDk0NSBpbiBcCiAgICAvdmFyL3J1bi9kaWFsdXAtc2NoZWR1bGVyLmxvY2sgXAogICAg
L3J1bi9kaWFsdXAtd29ya2VyLXBvb2wubG9jayBcCiAgICAvcnVuL2RpYWx1cC1wcmlvcml0eS1v
cmNoZXN0cmF0b3Itc3RhZ2VkLmxvY2s7IGRvCgogICAgdGVzdCAtZiAiJEw5NDUiIHx8IGV4aXQg
MgogICAgdGVzdCAhIC1MICIkTDk0NSIgfHwgZXhpdCAyCgogICAgTE9DS19SQzk0NT0wCgogICAg
dGltZW91dCAtayAxcyAzcyBcCiAgICAgICAgZmxvY2sgLW4gIiRMOTQ1IiAtYyB0cnVlIFwKICAg
ICAgICA+L2Rldi9udWxsIDI+JjEgfHwgTE9DS19SQzk0NT0kPwoKICAgIGlmIFsgIiRMT0NLX1JD
OTQ1IiAtbmUgMSBdOyB0aGVuCiAgICAgICAgZWNobyAiQ0xFQVJBTkNFX1JFU1VMVDogQkxPQ0tF
RF9MT0NLX09XTkVSU0hJUCIKICAgICAgICBleGl0IDIKICAgIGZpCmRvbmUKCmVjaG8gIkFSQ0hJ
VkVfTE9DS19DT05URU5USU9OOiBWRVJJRklFRCIKTE9DSzk0NTsKCiRzPXN0cl9yZXBsYWNlKCRy
ZXBvcnQsJHJlcG9ydEhvb2suIlxuIi4kcmVwb3J0LCRzKTsKJHM9c3RyX3JlcGxhY2UoJGZpbmFs
LCRmaW5hbEhvb2suIlxuIi4kZmluYWwsJHMpOwokcz1zdHJfcmVwbGFjZSgkYXJjaGl2ZSwkbG9j
a0hvb2suIlxuIi4kYXJjaGl2ZSwkcyk7CgppZiAoZmlsZV9wdXRfY29udGVudHMoJHAsJHMpIT09
c3RybGVuKCRzKSkgewogICAgZXhpdCgzKTsKfQoKZWNobyAiUEFTUzogUFJJVkFURSBBTUkgQU5E
IExPQ0sgSE9PS1MgSU5TVEFMTEVEXG4iOwpQSFBfUEFUQ0g5NDUKCnBocCAtbCAvcnVuL2FyY2hp
dmU5NDUvcGF0Y2gucGhwCnBocCAvcnVuL2FyY2hpdmU5NDUvcGF0Y2gucGhwCmJhc2ggLW4gIiRU
T09MOTQ1IgoKZWNobwplY2hvICI9PT0gTkVHQVRJVkUgVEVTVDogQUNUSVZFIENIQU5ORUwgPT09
IgoKdG91Y2ggL3J1bi9hcmNoaXZlOTQ1L2FjdGl2ZQoKTkVHOTQ1PTAKCnRpbWVvdXQgLWsgM3Mg
MTE1cyBcCiAgICBiYXNoICIkVE9PTDk0NSIgXAogICAgICAgIC0tc2FuZGJveC1hcmNoaXZlICIk
Q1lDTEU5NDUiICIkSEFTSDk0NSIgXAogICAgICAgIElfQUNLTk9XTEVER0VfVU5QUk9WRU5fSElT
VE9SSUNBTF9DQUxMX0FCU0VOQ0UgXAogICAgPiIkREIvYXJjaGl2ZTk0NS1uZWdhdGl2ZS5vdXQi
IDI+JjEgfHwgTkVHOTQ1PSQ/CgplY2hvICJORUdBVElWRV9BUkNISVZFX0VYSVRfQ09ERTogJE5F
Rzk0NSIKCnRlc3QgIiRORUc5NDUiIC1lcSAyCgpncmVwIC1GeHEgXAogICAgJ0dMT0JBTF9BU1RF
UklTS19JRExFOiBOT1RfVkVSSUZJRUQnIFwKICAgICIkREIvYXJjaGl2ZTk0NS1uZWdhdGl2ZS5v
dXQiCgpncmVwIC1GeHEgXAogICAgJ0JMT0NLRVI6IEFDVElWRV9PUl9VTktOT1dOX0FTVEVSSVNL
X0NIQU5ORUxTJyBcCiAgICAiJERCL2FyY2hpdmU5NDUtbmVnYXRpdmUub3V0IgoKZ3JlcCAtRnhx
IFwKICAgICdSRUNPVkVSWV9HQVRFX1JFU1VMVDogQkxPQ0tFRCcgXAogICAgIiREQi9hcmNoaXZl
OTQ1LW5lZ2F0aXZlLm91dCIKCnRlc3QgLWYgIiRKOTQ1Igp0ZXN0ICEgLWUgIiRERVNUOTQ1IgoK
dGVzdCAiJChzaGEyNTZzdW0gIiRKOTQ1IiB8IGF3ayAne3ByaW50ICQxfScpIiA9ICIkSEFTSDk0
NSIKCmVjaG8gIlNBTkRCT1hfQVJDSElWRV9BQ1RJVkVfQ0hBTk5FTF9CTE9DSzogUEFTUyIKCmVj
aG8KZWNobyAiPT09IFBPU0lUSVZFIFRFU1Q6IFpFUk8gQ0hBTk5FTFMgPT09IgoKZm9yIEY5NDUg
aW4gcmVzZXJ2YXRpb24ucGhwIGxpdmVfdGVzdC5waHAgY2FsbF9saWZlY3ljbGUucGhwIGFtaV9j
bGllbnQucGhwOyBkbwogICAgY3AgIiRDT1BZLyRGOTQ1Lmhvc3Q5MzIiICIvb3B0L2RpYWx1cC8k
Rjk0NSIKZG9uZQoKcm0gLWYgL3J1bi9hcmNoaXZlOTQ1L2FjdGl2ZQoKUE9TOTQ1PTAKCnRpbWVv
dXQgLWsgM3MgMTE1cyBcCiAgICBiYXNoICIkVE9PTDk0NSIgXAogICAgICAgIC0tc2FuZGJveC1h
cmNoaXZlICIkQ1lDTEU5NDUiICIkSEFTSDk0NSIgXAogICAgICAgIElfQUNLTk9XTEVER0VfVU5Q
Uk9WRU5fSElTVE9SSUNBTF9DQUxMX0FCU0VOQ0UgXAogICAgPiIkREIvYXJjaGl2ZTk0NS1wb3Np
dGl2ZS5vdXQiIDI+JjEgfHwgUE9TOTQ1PSQ/CgplY2hvICJQT1NJVElWRV9BUkNISVZFX0VYSVRf
Q09ERTogJFBPUzk0NSIKCmdyZXAgLUUgXAonXkdMT0JBTF9BU1RFUklTS19JRExFOnxeRklOQUxf
UkVTRVJWQVRJT05fUkVDSEVDSzp8XkZJTkFMX0pPVVJOQUxfSU5URUdSSVRZOnxeQVJDSElWRV9M
T0NLX0NPTlRFTlRJT046fF5DTEVBUkFOQ0VfUkVTVUxUOnxeQkxPQ0tFUjonIFwKIiREQi9hcmNo
aXZlOTQ1LXBvc2l0aXZlLm91dCIgfHwgdHJ1ZQoKaWYgWyAiJFBPUzk0NSIgLW5lIDAgXTsgdGhl
bgogICAgdGFpbCAtbiA5NSAiJERCL2FyY2hpdmU5NDUtcG9zaXRpdmUub3V0IgogICAgZXhpdCA4
MQpmaQoKZm9yIEU5NDUgaW4gXAogICAgJ0dMT0JBTF9BU1RFUklTS19JRExFOiBWRVJJRklFRF9B
VF9TTkFQU0hPVCcgXAogICAgJ0ZJTkFMX1JFU0VSVkFUSU9OX1JFQ0hFQ0s6IFBBU1MnIFwKICAg
ICdGSU5BTF9KT1VSTkFMX0lOVEVHUklUWTogUEFTUycgXAogICAgJ0VYQ0xVU0lWRV9SRUNPVkVS
WV9MT0NLUzogU1RJTExfSEVMRCcgXAogICAgJ0FSQ0hJVkVfTE9DS19DT05URU5USU9OOiBWRVJJ
RklFRCcgXAogICAgJ1BBU1M6IFNBTkRCT1ggSk9VUk5BTCBBUkNISVZFRCcgXAogICAgJ1BBU1M6
IEFSQ0hJVkUgU0hBMjU2IFBSRVNFUlZFRCcgXAogICAgJ0NMRUFSQU5DRV9SRVNVTFQ6IEFSQ0hJ
VkVEX1NBTkRCT1hfT05MWScgXAogICAgJ1BST0RVQ1RJT05fQ0xFQVJBTkNFX0FVVEhPUklaRUQ6
IE5PJzsgZG8KCiAgICBncmVwIC1GeHEgIiRFOTQ1IiAiJERCL2FyY2hpdmU5NDUtcG9zaXRpdmUu
b3V0IiB8fCB7CiAgICAgICAgZWNobyAiRkFJTDogQVJDSElWRV9FWFBFQ1RBVElPTjogJEU5NDUi
CiAgICAgICAgdGFpbCAtbiA5NSAiJERCL2FyY2hpdmU5NDUtcG9zaXRpdmUub3V0IgogICAgICAg
IGV4aXQgODIKICAgIH0KZG9uZQoKdGVzdCAhIC1lICIkSjk0NSIKdGVzdCAtZiAiJERFU1Q5NDUi
CnRlc3QgISAtTCAiJERFU1Q5NDUiCgp0ZXN0ICIkKHNoYTI1NnN1bSAiJERFU1Q5NDUiIHwgYXdr
ICd7cHJpbnQgJDF9JykiID0gIiRIQVNIOTQ1IgoKZWNobyAiU0FOREJPWF9BUkNISVZFX0xPQ0tf
SEVMRDogUEFTUyIKZWNobyAiU0FOREJPWF9BUkNISVZFX0hBU0hfVkVSSUZJRUQ6IFBBU1MiCgpl
Y2hvCmVjaG8gIj09PSBSRVNUT1JFIFBSSVZBVEUgVEVTVCBFTlZJUk9OTUVOVCA9PT0iCgpjcCAt
cCAiJERFU1Q5NDUiICIkREIvYXJjaGl2ZTk0NS1hdWRpdC1wcm9vZi5qc29uIgptdiAiJERFU1Q5
NDUiICIkSjk0NSIKCnRlc3QgLWYgIiRKOTQ1Igp0ZXN0ICEgLUwgIiRKOTQ1IgoKdGVzdCAiJChz
aGEyNTZzdW0gIiRKOTQ1IiB8IGF3ayAne3ByaW50ICQxfScpIiA9ICIkSEFTSDk0NSIKCnVtb3Vu
dCAvdXNyL3NiaW4vYXN0ZXJpc2sKCmZvciBGOTQ1IGluIHJlc2VydmF0aW9uLnBocCBsaXZlX3Rl
c3QucGhwIGNhbGxfbGlmZWN5Y2xlLnBocCBhbWlfY2xpZW50LnBocDsgZG8KICAgIGNwICIvcnVu
L2FyY2hpdmU5NDUvbW9ja3MvJEY5NDUiICIvb3B0L2RpYWx1cC8kRjk0NSIKZG9uZQoKZWNobyAi
UEFTUzogUFJJVkFURSBKT1VSTkFMIFJFU1RPUkVEIgplY2hvICJQQVNTOiBQUklWQVRFIEFTVEVS
SVNLIFJFU1RPUkVEIgplY2hvICJQQVNTOiBQUklWQVRFIFNPVVJDRVMgUkVTVE9SRUQiCgplY2hv
ICJTQU5EQk9YX01BTlVBTF9BUkNISVZFX0lOVEVHUkFUSU9OOiBQQVNTIgplY2hvICJQUk9EVUNU
SU9OX0NMRUFSQU5DRV9BVVRIT1JJWkVEOiBOTyIK
B64TEST945
base64 -d /run/dialup-test945.b64 > /run/dialup-test945.sh
bash -n /run/dialup-test945.sh
echo 'PASS: SHARED SHELL TEST CONTEXT'
. /run/dialup-test945.sh

cat > /run/dialup-test948.b64 <<'B64TEST948'
c2V0IC1ldW8gcGlwZWZhaWwKCmVjaG8KZWNobyAiPT09IFBST0RVQ1RJT04gQVJDSElWRSBWMDEg
LSBQUklWQVRFIFJFSEVBUlNBTCA9PT0iCgo6ICIke1NPQ0tFVDo/fSIKOiAiJHtDT1BZOj99Igo6
ICIke0RCOj99IgoKdGVzdCAiJFNPQ0tFVCIgPSAvcnVuL2RpYWx1cC1wcml2YXRlLWRiL215c3Fs
LnNvY2sKdGVzdCAiJENPUFkiID0gL3J1bi9wcml2YXRlLXBsYW5uZXItc291cmNlCgpUT09MOTQ4
PS9vcHQvZGlhbHVwL3ByaW9yaXR5X3Byb2R1Y3Rpb25fbWFudWFsX2FyY2hpdmVfdjAxX3N0YWdl
ZC5zaApKOTQ4PS9vcHQvZGlhbHVwL3ByaW9yaXR5X2N5Y2xlX3YyM19zdGF0ZV9zdGFnZWQuanNv
bgoKcHJpbnRmICclc1xuJyBcCidiODM0ZmE0YjQwMjJkYTUzZTJkMmU2ZWEzZTRjYjI4NjIxNjUy
NWJlOTM3ODJkMzliODc2YmNiYmIxNTgwYTBkICAvb3B0L2RpYWx1cC9wcmlvcml0eV9wcm9kdWN0
aW9uX21hbnVhbF9hcmNoaXZlX3YwMV9zdGFnZWQuc2gnIHwKc2hhMjU2c3VtIC1jIC0KCmZvciBN
OTQ4IGluIC9vcHQvZGlhbHVwIC9ydW4gL3Zhci9saWIvbXlzcWw7IGRvCiAgICBhd2sgLXYgcD0i
JE05NDgiICcKICAgICAgICAkNT09cCAmJiAvIC0gdG1wZnMgLyB7Zm91bmQ9MX0KICAgICAgICBF
TkQge2V4aXQgIWZvdW5kfQogICAgJyAvcHJvYy9zZWxmL21vdW50aW5mbwpkb25lCgpEQlBST09G
OTQ4PSQoCiAgICAvdXNyL2Jpbi9teXNxbCAtLW5vLWRlZmF1bHRzIFwKICAgICAgICAtLXByb3Rv
Y29sPXNvY2tldCBcCiAgICAgICAgLS1zb2NrZXQ9IiRTT0NLRVQiIFwKICAgICAgICAtLXVzZXI9
cm9vdCBcCiAgICAgICAgLS1iYXRjaCAtLXNraXAtY29sdW1uLW5hbWVzIFwKICAgICAgICAtLWV4
ZWN1dGU9IlNFTEVDVCBAQGRhdGFkaXIsQEBza2lwX25ldHdvcmtpbmc7IgopCgpncmVwIC1GeHEg
XAogICAgJCcvcnVuL2RpYWx1cC1wcml2YXRlLWRiL2RhdGEvXHQxJyA8PDwgIiREQlBST09GOTQ4
IgoKZWNobyAiUEFTUzogUFJJVkFURSBGSUxFU1lTVEVNIEFORCBEQVRBQkFTRSIKCnRlc3QgLWYg
IiRKOTQ4Igp0ZXN0ICEgLUwgIiRKOTQ4IgoKSEFTSDk0OD0kKHNoYTI1NnN1bSAiJEo5NDgiIHwg
YXdrICd7cHJpbnQgJDF9JykKCkNZQ0xFOTQ4PSQocGhwIC1yICcKICAgICRqPWpzb25fZGVjb2Rl
KGZpbGVfZ2V0X2NvbnRlbnRzKAogICAgICAgICIvb3B0L2RpYWx1cC9wcmlvcml0eV9jeWNsZV92
MjNfc3RhdGVfc3RhZ2VkLmpzb24iCiAgICApLHRydWUpOwoKICAgICRjPWlzX2FycmF5KCRqKSA/
ICgkalsiY3ljbGVfaWQiXSA/PyBudWxsKSA6IG51bGw7CgogICAgaWYgKCFpc19zdHJpbmcoJGMp
IHx8CiAgICAgICAgcHJlZ19tYXRjaCgiL15bYS1mMC05XXszMn0kL0QiLCRjKSE9PTEgfHwKICAg
ICAgICAoJGpbInZlcnNpb24iXSA/PyBudWxsKSE9PTIzKSB7CiAgICAgICAgZXhpdCgyKTsKICAg
IH0KCiAgICBlY2hvICRjOwonKQoKVEFSR0VUOTQ4PSIvb3B0L2RpYWx1cC9yZWNvdmVyeV9hcmNo
aXZlX3N0YWdlZC8kQ1lDTEU5NDgtJEhBU0g5NDguanNvbiIKUkVDRUlQVDk0OD0iJFRBUkdFVDk0
OC5yZXZpZXcuanNvbiIKCnRlc3QgISAtZSAiJFRBUkdFVDk0OCIKdGVzdCAhIC1lICIkUkVDRUlQ
VDk0OCIKCm1rZGlyIC1wIC9ydW4vYXJjaGl2ZTk0OC9tb2NrcwpjaG1vZCAwNzAwIC9ydW4vYXJj
aGl2ZTk0OCAvcnVuL2FyY2hpdmU5NDgvbW9ja3MKCmVjaG8KZWNobyAiPT09IFBSSVZBVEUgU09V
UkNFIFBSRVBBUkFUSU9OID09PSIKCmZvciBGOTQ4IGluIFwKICAgIHJlc2VydmF0aW9uLnBocCBc
CiAgICBsaXZlX3Rlc3QucGhwIFwKICAgIGNhbGxfbGlmZWN5Y2xlLnBocCBcCiAgICBhbWlfY2xp
ZW50LnBocDsgZG8KCiAgICB0ZXN0IC1mICIkQ09QWS8kRjk0OC5ob3N0OTMyIgoKICAgIGNwICIv
b3B0L2RpYWx1cC8kRjk0OCIgXAogICAgICAgICIvcnVuL2FyY2hpdmU5NDgvbW9ja3MvJEY5NDgi
CgogICAgY3AgIiRDT1BZLyRGOTQ4Lmhvc3Q5MzIiIFwKICAgICAgICAiL29wdC9kaWFsdXAvJEY5
NDgiCmRvbmUKCnByaW50ZiAnJXNcbicgXAonYmE5NDQ1NzkwYTJhMzU2MmNkYjAzYzE5ZTEwMmIw
YTQ3NzNjMGJjNWYzNWYxNTE1MWM3NmYzNzY2YzViM2I3ZSAgL29wdC9kaWFsdXAvcmVzZXJ2YXRp
b24ucGhwJyBcCic3Y2NiZWQ3OGQwODMwMDFhYjhjMzU1ZjAzN2IzOWMzN2U0MTlmZjVlNzI2NTI5
OTNjMDJiYTc1ODhlMTIwNmE5ICAvb3B0L2RpYWx1cC9saXZlX3Rlc3QucGhwJyBcCic5MmQzYjQy
NDMxNDlhNmRiZGQ5MGZlNGRlN2JkN2U3MzQ2YWI3MzMyNmFkMTI1NjdhZjIzZmY3ODgwM2Q0Y2Jj
ICAvb3B0L2RpYWx1cC9jYWxsX2xpZmVjeWNsZS5waHAnIFwKJ2FmMzRiYjZhMjU2OTM1MTc0MTU1
YWMzNmUzMmE4NjI3NjkzYzdlZGNjNjk3NmYyMjFmOGQ5MjJkM2ExZWYzZTEgIC9vcHQvZGlhbHVw
L2FtaV9jbGllbnQucGhwJyB8CnNoYTI1NnN1bSAtYyAtCgplY2hvICJQQVNTOiBPUklHSU5BTCBT
T1VSQ0VTIFZFUklGSUVEIgoKZWNobwplY2hvICI9PT0gUFJJVkFURSBBU1RFUklTSyA9PT0iCgp0
ZXN0IC14IC9ydW4vcHJpdmF0ZS1hc3RlcmlzazkwNgoKY2F0ID4gL3J1bi9hcmNoaXZlOTQ4L2Fz
dGVyaXNrIDw8J0FTVDk0OCcKIyEvYmluL2Jhc2gKc2V0IC1ldW8gcGlwZWZhaWwKCmlmIFsgIiQj
IiAtZXEgMiBdICYmCiAgIFsgIiQxIiA9ICItcngiIF0gJiYKICAgWyAiJDIiID0gImNvcmUgc2hv
dyBjaGFubmVscyBjb3VudCIgXTsgdGhlbgoKICAgIGlmIFsgLWYgL3J1bi9hcmNoaXZlOTQ4L2Fj
dGl2ZSBdOyB0aGVuCiAgICAgICAgcHJpbnRmICcxIGFjdGl2ZSBjaGFubmVsc1xuMSBhY3RpdmUg
Y2FsbHNcbicKICAgIGVsc2UKICAgICAgICBwcmludGYgJzAgYWN0aXZlIGNoYW5uZWxzXG4wIGFj
dGl2ZSBjYWxsc1xuJwogICAgZmkKCiAgICBleGl0IDAKZmkKCmV4ZWMgL3J1bi9wcml2YXRlLWFz
dGVyaXNrOTA2ICIkQCIKQVNUOTQ4CgpjaG1vZCAwNzAwIC9ydW4vYXJjaGl2ZTk0OC9hc3Rlcmlz
awpiYXNoIC1uIC9ydW4vYXJjaGl2ZTk0OC9hc3RlcmlzawoKbW91bnQgLS1iaW5kIC9ydW4vYXJj
aGl2ZTk0OC9hc3RlcmlzayAvdXNyL3NiaW4vYXN0ZXJpc2sKCmVjaG8gIlBBU1M6IFBSSVZBVEUg
QVNURVJJU0sgSU5TVEFMTEVEIgoKZWNobwplY2hvICI9PT0gUFJJVkFURSBBTUkgU09VUkNFIFNX
SVRDSCA9PT0iCgpjYXQgPiAvcnVuL2FyY2hpdmU5NDgvcGF0Y2gucGhwIDw8J1BIUDk0OCcKPD9w
aHAKZGVjbGFyZShzdHJpY3RfdHlwZXM9MSk7CgokcD0nL29wdC9kaWFsdXAvcHJpb3JpdHlfcHJv
ZHVjdGlvbl9tYW51YWxfYXJjaGl2ZV92MDFfc3RhZ2VkLnNoJzsKJHM9ZmlsZV9nZXRfY29udGVu
dHMoJHApOwoKaWYgKCFpc19zdHJpbmcoJHMpIHx8CiAgICBoYXNoKCdzaGEyNTYnLCRzKSE9PQog
ICAgJ2I4MzRmYTRiNDAyMmRhNTNlMmQyZTZlYTNlNGNiMjg2MjE2NTI1YmU5Mzc4MmQzOWI4NzZi
Y2JiYjE1ODBhMGQnKSB7CiAgICBleGl0KDIpOwp9CgokcmVwb3J0PSdlY2hvICI9PT0gVU5JRklF
RCBSRUNPVkVSWSBFVklERU5DRSA9PT0iJzsKJGZpbmFsPSdlY2hvICI9PT0gRklOQUwgUkVTRVJW
QVRJT04gUkVDSEVDSyBVTkRFUiBMT0NLUyA9PT0iJzsKCmlmIChzdWJzdHJfY291bnQoJHMsJHJl
cG9ydCkhPT0xIHx8CiAgICBzdWJzdHJfY291bnQoJHMsJGZpbmFsKSE9PTEpIHsKICAgIGZ3cml0
ZShTVERFUlIsIkZBSUw6IFBSSVZBVEVfUEFUQ0hfQU5DSE9SU1xuIik7CiAgICBleGl0KDIpOwp9
CgokcmVwb3J0SG9vaz08PDwnUkVQT1JUOTQ4JwpjcCAvcnVuL2FyY2hpdmU5NDgvbW9ja3MvYW1p
X2NsaWVudC5waHAgXAogICAgL29wdC9kaWFsdXAvYW1pX2NsaWVudC5waHAKCmVjaG8gIlNBTkRC
T1hfQU1JX01PQ0tfUkVTVE9SRUQ6IFlFUyIKUkVQT1JUOTQ4OwoKJGZpbmFsSG9vaz08PDwnRklO
QUw5NDgnCmNwIC9ydW4vcHJpdmF0ZS1wbGFubmVyLXNvdXJjZS9hbWlfY2xpZW50LnBocC5ob3N0
OTMyIFwKICAgIC9vcHQvZGlhbHVwL2FtaV9jbGllbnQucGhwCgpwcmludGYgJyVzXG4nIFwKJ2Fm
MzRiYjZhMjU2OTM1MTc0MTU1YWMzNmUzMmE4NjI3NjkzYzdlZGNjNjk3NmYyMjFmOGQ5MjJkM2Ex
ZWYzZTEgIC9vcHQvZGlhbHVwL2FtaV9jbGllbnQucGhwJyB8CnNoYTI1NnN1bSAtYyAtIHx8IGV4
aXQgMgoKZWNobyAiU0FOREJPWF9PUklHSU5BTF9BTUlfU09VUkNFX1JFU1RPUkVEOiBZRVMiCkZJ
TkFMOTQ4OwoKJHM9c3RyX3JlcGxhY2UoJHJlcG9ydCwkcmVwb3J0SG9vay4iXG4iLiRyZXBvcnQs
JHMpOwokcz1zdHJfcmVwbGFjZSgkZmluYWwsJGZpbmFsSG9vay4iXG4iLiRmaW5hbCwkcyk7Cgpp
ZiAoZmlsZV9wdXRfY29udGVudHMoJHAsJHMpIT09c3RybGVuKCRzKSkgewogICAgZXhpdCgzKTsK
fQoKZWNobyAiUEFTUzogUFJJVkFURSBBTUkgU1dJVENIIFBSRVBBUkVEXG4iOwpQSFA5NDgKCnBo
cCAtbCAvcnVuL2FyY2hpdmU5NDgvcGF0Y2gucGhwCnBocCAvcnVuL2FyY2hpdmU5NDgvcGF0Y2gu
cGhwCmJhc2ggLW4gIiRUT09MOTQ4IgoKZWNobwplY2hvICI9PT0gTkVHQVRJVkU6IEFDVElWRSBD
SEFOTkVMID09PSIKCnRvdWNoIC9ydW4vYXJjaGl2ZTk0OC9hY3RpdmUKCk5FRzk0OD0wCgp0aW1l
b3V0IC1rIDNzIDExNXMgXAogICAgYmFzaCAiJFRPT0w5NDgiIFwKICAgICAgICAtLXNhbmRib3gt
cmVoZWFyc2FsIFwKICAgICAgICAiLS1jeWNsZT0kQ1lDTEU5NDgiIFwKICAgICAgICAiLS1zaGE9
JEhBU0g5NDgiIFwKICAgICAgICAtLWFjaz1TQU5EQk9YX1RFU1RfT05MWSBcCiAgICA+IiREQi9h
cmNoaXZlOTQ4LW5lZ2F0aXZlLm91dCIgMj4mMSB8fCBORUc5NDg9JD8KCmVjaG8gIkFDVElWRV9D
SEFOTkVMX0VYSVRfQ09ERTogJE5FRzk0OCIKCmdyZXAgLUUgXAonXkdMT0JBTF9BU1RFUklTS19J
RExFOnxeQkxPQ0tFUjp8XlJFQ09WRVJZX0dBVEVfUkVTVUxUOicgXAoiJERCL2FyY2hpdmU5NDgt
bmVnYXRpdmUub3V0IiB8fCB0cnVlCgp0ZXN0ICIkTkVHOTQ4IiAtZXEgMgoKZ3JlcCAtRnhxIFwK
ICAgICdHTE9CQUxfQVNURVJJU0tfSURMRTogTk9UX1ZFUklGSUVEJyBcCiAgICAiJERCL2FyY2hp
dmU5NDgtbmVnYXRpdmUub3V0IgoKZ3JlcCAtRnhxIFwKICAgICdCTE9DS0VSOiBBQ1RJVkVfT1Jf
VU5LTk9XTl9BU1RFUklTS19DSEFOTkVMUycgXAogICAgIiREQi9hcmNoaXZlOTQ4LW5lZ2F0aXZl
Lm91dCIKCmdyZXAgLUZ4cSBcCiAgICAnUkVDT1ZFUllfR0FURV9SRVNVTFQ6IEJMT0NLRUQnIFwK
ICAgICIkREIvYXJjaGl2ZTk0OC1uZWdhdGl2ZS5vdXQiCgp0ZXN0IC1mICIkSjk0OCIKdGVzdCAh
IC1lICIkVEFSR0VUOTQ4Igp0ZXN0ICEgLWUgIiRSRUNFSVBUOTQ4IgoKdGVzdCAiJChzaGEyNTZz
dW0gIiRKOTQ4IiB8IGF3ayAne3ByaW50ICQxfScpIiA9IFwKICAgICIkSEFTSDk0OCIKCmVjaG8g
IlBST0RVQ1RJT05fQVJDSElWRV9BQ1RJVkVfQ0hBTk5FTF9CTE9DSzogUEFTUyIKCmVjaG8KZWNo
byAiPT09IFBPU0lUSVZFOiBMT0NLLUhFTEQgQVJDSElWRSBBTkQgUkVDRUlQVCA9PT0iCgpmb3Ig
Rjk0OCBpbiBcCiAgICByZXNlcnZhdGlvbi5waHAgXAogICAgbGl2ZV90ZXN0LnBocCBcCiAgICBj
YWxsX2xpZmVjeWNsZS5waHAgXAogICAgYW1pX2NsaWVudC5waHA7IGRvCgogICAgY3AgIiRDT1BZ
LyRGOTQ4Lmhvc3Q5MzIiICIvb3B0L2RpYWx1cC8kRjk0OCIKZG9uZQoKcm0gLWYgL3J1bi9hcmNo
aXZlOTQ4L2FjdGl2ZQoKUE9TOTQ4PTAKCnRpbWVvdXQgLWsgM3MgMTE1cyBcCiAgICBiYXNoICIk
VE9PTDk0OCIgXAogICAgICAgIC0tc2FuZGJveC1yZWhlYXJzYWwgXAogICAgICAgICItLWN5Y2xl
PSRDWUNMRTk0OCIgXAogICAgICAgICItLXNoYT0kSEFTSDk0OCIgXAogICAgICAgIC0tYWNrPVNB
TkRCT1hfVEVTVF9PTkxZIFwKICAgID4iJERCL2FyY2hpdmU5NDgtcG9zaXRpdmUub3V0IiAyPiYx
IHx8IFBPUzk0OD0kPwoKZWNobyAiWkVST19DSEFOTkVMX0VYSVRfQ09ERTogJFBPUzk0OCIKCmdy
ZXAgLUUgXAonXkdMT0JBTF9BU1RFUklTS19JRExFOnxeRklOQUxfUkVTRVJWQVRJT05fUkVDSEVD
Szp8XkZJTkFMX0pPVVJOQUxfSU5URUdSSVRZOnxeQVJDSElWRV9FWENMVVNJVkVfTE9DS1M6fF5B
UkNISVZFX0dMT0JBTF9DSEFOTkVMX0lETEU6fF5BUkNISVZFX0ZJTkFMX1JFU0VSVkFUSU9OX1JF
Q0hFQ0s6fF5BUkNISVZFX0ZJTkFMX0pPVVJOQUxfSEFTSDp8Xk1BTlVBTF9BUkNISVZFX1JFU1VM
VDp8XlBBU1M6IE1BTlVBTCBBUkNISVZFfF5CTE9DS0VSOicgXAoiJERCL2FyY2hpdmU5NDgtcG9z
aXRpdmUub3V0IiB8fCB0cnVlCgppZiBbICIkUE9TOTQ4IiAtbmUgMCBdOyB0aGVuCiAgICBlY2hv
ICI9PT0gUE9TSVRJVkUgRkFJTFVSRSBDT05URVhUID09PSIKICAgIHRhaWwgLW4gMTEwICIkREIv
YXJjaGl2ZTk0OC1wb3NpdGl2ZS5vdXQiCiAgICBleGl0IDgxCmZpCgpmb3IgRTk0OCBpbiBcCiAg
ICAnR0xPQkFMX0FTVEVSSVNLX0lETEU6IFZFUklGSUVEX0FUX1NOQVBTSE9UJyBcCiAgICAnRklO
QUxfUkVTRVJWQVRJT05fUkVDSEVDSzogUEFTUycgXAogICAgJ0ZJTkFMX0pPVVJOQUxfSU5URUdS
SVRZOiBQQVNTJyBcCiAgICAnRVhDTFVTSVZFX1JFQ09WRVJZX0xPQ0tTOiBTVElMTF9IRUxEJyBc
CiAgICAnQVJDSElWRV9FWENMVVNJVkVfTE9DS1M6IFZFUklGSUVEX0hFTEQnIFwKICAgICdBUkNI
SVZFX0dMT0JBTF9DSEFOTkVMX0lETEU6IFZFUklGSUVEX0FUX0ZJTkFMX1NOQVBTSE9UJyBcCiAg
ICAnQVJDSElWRV9GSU5BTF9SRVNFUlZBVElPTl9SRUNIRUNLOiBQQVNTJyBcCiAgICAnQVJDSElW
RV9GSU5BTF9KT1VSTkFMX0hBU0g6IFBBU1MnIFwKICAgICdQQVNTOiBNQU5VQUwgQVJDSElWRSBT
SEEyNTYgVkVSSUZJRUQnIFwKICAgICdQQVNTOiBPUEVSQVRPUiBSRVZJRVcgUkVDRUlQVCBXUklU
VEVOJyBcCiAgICAnTUFOVUFMX0FSQ0hJVkVfUkVTVUxUOiBBUkNISVZFRF9TQU5EQk9YX09OTFkn
IFwKICAgICdESVNQQVRDSF9BVVRIT1JJWkVEOiBOTyc7IGRvCgogICAgaWYgISBncmVwIC1GeHEg
IiRFOTQ4IiBcCiAgICAgICAgIiREQi9hcmNoaXZlOTQ4LXBvc2l0aXZlLm91dCI7IHRoZW4KCiAg
ICAgICAgZWNobyAiRkFJTDogTUlTU0lOR19FVklERU5DRTogJEU5NDgiCiAgICAgICAgdGFpbCAt
biAxMTAgIiREQi9hcmNoaXZlOTQ4LXBvc2l0aXZlLm91dCIKICAgICAgICBleGl0IDgyCiAgICBm
aQpkb25lCgp0ZXN0ICEgLWUgIiRKOTQ4Igp0ZXN0IC1mICIkVEFSR0VUOTQ4Igp0ZXN0ICEgLUwg
IiRUQVJHRVQ5NDgiCnRlc3QgLWYgIiRSRUNFSVBUOTQ4Igp0ZXN0ICEgLUwgIiRSRUNFSVBUOTQ4
IgoKdGVzdCAiJChzaGEyNTZzdW0gIiRUQVJHRVQ5NDgiIHwgYXdrICd7cHJpbnQgJDF9JykiID0g
XAogICAgIiRIQVNIOTQ4IgoKcGhwIC1yICcKICAgICRwPSRhcmd2WzFdOwogICAgJGM9JGFyZ3Zb
Ml07CiAgICAkaD0kYXJndlszXTsKCiAgICAkaj1qc29uX2RlY29kZShmaWxlX2dldF9jb250ZW50
cygkcCksdHJ1ZSk7CgogICAgaWYgKCFpc19hcnJheSgkaikgfHwKICAgICAgICAoJGpbImN5Y2xl
X2lkIl0gPz8gbnVsbCkhPT0kYyB8fAogICAgICAgICgkalsiam91cm5hbF9zaGEyNTYiXSA/PyBu
dWxsKSE9PSRoIHx8CiAgICAgICAgKCRqWyJtb2RlIl0gPz8gbnVsbCkhPT0ic2FuZGJveCIgfHwK
ICAgICAgICAoJGpbInRpY2tldCJdID8/IG51bGwpIT09IlNBTkRCT1hfVEVTVCIgfHwKICAgICAg
ICAoJGpbIm9wZXJhdG9yX2F0dGVzdGF0aW9uIl0gPz8gbnVsbCkhPT0iU0FOREJPWF9PUEVSQVRP
UiIgfHwKICAgICAgICAoJGpbInJldmlld2VyX2F0dGVzdGF0aW9uIl0gPz8gbnVsbCkhPT0iU0FO
REJPWF9SRVZJRVdFUiIgfHwKICAgICAgICAoJGpbImhpc3RvcmljYWxfdW50YWdnZWRfY2FsbF9h
YnNlbmNlIl0gPz8gbnVsbCkhPT0iTk9UX1BST1ZFTiIgfHwKICAgICAgICAoJGpbIm9wZXJhdG9y
X3Jpc2tfYWNjZXB0YW5jZSJdID8/IG51bGwpIT09ZmFsc2UpIHsKICAgICAgICBleGl0KDIpOwog
ICAgfQoKICAgIGVjaG8gIlBST0RVQ1RJT05fQVJDSElWRV9BVURJVF9SRUNFSVBUOiBQQVNTXG4i
OwonICIkUkVDRUlQVDk0OCIgIiRDWUNMRTk0OCIgIiRIQVNIOTQ4IgoKZWNobyAiUFJPRFVDVElP
Tl9BUkNISVZFX0xPQ0tfSEVMRDogUEFTUyIKZWNobyAiUFJPRFVDVElPTl9BUkNISVZFX1NIQTI1
NjogUEFTUyIKCmVjaG8KZWNobyAiPT09IFJFU1RPUkUgUFJJVkFURSBIQVJORVNTIFNUQVRFID09
PSIKCmNwIC1wICIkVEFSR0VUOTQ4IiAiJERCL2FyY2hpdmU5NDgtYXVkaXQuanNvbiIKY3AgLXAg
IiRSRUNFSVBUOTQ4IiAiJERCL2FyY2hpdmU5NDgtcmVjZWlwdC5qc29uIgoKbXYgIiRUQVJHRVQ5
NDgiICIkSjk0OCIKcm0gLWYgIiRSRUNFSVBUOTQ4IgoKdGVzdCAtZiAiJEo5NDgiCnRlc3QgISAt
TCAiJEo5NDgiCgp0ZXN0ICIkKHNoYTI1NnN1bSAiJEo5NDgiIHwgYXdrICd7cHJpbnQgJDF9Jyki
ID0gXAogICAgIiRIQVNIOTQ4IgoKdW1vdW50IC91c3Ivc2Jpbi9hc3RlcmlzawoKZm9yIEY5NDgg
aW4gXAogICAgcmVzZXJ2YXRpb24ucGhwIFwKICAgIGxpdmVfdGVzdC5waHAgXAogICAgY2FsbF9s
aWZlY3ljbGUucGhwIFwKICAgIGFtaV9jbGllbnQucGhwOyBkbwoKICAgIGNwICIvcnVuL2FyY2hp
dmU5NDgvbW9ja3MvJEY5NDgiIFwKICAgICAgICAiL29wdC9kaWFsdXAvJEY5NDgiCmRvbmUKCmVj
aG8gIlBBU1M6IFBSSVZBVEUgSk9VUk5BTCBSRVNUT1JFRCIKZWNobyAiUEFTUzogUFJJVkFURSBB
U1RFUklTSyBSRVNUT1JFRCIKZWNobyAiUEFTUzogUFJJVkFURSBTT1VSQ0UgRklYVFVSRVMgUkVT
VE9SRUQiCgplY2hvICJQUk9EVUNUSU9OX0FSQ0hJVkVfU0FOREJPWF9JTlRFR1JBVElPTjogUEFT
UyIKZWNobyAiUFJPRFVDVElPTl9BUkNISVZFX0VYRUNVVEVEOiBOTyIKZWNobyAiQ1VUT1ZFUl9B
VVRIT1JJWkVEOiBOTyIK
B64TEST948
base64 -d /run/dialup-test948.b64 > /run/dialup-test948.sh
bash -n /run/dialup-test948.sh
. /run/dialup-test948.sh

cat > /run/dialup-test952.b64 <<'B64TEST952'
c2V0IC1ldW8gcGlwZWZhaWwKCmVjaG8KZWNobyAiPT09IEFSQ0hJVkUgVjAzIFBSSVZBVEUgU0lH
TkFUVVJFIFRFU1RTID09PSIKCjogIiR7U09DS0VUOj99Igo6ICIke0NPUFk6P30iCjogIiR7REI6
P30iCgp0ZXN0ICIkU09DS0VUIiA9IC9ydW4vZGlhbHVwLXByaXZhdGUtZGIvbXlzcWwuc29jawp0
ZXN0ICIkQ09QWSIgPSAvcnVuL3ByaXZhdGUtcGxhbm5lci1zb3VyY2UKCmZvciBNOTUyIGluIC9v
cHQvZGlhbHVwIC9ydW4gL3Zhci9saWIvbXlzcWw7IGRvCiAgICBhd2sgLXYgcD0iJE05NTIiICcK
ICAgICAgICAkNT09cCAmJiAvIC0gdG1wZnMgLyB7Zm91bmQ9MX0KICAgICAgICBFTkQge2V4aXQg
IWZvdW5kfQogICAgJyAvcHJvYy9zZWxmL21vdW50aW5mbwpkb25lCgpQUk9PRjk1Mj0kKAogICAg
bXlzcWwgLS1uby1kZWZhdWx0cyBcCiAgICAgICAgLS1wcm90b2NvbD1zb2NrZXQgXAogICAgICAg
IC0tc29ja2V0PSIkU09DS0VUIiBcCiAgICAgICAgLS11c2VyPXJvb3QgXAogICAgICAgIC0tYmF0
Y2ggLS1za2lwLWNvbHVtbi1uYW1lcyBcCiAgICAgICAgLS1leGVjdXRlPSJTRUxFQ1QgQEBkYXRh
ZGlyLEBAc2tpcF9uZXR3b3JraW5nOyIKKQoKZ3JlcCAtRnhxIFwKICAgICQnL3J1bi9kaWFsdXAt
cHJpdmF0ZS1kYi9kYXRhL1x0MScgPDw8ICIkUFJPT0Y5NTIiCgplY2hvICJQQVNTOiBQUklWQVRF
IERBVEFCQVNFIEFORCBGSUxFU1lTVEVNIgoKVE9PTDk1Mj0vb3B0L2RpYWx1cC9wcmlvcml0eV9w
cm9kdWN0aW9uX21hbnVhbF9hcmNoaXZlX3YwM19zdGFnZWQuc2gKSjk1Mj0vb3B0L2RpYWx1cC9w
cmlvcml0eV9jeWNsZV92MjNfc3RhdGVfc3RhZ2VkLmpzb24KCnByaW50ZiAnJXNcbicgXAonYjg1
M2NkNDIzMmUzYzBlM2YxOWFmN2M2MTEwNzI4NzE4NGM4ZGQ2ZTBjZTY1OTk5ZWQwN2EzNDQzYTI4
ZjM5OCAgL29wdC9kaWFsdXAvcHJpb3JpdHlfcHJvZHVjdGlvbl9tYW51YWxfYXJjaGl2ZV92MDNf
c3RhZ2VkLnNoJyB8CnNoYTI1NnN1bSAtYyAtCgp0ZXN0IC1mICIkSjk1MiIKdGVzdCAhIC1MICIk
Sjk1MiIKCkhBU0g5NTI9JChzaGEyNTZzdW0gIiRKOTUyIiB8IGF3ayAne3ByaW50ICQxfScpCgpD
WUNMRTk1Mj0kKAogICAgcGhwIC1yICcKICAgICAgICAkaj1qc29uX2RlY29kZShmaWxlX2dldF9j
b250ZW50cygKICAgICAgICAgICAgIi9vcHQvZGlhbHVwL3ByaW9yaXR5X2N5Y2xlX3YyM19zdGF0
ZV9zdGFnZWQuanNvbiIKICAgICAgICApLHRydWUpOwoKICAgICAgICAkYz1pc19hcnJheSgkaikg
PyAoJGpbImN5Y2xlX2lkIl0/P251bGwpIDogbnVsbDsKCiAgICAgICAgaWYgKCFpc19zdHJpbmco
JGMpIHx8CiAgICAgICAgICAgIHByZWdfbWF0Y2goIi9eW2EtZjAtOV17MzJ9JC9EIiwkYykhPT0x
IHx8CiAgICAgICAgICAgICgkalsidmVyc2lvbiJdPz9udWxsKSE9PTIzKSB7CiAgICAgICAgICAg
IGV4aXQoMik7CiAgICAgICAgfQoKICAgICAgICBlY2hvICRjOwogICAgJwopCgpta2RpciAtcCAv
cnVuL2FyY2hpdmU5NTIvdHJ1c3QgXAogICAgICAgICAvcnVuL2FyY2hpdmU5NTIvYXBwcm92YWxz
IFwKICAgICAgICAgL3J1bi9hcmNoaXZlOTUyL21vY2tzCgpjaG1vZCAwNzAwIC9ydW4vYXJjaGl2
ZTk1MiBcCiAgICAvcnVuL2FyY2hpdmU5NTIvdHJ1c3QgXAogICAgL3J1bi9hcmNoaXZlOTUyL2Fw
cHJvdmFscyBcCiAgICAvcnVuL2FyY2hpdmU5NTIvbW9ja3MKCmZvciBGOTUyIGluIFwKICAgIHJl
c2VydmF0aW9uLnBocCBcCiAgICBsaXZlX3Rlc3QucGhwIFwKICAgIGNhbGxfbGlmZWN5Y2xlLnBo
cCBcCiAgICBhbWlfY2xpZW50LnBocDsgZG8KCiAgICBjcCAiL29wdC9kaWFsdXAvJEY5NTIiIFwK
ICAgICAgICAiL3J1bi9hcmNoaXZlOTUyL21vY2tzLyRGOTUyIgoKICAgIGNwICIkQ09QWS8kRjk1
Mi5ob3N0OTMyIiBcCiAgICAgICAgIi9vcHQvZGlhbHVwLyRGOTUyIgpkb25lCgplY2hvCmVjaG8g
Ij09PSBDUkVBVEUgUFJJVkFURSBSU0EgVEVTVCBLRVkgPT09IgoKb3BlbnNzbCBnZW5wa2V5IFwK
ICAgIC1hbGdvcml0aG0gUlNBIFwKICAgIC1wa2V5b3B0IHJzYV9rZXlnZW5fYml0czoyMDQ4IFwK
ICAgIC1vdXQgL3J1bi9hcmNoaXZlOTUyL3ByaXZhdGUua2V5IFwKICAgID4vcnVuL2FyY2hpdmU5
NTIva2V5Z2VuLmxvZyAyPiYxCgpjaG1vZCAwNjAwIC9ydW4vYXJjaGl2ZTk1Mi9wcml2YXRlLmtl
eQoKb3BlbnNzbCBwa2V5IFwKICAgIC1pbiAvcnVuL2FyY2hpdmU5NTIvcHJpdmF0ZS5rZXkgXAog
ICAgLXB1Ym91dCBcCiAgICAtb3V0IC9ydW4vYXJjaGl2ZTk1Mi90cnVzdC9SRVZJRVdFUjk1Mi5w
ZW0gXAogICAgPi9kZXYvbnVsbCAyPiYxCgpCQVNFOTUyPSIvcnVuL2FyY2hpdmU5NTIvYXBwcm92
YWxzL0NBU0UtOTUyLSRDWUNMRTk1Mi0kSEFTSDk1MiIKUEFZTE9BRDk1Mj0iJEJBU0U5NTIuYXBw
cm92YWwiClNJRzk1Mj0iJEJBU0U5NTIuc2lnIgoKcHJpbnRmIFwKJ01JQ1JPSU5WRVNUX0RJQUxV
UF9NQU5VQUxfQVJDSElWRV9WMVxuY3ljbGVfaWQ9JXNcbmpvdXJuYWxfc2hhMjU2PSVzXG50aWNr
ZXQ9JXNcbm9wZXJhdG9yPSVzXG5yZXZpZXdlcj0lc1xuJyBcCiAgICAiJENZQ0xFOTUyIiBcCiAg
ICAiJEhBU0g5NTIiIFwKICAgIENBU0UtOTUyIFwKICAgIE9QRVJBVE9SOTUyIFwKICAgIFJFVklF
V0VSOTUyID4iJFBBWUxPQUQ5NTIiCgpzaWduOTUyKCkgewogICAgb3BlbnNzbCBkZ3N0IC1zaGEy
NTYgXAogICAgICAgIC1zaWduIC9ydW4vYXJjaGl2ZTk1Mi9wcml2YXRlLmtleSBcCiAgICAgICAg
LW91dCAiJFNJRzk1MiIgIiRQQVlMT0FEOTUyIgoKICAgIGNobW9kIDA2MDAgIiRTSUc5NTIiCn0K
CnNpZ245NTIKCmNobW9kIDA2MDAgIiRQQVlMT0FEOTUyIiBcCiAgICAvcnVuL2FyY2hpdmU5NTIv
dHJ1c3QvUkVWSUVXRVI5NTIucGVtCgpvcGVuc3NsIGRnc3QgLXNoYTI1NiBcCiAgICAtdmVyaWZ5
IC9ydW4vYXJjaGl2ZTk1Mi90cnVzdC9SRVZJRVdFUjk1Mi5wZW0gXAogICAgLXNpZ25hdHVyZSAi
JFNJRzk1MiIgXAogICAgIiRQQVlMT0FEOTUyIgoKZWNobyAiUEFTUzogUkVBTCBSU0EgU0lHTkFU
VVJFIFZFUklGSUVEIgoKZWNobwplY2hvICI9PT0gUFJJVkFURSBBU1RFUklTSyA9PT0iCgp0ZXN0
IC14IC9ydW4vcHJpdmF0ZS1hc3RlcmlzazkwNgoKY2F0ID4vcnVuL2FyY2hpdmU5NTIvYXN0ZXJp
c2sgPDwnQVNUOTUyJwojIS9iaW4vYmFzaApzZXQgLWV1byBwaXBlZmFpbAoKaWYgWyAiJCMiIC1l
cSAyIF0gJiYKICAgWyAiJDEiID0gIi1yeCIgXSAmJgogICBbICIkMiIgPSAiY29yZSBzaG93IGNo
YW5uZWxzIGNvdW50IiBdOyB0aGVuCgogICAgaWYgWyAtZiAvcnVuL2FyY2hpdmU5NTIvYWN0aXZl
IF07IHRoZW4KICAgICAgICBwcmludGYgJzEgYWN0aXZlIGNoYW5uZWxzXG4xIGFjdGl2ZSBjYWxs
c1xuJwogICAgZWxzZQogICAgICAgIHByaW50ZiAnMCBhY3RpdmUgY2hhbm5lbHNcbjAgYWN0aXZl
IGNhbGxzXG4nCiAgICBmaQoKICAgIGV4aXQgMApmaQoKZXhlYyAvcnVuL3ByaXZhdGUtYXN0ZXJp
c2s5MDYgIiRAIgpBU1Q5NTIKCmNobW9kIDA3MDAgL3J1bi9hcmNoaXZlOTUyL2FzdGVyaXNrCm1v
dW50IC0tYmluZCAvcnVuL2FyY2hpdmU5NTIvYXN0ZXJpc2sgL3Vzci9zYmluL2FzdGVyaXNrCgpl
Y2hvCmVjaG8gIj09PSBQQVRDSCBQUklWQVRFIENPUFkgT05MWSA9PT0iCgpjYXQgPi9ydW4vYXJj
aGl2ZTk1Mi9wYXRjaC5waHAgPDwnUEhQOTUyJwo8P3BocApkZWNsYXJlKHN0cmljdF90eXBlcz0x
KTsKCiRwPScvb3B0L2RpYWx1cC9wcmlvcml0eV9wcm9kdWN0aW9uX21hbnVhbF9hcmNoaXZlX3Yw
M19zdGFnZWQuc2gnOwokcz1maWxlX2dldF9jb250ZW50cygkcCk7CgppZiAoIWlzX3N0cmluZygk
cykgfHwKICAgIGhhc2goJ3NoYTI1NicsJHMpIT09CiAgICAnYjg1M2NkNDIzMmUzYzBlM2YxOWFm
N2M2MTEwNzI4NzE4NGM4ZGQ2ZTBjZTY1OTk5ZWQwN2EzNDQzYTI4ZjM5OCcpIHsKICAgIGV4aXQo
Mik7Cn0KCmZ1bmN0aW9uIHBhdGNoOTUyKHN0cmluZyAkcyxzdHJpbmcgJG9sZCxzdHJpbmcgJG5l
dyk6IHN0cmluZyB7CiAgICBpZiAoc3Vic3RyX2NvdW50KCRzLCRvbGQpIT09MSkgewogICAgICAg
IGZ3cml0ZShTVERFUlIsIkZBSUw6IFBSSVZBVEVfUEFUQ0hfQU5DSE9SXG4iKTsKICAgICAgICBl
eGl0KDIpOwogICAgfQogICAgcmV0dXJuIHN0cl9yZXBsYWNlKCRvbGQsJG5ldywkcyk7Cn0KCiRz
PXBhdGNoOTUyKAogICAgJHMsCiAgICAnL2V0Yy9kaWFsdXAvbWFudWFsLWFyY2hpdmUtcmV2aWV3
ZXJzJywKICAgICcvcnVuL2FyY2hpdmU5NTIvdHJ1c3QnCik7Cgokcz1wYXRjaDk1MigKICAgICRz
LAogICAgJy92YXIvbGliL2RpYWx1cC9tYW51YWwtYXJjaGl2ZS1hcHByb3ZhbHMnLAogICAgJy9y
dW4vYXJjaGl2ZTk1Mi9hcHByb3ZhbHMnCik7CgovKgogKiBUaGVzZSBleGNlcHRpb25zIGFwcGx5
IE9OTFkgdG8gdGhlIHByaXZhdGUgdGVzdCBjb3B5LgogKiBBbGwgY3J5cHRvZ3JhcGhpYywgZGF0
YWJhc2UsIGNoYW5uZWwgYW5kIGxvY2tpbmcgY2hlY2tzIHJlbWFpbi4KICovCgokZXhjZXB0aW9u
cz08PDwnRVhDRVBUOTUyJwogICAgY2FzZSAiJDEiIGluCiAgICAgICAgV1JPTkdfSE9TVHxJTlRF
UkFDVElWRV9URVJNSU5BTF9SRVFVSVJFRHxQUklWQVRFX1NBTkRCT1hfTk9UX1BST0RVQ1RJT058
UFJJVkFURV9EQVRBQkFTRV9QUkVTRU5UKQogICAgICAgICAgICBlY2hvICJQUklWQVRFX1RFU1Rf
T05MWV9CWVBBU1M6ICQxIgogICAgICAgICAgICByZXR1cm4gMAogICAgICAgICAgICA7OwogICAg
ZXNhYwpFWENFUFQ5NTI7Cgokcz1wYXRjaDk1MigKICAgICRzLAogICAgJ2Rlbnk5NDYoKSB7JywK
ICAgICdkZW55OTQ2KCkgeycuIlxuIi4kZXhjZXB0aW9ucwopOwoKJHJlcG9ydD08PDwnUkVQT1JU
OTUyJwpjcCAvcnVuL2FyY2hpdmU5NTIvbW9ja3MvYW1pX2NsaWVudC5waHAgXAogICAgL29wdC9k
aWFsdXAvYW1pX2NsaWVudC5waHAKZWNobyAiU0FOREJPWF9BTUlfTU9DS19SRVNUT1JFRDogWUVT
IgpSRVBPUlQ5NTI7Cgokcz1wYXRjaDk1MigKICAgICRzLAogICAgJ2VjaG8gIj09PSBVTklGSUVE
IFJFQ09WRVJZIEVWSURFTkNFID09PSInLAogICAgJHJlcG9ydC4iXG4iLgogICAgJ2VjaG8gIj09
PSBVTklGSUVEIFJFQ09WRVJZIEVWSURFTkNFID09PSInCik7CgokZmluYWw9PDw8J0ZJTkFMOTUy
JwpjcCAvcnVuL3ByaXZhdGUtcGxhbm5lci1zb3VyY2UvYW1pX2NsaWVudC5waHAuaG9zdDkzMiBc
CiAgICAvb3B0L2RpYWx1cC9hbWlfY2xpZW50LnBocAoKcHJpbnRmICclc1xuJyBcCidhZjM0YmI2
YTI1NjkzNTE3NDE1NWFjMzZlMzJhODYyNzY5M2M3ZWRjYzY5NzZmMjIxZjhkOTIyZDNhMWVmM2Ux
ICAvb3B0L2RpYWx1cC9hbWlfY2xpZW50LnBocCcgfApzaGEyNTZzdW0gLWMgLSB8fCBleGl0IDIK
CmVjaG8gIlNBTkRCT1hfT1JJR0lOQUxfQU1JX1NPVVJDRV9SRVNUT1JFRDogWUVTIgpGSU5BTDk1
MjsKCiRzPXBhdGNoOTUyKAogICAgJHMsCiAgICAnZWNobyAiPT09IEZJTkFMIFJFU0VSVkFUSU9O
IFJFQ0hFQ0sgVU5ERVIgTE9DS1MgPT09IicsCiAgICAkZmluYWwuIlxuIi4KICAgICdlY2hvICI9
PT0gRklOQUwgUkVTRVJWQVRJT04gUkVDSEVDSyBVTkRFUiBMT0NLUyA9PT0iJwopOwoKaWYgKGZp
bGVfcHV0X2NvbnRlbnRzKCRwLCRzKSE9PXN0cmxlbigkcykpIHsKICAgIGV4aXQoMyk7Cn0KCmVj
aG8gIlBBU1M6IFBSSVZBVEUgVjAzIFRFU1QgQ09QWSBQUkVQQVJFRFxuIjsKUEhQOTUyCgpwaHAg
LWwgL3J1bi9hcmNoaXZlOTUyL3BhdGNoLnBocApwaHAgL3J1bi9hcmNoaXZlOTUyL3BhdGNoLnBo
cApiYXNoIC1uICIkVE9PTDk1MiIKCnJ1bjk1MigpIHsKICAgIHByaW50ZiAnJXNcbicgIiRDWUNM
RTk1MiIgfAogICAgICAgIHRpbWVvdXQgLWsgM3MgMTE1cyBcCiAgICAgICAgYmFzaCAiJFRPT0w5
NTIiIC0tYXJjaGl2ZSBcCiAgICAgICAgIi0tY3ljbGU9JENZQ0xFOTUyIiBcCiAgICAgICAgIi0t
c2hhPSRIQVNIOTUyIiBcCiAgICAgICAgLS10aWNrZXQ9Q0FTRS05NTIgXAogICAgICAgIC0tb3Bl
cmF0b3I9T1BFUkFUT1I5NTIgXAogICAgICAgIC0tcmV2aWV3ZXI9UkVWSUVXRVI5NTIgXAogICAg
ICAgIC0tYWNrPUlfQUNDRVBUX1VOUFJPVkVOX0hJU1RPUklDQUxfQ0FMTF9BQlNFTkNFX0FGVEVS
X0lOREVQRU5ERU5UX1JFVklFVwp9CgpibG9ja2VkOTUyKCkgewogICAgbG9jYWwgZXhwZWN0ZWQ9
IiQxIgogICAgbG9jYWwgbGFiZWw9IiQyIgogICAgbG9jYWwgcmM9MAoKICAgIHJ1bjk1MiA+IiRE
Qi9hcmNoaXZlOTUyLW5lZ2F0aXZlLm91dCIgMj4mMSB8fCByYz0kPwoKICAgIGVjaG8gIiRsYWJl
bCBFWElUX0NPREU6ICRyYyIKCiAgICB0ZXN0ICIkcmMiIC1lcSAyCgogICAgaWYgISBncmVwIC1G
eHEgXAogICAgICAgICJNQU5VQUxfQVJDSElWRV9SRVNVTFQ6IEJMT0NLRURfJGV4cGVjdGVkIiBc
CiAgICAgICAgIiREQi9hcmNoaXZlOTUyLW5lZ2F0aXZlLm91dCI7IHRoZW4KCiAgICAgICAgdGFp
bCAtbiA2NSAiJERCL2FyY2hpdmU5NTItbmVnYXRpdmUub3V0IgogICAgICAgIGV4aXQgODEKICAg
IGZpCgogICAgdGVzdCAtZiAiJEo5NTIiCiAgICB0ZXN0ICIkKHNoYTI1NnN1bSAiJEo5NTIiIHwg
YXdrICd7cHJpbnQgJDF9JykiID0gXAogICAgICAgICIkSEFTSDk1MiIKCiAgICBlY2hvICIkbGFi
ZWw6IFBBU1MiCn0KCmVjaG8KZWNobyAiPT09IE5FR0FUSVZFIDE6IE1JU1NJTkcgVFJVU1RFRCBL
RVkgPT09IgoKbXYgL3J1bi9hcmNoaXZlOTUyL3RydXN0L1JFVklFV0VSOTUyLnBlbSBcCiAgICAv
cnVuL2FyY2hpdmU5NTIva2V5LWJhY2t1cC5wZW0KCmJsb2NrZWQ5NTIgUkVWSUVXX0VWSURFTkNF
X01JU1NJTkcgXAogICAgU0lHTkFUVVJFX01JU1NJTkdfVFJVU1RfQkxPQ0sKCm12IC9ydW4vYXJj
aGl2ZTk1Mi9rZXktYmFja3VwLnBlbSBcCiAgICAvcnVuL2FyY2hpdmU5NTIvdHJ1c3QvUkVWSUVX
RVI5NTIucGVtCgplY2hvCmVjaG8gIj09PSBORUdBVElWRSAyOiBBTFRFUkVEIFBBWUxPQUQgPT09
IgoKY3AgIiRQQVlMT0FEOTUyIiAvcnVuL2FyY2hpdmU5NTIvcGF5bG9hZC1iYWNrdXAKCnByaW50
ZiAnYWx0ZXJlZD15ZXNcbicgPj4iJFBBWUxPQUQ5NTIiCgpibG9ja2VkOTUyIFJFVklFV19QQVlM
T0FEX01JU01BVENIIFwKICAgIFNJR05BVFVSRV9QQVlMT0FEX1RBTVBFUl9CTE9DSwoKY3AgL3J1
bi9hcmNoaXZlOTUyL3BheWxvYWQtYmFja3VwICIkUEFZTE9BRDk1MiIKY2htb2QgMDYwMCAiJFBB
WUxPQUQ5NTIiCgplY2hvCmVjaG8gIj09PSBORUdBVElWRSAzOiBNT0RJRklFRCBTSUdOQVRVUkUg
QllURSA9PT0iCgpwaHAgLXIgJwogICAgJHA9JGFyZ3ZbMV07CiAgICAkcz1maWxlX2dldF9jb250
ZW50cygkcCk7CiAgICBpZiAoIWlzX3N0cmluZygkcykgfHwgc3RybGVuKCRzKSE9PTI1NikgZXhp
dCgyKTsKICAgICRzWzBdPWNocihvcmQoJHNbMF0pXjEpOwogICAgaWYgKGZpbGVfcHV0X2NvbnRl
bnRzKCRwLCRzKSE9PXN0cmxlbigkcykpIGV4aXQoMyk7CicgIiRTSUc5NTIiCgpibG9ja2VkOTUy
IFJFVklFV19TSUdOQVRVUkVfSU5WQUxJRCBcCiAgICBTSUdOQVRVUkVfQllURV9UQU1QRVJfQkxP
Q0sKCnNpZ245NTIKCmVjaG8KZWNobyAiPT09IE5FR0FUSVZFIDQ6IEFQUEVOREVEIFNJR05BVFVS
RSBCWVRFID09PSIKCnByaW50ZiAnWCcgPj4iJFNJRzk1MiIKCmJsb2NrZWQ5NTIgUkVWSUVXX1NJ
R05BVFVSRV9MRU5HVEggXAogICAgU0lHTkFUVVJFX0VYVFJBX0JZVEVfQkxPQ0sKCnNpZ245NTIK
CmVjaG8KZWNobyAiPT09IE5FR0FUSVZFIDU6IEFDVElWRSBDSEFOTkVMID09PSIKCnRvdWNoIC9y
dW4vYXJjaGl2ZTk1Mi9hY3RpdmUKClJDOTUyPTAKcnVuOTUyID4iJERCL2FyY2hpdmU5NTItYWN0
aXZlLm91dCIgMj4mMSB8fCBSQzk1Mj0kPwoKdGVzdCAiJFJDOTUyIiAtZXEgMgoKZ3JlcCAtRnhx
ICdSU0FfU0lHTkFUVVJFX0xFTkdUSDogVkVSSUZJRUQnIFwKICAgICIkREIvYXJjaGl2ZTk1Mi1h
Y3RpdmUub3V0IgoKZ3JlcCAtRnhxICdHTE9CQUxfQVNURVJJU0tfSURMRTogTk9UX1ZFUklGSUVE
JyBcCiAgICAiJERCL2FyY2hpdmU5NTItYWN0aXZlLm91dCIKCmdyZXAgLUZ4cSBcCiAgICAnQkxP
Q0tFUjogQUNUSVZFX09SX1VOS05PV05fQVNURVJJU0tfQ0hBTk5FTFMnIFwKICAgICIkREIvYXJj
aGl2ZTk1Mi1hY3RpdmUub3V0IgoKdGVzdCAtZiAiJEo5NTIiCgplY2hvICJTSUdORURfQVBQUk9W
QUxfQUNUSVZFX0NIQU5ORUxfQkxPQ0s6IFBBU1MiCgplY2hvCmVjaG8gIj09PSBQT1NJVElWRTog
U0lHTkVEIEFSQ0hJVkUgVU5ERVIgTE9DS1MgPT09IgoKcm0gLWYgL3J1bi9hcmNoaXZlOTUyL2Fj
dGl2ZQoKZm9yIEY5NTIgaW4gXAogICAgcmVzZXJ2YXRpb24ucGhwIFwKICAgIGxpdmVfdGVzdC5w
aHAgXAogICAgY2FsbF9saWZlY3ljbGUucGhwIFwKICAgIGFtaV9jbGllbnQucGhwOyBkbwoKICAg
IGNwICIkQ09QWS8kRjk1Mi5ob3N0OTMyIiBcCiAgICAgICAgIi9vcHQvZGlhbHVwLyRGOTUyIgpk
b25lCgpSQzk1Mj0wCgpydW45NTIgPiIkREIvYXJjaGl2ZTk1Mi1wb3NpdGl2ZS5vdXQiIDI+JjEg
fHwgUkM5NTI9JD8KCmVjaG8gIlNJR05FRF9BUkNISVZFX0VYSVRfQ09ERTogJFJDOTUyIgoKZ3Jl
cCAtRSBcCideUlNBX3xeSU5ERVBFTkRFTlRfUkVWSUVXX1NJR05BVFVSRTp8XkZJTkFMX1NJR05F
RF9SRVZJRVdfUkVDSEVDSzp8XkFSQ0hJVkVfRVhDTFVTSVZFX0xPQ0tTOnxeQVJDSElWRV9GSU5B
TF9SRVNFUlZBVElPTl9SRUNIRUNLOnxeTUFOVUFMX0FSQ0hJVkVfUkVTVUxUOnxeQkxPQ0tFUjon
IFwKIiREQi9hcmNoaXZlOTUyLXBvc2l0aXZlLm91dCIgfHwgdHJ1ZQoKaWYgWyAiJFJDOTUyIiAt
bmUgMCBdOyB0aGVuCiAgICB0YWlsIC1uIDExMCAiJERCL2FyY2hpdmU5NTItcG9zaXRpdmUub3V0
IgogICAgZXhpdCA4MgpmaQoKZm9yIEU5NTIgaW4gXAogICAgJ1JTQV9QVUJMSUNfS0VZX1RZUEU6
IFZFUklGSUVEX1JTQScgXAogICAgJ1JTQV9TSUdOQVRVUkVfTEVOR1RIOiBWRVJJRklFRCcgXAog
ICAgJ0lOREVQRU5ERU5UX1JFVklFV19TSUdOQVRVUkU6IFZFUklGSUVEJyBcCiAgICAnRklOQUxf
U0lHTkVEX1JFVklFV19SRUNIRUNLOiBQQVNTJyBcCiAgICAnQVJDSElWRV9FWENMVVNJVkVfTE9D
S1M6IFZFUklGSUVEX0hFTEQnIFwKICAgICdBUkNISVZFX0dMT0JBTF9DSEFOTkVMX0lETEU6IFZF
UklGSUVEX0FUX0ZJTkFMX1NOQVBTSE9UJyBcCiAgICAnQVJDSElWRV9GSU5BTF9SRVNFUlZBVElP
Tl9SRUNIRUNLOiBQQVNTJyBcCiAgICAnUEFTUzogTUFOVUFMIEFSQ0hJVkUgU0hBMjU2IFZFUklG
SUVEJyBcCiAgICAnUEFTUzogT1BFUkFUT1IgUkVWSUVXIFJFQ0VJUFQgV1JJVFRFTicgXAogICAg
J01BTlVBTF9BUkNISVZFX1JFU1VMVDogQVJDSElWRURfUFJPRFVDVElPTl9NQU5VQUwnOyBkbwoK
ICAgIGdyZXAgLUZ4cSAiJEU5NTIiICIkREIvYXJjaGl2ZTk1Mi1wb3NpdGl2ZS5vdXQiIHx8IHsK
ICAgICAgICBlY2hvICJGQUlMOiBNSVNTSU5HX0VWSURFTkNFOiAkRTk1MiIKICAgICAgICB0YWls
IC1uIDExMCAiJERCL2FyY2hpdmU5NTItcG9zaXRpdmUub3V0IgogICAgICAgIGV4aXQgODMKICAg
IH0KZG9uZQoKVEFSR0VUOTUyPSIvb3B0L2RpYWx1cC9yZWNvdmVyeV9hcmNoaXZlX3N0YWdlZC8k
Q1lDTEU5NTItJEhBU0g5NTIuanNvbiIKUkVDRUlQVDk1Mj0iJFRBUkdFVDk1Mi5yZXZpZXcuanNv
biIKCnRlc3QgISAtZSAiJEo5NTIiCnRlc3QgLWYgIiRUQVJHRVQ5NTIiCnRlc3QgLWYgIiRSRUNF
SVBUOTUyIgoKdGVzdCAiJChzaGEyNTZzdW0gIiRUQVJHRVQ5NTIiIHwgYXdrICd7cHJpbnQgJDF9
JykiID0gXAogICAgIiRIQVNIOTUyIgoKU0lHSEFTSDk1Mj0kKHNoYTI1NnN1bSAiJFNJRzk1MiIg
fCBhd2sgJ3twcmludCAkMX0nKQpQQVlIQVNIOTUyPSQoc2hhMjU2c3VtICIkUEFZTE9BRDk1MiIg
fCBhd2sgJ3twcmludCAkMX0nKQoKcGhwIC1yICcKICAgICRyPWpzb25fZGVjb2RlKGZpbGVfZ2V0
X2NvbnRlbnRzKCRhcmd2WzFdKSx0cnVlKTsKICAgIGlmICghaXNfYXJyYXkoJHIpIHx8CiAgICAg
ICAgKCRyWyJtb2RlIl0/P251bGwpIT09InByb2R1Y3Rpb24iIHx8CiAgICAgICAgKCRyWyJ0aWNr
ZXQiXT8/bnVsbCkhPT0iQ0FTRS05NTIiIHx8CiAgICAgICAgKCRyWyJyZXZpZXdfc2lnbmF0dXJl
X3NoYTI1NiJdPz9udWxsKSE9PSRhcmd2WzJdIHx8CiAgICAgICAgKCRyWyJyZXZpZXdfcGF5bG9h
ZF9zaGEyNTYiXT8/bnVsbCkhPT0kYXJndlszXSB8fAogICAgICAgICgkclsib3BlcmF0b3Jfcmlz
a19hY2NlcHRhbmNlIl0/P251bGwpIT09dHJ1ZSkgewogICAgICAgIGV4aXQoMik7CiAgICB9CiAg
ICBlY2hvICJTSUdORURfUkVWSUVXX0FVRElUX1JFQ0VJUFQ6IFBBU1NcbiI7CicgIiRSRUNFSVBU
OTUyIiAiJFNJR0hBU0g5NTIiICIkUEFZSEFTSDk1MiIKCmVjaG8gIlNJR05FRF9SRVZJRVdfTE9D
S19IRUxEX0FSQ0hJVkU6IFBBU1MiCmVjaG8gIlNJR05FRF9SRVZJRVdfQVJDSElWRV9TSEEyNTY6
IFBBU1MiCgplY2hvCmVjaG8gIj09PSBSRVNUT1JFIFBSSVZBVEUgSEFSTkVTUyBTVEFURSA9PT0i
CgptdiAiJFRBUkdFVDk1MiIgIiRKOTUyIgpybSAtZiAiJFJFQ0VJUFQ5NTIiCgp0ZXN0IC1mICIk
Sjk1MiIKdGVzdCAiJChzaGEyNTZzdW0gIiRKOTUyIiB8IGF3ayAne3ByaW50ICQxfScpIiA9IFwK
ICAgICIkSEFTSDk1MiIKCnVtb3VudCAvdXNyL3NiaW4vYXN0ZXJpc2sKCmZvciBGOTUyIGluIFwK
ICAgIHJlc2VydmF0aW9uLnBocCBcCiAgICBsaXZlX3Rlc3QucGhwIFwKICAgIGNhbGxfbGlmZWN5
Y2xlLnBocCBcCiAgICBhbWlfY2xpZW50LnBocDsgZG8KCiAgICBjcCAiL3J1bi9hcmNoaXZlOTUy
L21vY2tzLyRGOTUyIiBcCiAgICAgICAgIi9vcHQvZGlhbHVwLyRGOTUyIgpkb25lCgpybSAtZiAv
cnVuL2FyY2hpdmU5NTIvcHJpdmF0ZS5rZXkKCmVjaG8gIlBBU1M6IFBSSVZBVEUgSk9VUk5BTCBS
RVNUT1JFRCIKZWNobyAiUEFTUzogUFJJVkFURSBBU1RFUklTSyBSRVNUT1JFRCIKZWNobyAiUEFT
UzogUFJJVkFURSBTT1VSQ0VTIFJFU1RPUkVEIgoKZWNobyAiU0lHTkVEX1JFVklFV19WMDNfSU5U
RUdSQVRJT046IFBBU1MiCmVjaG8gIlJFQUxfUFJPRFVDVElPTl9BUkNISVZFX0VYRUNVVEVEOiBO
TyIKZWNobyAiQ1VUT1ZFUl9BVVRIT1JJWkVEOiBOTyIK
B64TEST952
base64 -d /run/dialup-test952.b64 > /run/dialup-test952.sh
bash -n /run/dialup-test952.sh
. /run/dialup-test952.sh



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
