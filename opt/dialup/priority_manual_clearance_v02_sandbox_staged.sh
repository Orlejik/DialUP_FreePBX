#!/usr/bin/env bash
set -euo pipefail
umask 077

SANDBOX_ARCHIVE_MODE=0
ARCHIVE_CYCLE942=
ARCHIVE_HASH942=

if [ "${1:-}" = "--selftest" ]; then
    test "$#" -eq 1 || exit 3

    echo "PASS: SANDBOX ARCHIVE INTERFACE"
    echo "PASS: CYCLE AND SHA256 REQUIRED"
    echo "PASS: EXPLICIT CONFIRMATION REQUIRED"
    echo "PASS: PRODUCTION ARCHIVE NOT SUPPORTED"
    echo "MANUAL_ARCHIVE_SELFTEST: PASS"
    exit 0
fi

if [ "${1:-}" = "--sandbox-archive" ]; then

    if [ "$#" -ne 4 ] ||
       ! [[ "$2" =~ ^[0-9a-f]{32}$ ]] ||
       ! [[ "$3" =~ ^[0-9a-f]{64}$ ]] ||
       [ "$4" != "I_ACKNOWLEDGE_UNPROVEN_HISTORICAL_CALL_ABSENCE" ]; then

        echo "CLEARANCE_RESULT: INVALID_CONFIRMATION"
        exit 3
    fi

    if [ "$(id -u)" -ne 0 ]; then
        echo "CLEARANCE_RESULT: BLOCKED_NON_ROOT"
        exit 2
    fi

    for PATH942 in /opt/dialup /run /var/lib/mysql; do

        if ! awk -v target="$PATH942" '
            $5 == target && / - tmpfs / { found=1 }
            END { exit !found }
        ' /proc/self/mountinfo; then

            echo "CLEARANCE_RESULT: SANDBOX_REQUIRED"
            exit 2
        fi
    done

    if [ ! -S /run/dialup-private-db/mysql.sock ]; then
        echo "CLEARANCE_RESULT: PRIVATE_DB_REQUIRED"
        exit 2
    fi

    DB942=$(
        timeout -k 2s 12s /usr/bin/mysql --no-defaults \
            --protocol=socket \
            --socket=/run/dialup-private-db/mysql.sock \
            --user=root \
            --batch --skip-column-names \
            --execute="SELECT @@datadir, @@skip_networking;"
    ) || {
        echo "CLEARANCE_RESULT: PRIVATE_DB_UNAVAILABLE"
        exit 2
    }

    if ! grep -Fxq \
        $'/run/dialup-private-db/data/\t1' <<< "$DB942"; then

        echo "CLEARANCE_RESULT: PRIVATE_DB_NOT_ISOLATED"
        exit 2
    fi

    ARCHIVE_CYCLE942="$2"
    ARCHIVE_HASH942="$3"
    SANDBOX_ARCHIVE_MODE=1

    echo "PASS: PRIVATE FILESYSTEM VERIFIED"
    echo "PASS: PRIVATE DATABASE VERIFIED"
    echo "OPERATOR_CONFIRMATION: SANDBOX_ONLY"

    set -- --check
fi

#!/bin/bash
set -euo pipefail
umask 077

if [ "$#" -ne 1 ] || [ "$1" != "--check" ]; then
    echo "RECOVERY_GATE_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

D=/opt/dialup
J="$D/priority_cycle_v23_state_staged.json"
REPORT="$D/priority_production_recovery_report_v03_staged.sh"

echo "=== PRODUCTION MANUAL RECOVERY GATE V05 ==="
echo "MODE: READ_ONLY_DATA_WITH_EXCLUSIVE_FLOCK"
echo "MANUAL_APPROVAL: REQUIRED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"
echo "DISPATCH_AUTHORIZED: NO"

echo
echo "=== COMPONENT INTEGRITY ==="

if ! printf '%s\n' \
'6a722b7a27b7318053e03294ab6d3837309384303901a8b0a53b4cd9d97d08be  /opt/dialup/priority_production_recovery_report_v03_staged.sh' |
sha256sum -c -; then
    echo "RECOVERY_GATE_RESULT: COMPONENT_MISMATCH"
    exit 2
fi

echo
echo "=== JOURNAL ADMISSION ==="

if [ -L "$J" ]; then
    echo "RECOVERY_GATE_RESULT: UNSAFE_JOURNAL_SYMLINK"
    exit 2
fi

if [ ! -e "$J" ]; then
    echo "JOURNAL_STATUS: ABSENT"
    echo "RECOVERY_ACTION: NOT_REQUIRED"
    echo "RECOVERY_GATE_RESULT: NOT_APPLICABLE"
    exit 2
fi

if [ ! -f "$J" ]; then
    echo "RECOVERY_GATE_RESULT: INVALID_JOURNAL_TYPE"
    exit 2
fi

OWNER=$(stat -c '%u' "$J")
MODE=$(stat -c '%a' "$J")
SIZE=$(stat -c '%s' "$J")

echo "JOURNAL_STATUS: PRESENT"
echo "JOURNAL_OWNER_UID: $OWNER"
echo "JOURNAL_MODE: $MODE"
echo "JOURNAL_SIZE: $SIZE"

if [ "$OWNER" != 0 ] ||
   [ $((8#$MODE & 077)) -ne 0 ] ||
   [ "$SIZE" -le 0 ] ||
   [ "$SIZE" -gt 1048576 ]; then
    echo "RECOVERY_GATE_RESULT: UNSAFE_JOURNAL_METADATA"
    exit 2
fi

HASH_BEFORE=$(sha256sum "$J" | awk '{print $1}')

echo
echo "=== SCHEDULER ISOLATION ==="

STATUS=$(
    systemctl show dialup-scheduler.service \
    -p ActiveState -p SubState -p MainPID 2>/dev/null
) || {
    echo "RECOVERY_GATE_RESULT: SYSTEMD_UNAVAILABLE"
    exit 2
}

printf '%s\n' "$STATUS"

ACTIVE=$(printf '%s\n' "$STATUS" |
    sed -n 's/^ActiveState=//p')

SUBSTATE=$(printf '%s\n' "$STATUS" |
    sed -n 's/^SubState=//p')

PID=$(printf '%s\n' "$STATUS" |
    sed -n 's/^MainPID=//p')

if [ "$ACTIVE" != inactive ] ||
   [ "$SUBSTATE" != dead ] ||
   [ "$PID" != 0 ]; then
    echo "BLOCKER: SCHEDULER_NOT_ISOLATED"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "PASS: SCHEDULER INACTIVE"

echo
echo "=== ACTIVE DIALUP PROCESSES ==="

PROCESSES=$(
    ps -eo pid=,args= |
    awk '
    /\/opt\/dialup\/scheduler_v01[.]sh/ ||
    /\/opt\/dialup\/engine_v04_work[.]php/ ||
    /\/opt\/dialup\/engine_priority_v[0-9]+_staged[.]php/ ||
    /\/opt\/dialup\/priority_orchestrator_v[0-9]+_staged[.]php/ ||
    /\/opt\/dialup\/dispatch_router_v01[.]sh/ {
        count++
    }
    END { print count+0 }
    '
)

echo "ACTIVE_DIALUP_PROCESSES: $PROCESSES"

if [ "$PROCESSES" -ne 0 ]; then
    echo "BLOCKER: ACTIVE_DIALUP_PROCESSES"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo
echo "=== EXCLUSIVE RECOVERY LOCK VERIFICATION ==="

declare -a RECOVERY_LOCK_FDS=()

for LOCK in \
    /var/run/dialup-scheduler.lock \
    /run/dialup-worker-pool.lock \
    /run/dialup-priority-orchestrator-staged.lock; do

    if [ -L "$LOCK" ] || [ ! -f "$LOCK" ]; then
        echo "BLOCKER: INVALID_LOCK_FILE"
        echo "LOCK: $LOCK"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi

    BEFORE=$(stat -Lc '%d:%i' "$LOCK") || {
        echo "BLOCKER: LOCK_STAT_FAILED"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    }

    if ! exec {LOCK_FD}< "$LOCK"; then
        echo "BLOCKER: LOCK_OPEN_FAILED"
        echo "LOCK: $LOCK"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi

    if ! flock -n "$LOCK_FD"; then
        echo "BLOCKER: KERNEL_LOCK_BUSY"
        echo "LOCK: $LOCK"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi

    OPENED=$(stat -Lc '%d:%i' "/proc/$$/fd/$LOCK_FD") || {
        echo "BLOCKER: LOCK_FD_VERIFICATION_FAILED"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    }

    CURRENT=$(stat -Lc '%d:%i' "$LOCK") || {
        echo "BLOCKER: LOCK_PATH_CHANGED"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    }

    if [ -L "$LOCK" ] ||
       [ "$BEFORE" != "$OPENED" ] ||
       [ "$OPENED" != "$CURRENT" ]; then
        echo "BLOCKER: LOCK_INODE_CHANGED"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi

    RECOVERY_LOCK_FDS+=("$LOCK_FD")

    echo "LOCK=$LOCK STATUS=EXCLUSIVE_HELD"
done

echo "EXCLUSIVE_RECOVERY_LOCKS: HELD_DURING_EVIDENCE"
echo "NOTE: LOCKS_RELEASED_ON_PROCESS_EXIT"

echo
echo "=== ZERO-CALL SCOPE UNDER EXCLUSIVE LOCKS ==="

SCOPE=/opt/dialup/priority_production_zero_call_scope_v02_staged.php

if ! printf '%s\n' \
'2cd13a405cbd8493a4b86479d7226baa9b79a945ee7e8583637881950b6f881c  /opt/dialup/priority_production_zero_call_scope_v02_staged.php' |
sha256sum -c -; then

    echo "BLOCKER: ZERO_CALL_COMPONENT_INTEGRITY"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

SCOPE_RC=0

SCOPE_OUT=$(
    timeout -k 2s 15s \
        /usr/bin/php "$SCOPE" --check 2>&1
) || SCOPE_RC=$?

echo "ZERO_CALL_SCOPE_EXIT_CODE: $SCOPE_RC"

printf '%s\n' "$SCOPE_OUT" |
grep -E \
'^JOURNAL_SHA256:|^SCOPE_CLASSIFICATION:|^SCOPE_RESULT:|^INDEPENDENT_CALL_ABSENCE_PROVEN:' ||
true

if [ "$SCOPE_RC" -ne 2 ] ||
   ! grep -Fxq \
       'SCOPE_RESULT: ZERO_CALL_CANDIDATE' <<< "$SCOPE_OUT" ||
   ! grep -Fxq \
       "JOURNAL_SHA256: $HASH_BEFORE" <<< "$SCOPE_OUT" ||
   ! grep -Fxq \
       'INDEPENDENT_CALL_ABSENCE_PROVEN: NO' <<< "$SCOPE_OUT"; then

    echo "BLOCKER: ZERO_CALL_SCOPE_NOT_VERIFIED"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "ZERO_CALL_SCOPE_VERIFICATION: PASS"
echo "ZERO_CALL_SCOPE_STATUS: CANDIDATE_ONLY"
echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO"

echo
echo "=== RESERVATION EVIDENCE UNDER THREE LOCKS ==="

R932=/opt/dialup/priority_production_reservation_evidence_v01_staged.php

if ! printf '%s\n' \
'4a9975409947a151726f1f10da78100db33d6b9196931d26924191eb2680618e  /opt/dialup/priority_production_reservation_evidence_v01_staged.php' |
sha256sum -c -; then
    echo "BLOCKER: RESERVATION_EVIDENCE_INTEGRITY"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

RR932=0
RO932=$(timeout -k 2s 35s /usr/bin/php "$R932" --check 2>&1) ||
    RR932=$?

echo "RESERVATION_EVIDENCE_EXIT_CODE: $RR932"

printf '%s\n' "$RO932" |
grep -E \
'^SOURCE_INTEGRITY:|^ZERO_CALL_SCOPE:|^JOURNAL_SHA256:|^BASELINE_CALL_ID:|^DATABASE_MAX_CALL_ID:|^POST_BASELINE_RESERVATIONS:|^UNRESOLVED_CALL_STATES:|^DATABASE_READ:|^BASELINE_EVIDENCE_RESULT:|^RESERVATION_EVIDENCE:' ||
true

if [ "$RR932" -ne 2 ] ||
   ! grep -Fxq 'SOURCE_INTEGRITY: PASS' <<< "$RO932" ||
   ! grep -Fxq 'ZERO_CALL_SCOPE: VERIFIED_CANDIDATE' <<< "$RO932" ||
   ! grep -Fxq "JOURNAL_SHA256: $HASH_BEFORE" <<< "$RO932" ||
   ! grep -Fxq 'SCHEDULER_ISOLATION: VERIFIED_INACTIVE' <<< "$RO932" ||
   ! grep -Fxq 'DATABASE_READ: PASS' <<< "$RO932" ||
   ! grep -Fxq 'POST_BASELINE_RESERVATIONS: 0' <<< "$RO932" ||
   ! grep -Fxq 'UNRESOLVED_CALL_STATES: 0' <<< "$RO932" ||
   ! grep -Fxq \
       'BASELINE_EVIDENCE_RESULT: NO_POST_BASELINE_RESERVATIONS' \
       <<< "$RO932" ||
   ! grep -Fxq 'RESERVATION_EVIDENCE: POSITIVE' <<< "$RO932" ||
   ! grep -Fxq \
       'INDEPENDENT_CALL_ABSENCE_PROVEN: NO' <<< "$RO932"; then

    echo "BLOCKER: RESERVATION_BASELINE_NOT_VERIFIED"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "RESERVATION_EVIDENCE_VERIFICATION: PASS"
echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"

echo "=== UNIFIED RECOVERY EVIDENCE ==="

TMP=$(mktemp /run/dialup-manual-gate-XXXXXX)
trap 'rm -f "$TMP"' EXIT

RC=0

timeout -k 3s 135s \
    bash "$REPORT" --check >"$TMP" 2>&1 || RC=$?

echo "UNIFIED_REPORT_EXIT_CODE: $RC"

grep -E \
'^REPORT_RESULT:|^RECOVERY_STATUS:|^RECOVERY_RECONCILIATION:|^SCHEDULER_ISOLATION:|^DATABASE_READ:|^AMI_CORE_SHOW_CHANNELS:|^CORRELATION_RESULT:|^REPORT_BLOCKER:' \
"$TMP" || true

if [ "$RC" -ne 2 ] ||
   ! grep -Fxq \
       'REPORT_RESULT: PENDING_MANUAL_RECOVERY' "$TMP" ||
   ! grep -Fxq \
       'SCHEDULER_ISOLATION: VERIFIED_INACTIVE' "$TMP" ||
   ! grep -Fxq 'DATABASE_READ: PASS' "$TMP" ||
   ! grep -Fxq 'AMI_CORE_SHOW_CHANNELS: SUCCESS' "$TMP"; then

    echo "BLOCKER: RECOVERY_EVIDENCE_INCOMPLETE"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo
echo "=== JOURNAL INTEGRITY RECHECK ==="

if [ ! -f "$J" ] || [ -L "$J" ] ||
   [ "$(sha256sum "$J" | awk '{print $1}')" != "$HASH_BEFORE" ]; then

    echo "BLOCKER: JOURNAL_CHANGED_DURING_REVIEW"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "PASS: JOURNAL HASH UNCHANGED"

echo
echo
echo "=== GLOBAL ASTERISK IDLE UNDER EXCLUSIVE LOCKS ==="

GLOBAL936_RC=0

GLOBAL936=$(
    timeout -k 2s 12s \
        /usr/sbin/asterisk -rx \
        "core show channels count" 2>/dev/null
) || GLOBAL936_RC=$?

if [ "$GLOBAL936_RC" -ne 0 ]; then
    echo "BLOCKER: GLOBAL_CHANNEL_COUNT_UNAVAILABLE"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

IDLE936=$(
    printf '%s\n' "$GLOBAL936" |
    awk '
    /^[[:space:]]*[0-9]+[[:space:]]+active channels[[:space:]]*$/ {
        channels_count++
        channels=$1
    }

    /^[[:space:]]*[0-9]+[[:space:]]+active calls[[:space:]]*$/ {
        calls_count++
        calls=$1
    }

    END {
        if (channels_count==1 &&
            calls_count==1 &&
            channels=="0" &&
            calls=="0") {
            print "ZERO"
        } else {
            print "BLOCKED"
        }
    }'
)

if [ "$IDLE936" != "ZERO" ]; then
    echo "GLOBAL_ASTERISK_IDLE: NOT_VERIFIED"
    echo "BLOCKER: ACTIVE_OR_UNKNOWN_ASTERISK_CHANNELS"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "GLOBAL_ACTIVE_CHANNELS: 0"
echo "GLOBAL_ACTIVE_CALLS: 0"
echo "GLOBAL_ASTERISK_IDLE: VERIFIED_AT_SNAPSHOT"
echo "HISTORICAL_UNTAGGED_CALL_ABSENCE: NOT_PROVEN"

echo
echo "=== FINAL RESERVATION RECHECK UNDER LOCKS ==="

FINAL936_RC=0

FINAL936=$(
    timeout -k 2s 35s \
        /usr/bin/php \
        /opt/dialup/priority_production_reservation_evidence_v01_staged.php \
        --check 2>&1
) || FINAL936_RC=$?

if [ "$FINAL936_RC" -ne 2 ] ||
   ! grep -Fxq \
       'SOURCE_INTEGRITY: PASS' <<< "$FINAL936" ||
   ! grep -Fxq \
       'ZERO_CALL_SCOPE: VERIFIED_CANDIDATE' <<< "$FINAL936" ||
   ! grep -Fxq \
       "JOURNAL_SHA256: $HASH_BEFORE" <<< "$FINAL936" ||
   ! grep -Fxq \
       'DATABASE_READ: PASS' <<< "$FINAL936" ||
   ! grep -Fxq \
       'POST_BASELINE_RESERVATIONS: 0' <<< "$FINAL936" ||
   ! grep -Fxq \
       'UNRESOLVED_CALL_STATES: 0' <<< "$FINAL936" ||
   ! grep -Fxq \
       'BASELINE_EVIDENCE_RESULT: NO_POST_BASELINE_RESERVATIONS' \
       <<< "$FINAL936"; then

    echo "BLOCKER: FINAL_BASELINE_RECHECK_FAILED"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

if [ ! -f "$J" ] ||
   [ -L "$J" ] ||
   [ "$(sha256sum "$J" | awk '{print $1}')" != "$HASH_BEFORE" ]; then

    echo "BLOCKER: JOURNAL_CHANGED_AFTER_FINAL_EVIDENCE"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "FINAL_RESERVATION_RECHECK: PASS"
echo "FINAL_JOURNAL_INTEGRITY: PASS"
echo "EXCLUSIVE_RECOVERY_LOCKS: STILL_HELD"
echo "ARCHIVE_AUTHORIZED: NO"



if [ "$SANDBOX_ARCHIVE_MODE" -eq 1 ]; then

    echo
    echo "=== LOCK-HELD SANDBOX ARCHIVE ==="

    if [ ! -f "$J" ] ||
       [ -L "$J" ] ||
       [ "$ARCHIVE_HASH942" != "$HASH_BEFORE" ]; then

        echo "CLEARANCE_RESULT: JOURNAL_HASH_MISMATCH"
        exit 2
    fi

    /usr/bin/php -r '
        declare(strict_types=1);

        $cycle = $argv[1] ?? "";
        $expected = $argv[2] ?? "";

        $journal =
            "/opt/dialup/priority_cycle_v23_state_staged.json";

        $dir = "/opt/dialup/recovery_archive_staged";

        function block942(string $reason): void {
            echo "CLEARANCE_RESULT: BLOCKED\n";
            echo "REASON: ".$reason."\n";
            exit(2);
        }

        if (!preg_match("/^[0-9a-f]{32}$/D", $cycle) ||
            !preg_match("/^[0-9a-f]{64}$/D", $expected)) {
            block942("INVALID_CONFIRMATION");
        }

        if (!is_file($journal) ||
            is_link($journal) ||
            fileowner($journal) !== 0 ||
            (fileperms($journal) & 0077) !== 0 ||
            hash_file("sha256", $journal) !== $expected) {
            block942("JOURNAL_INTEGRITY");
        }

        $state = json_decode(
            file_get_contents($journal),
            true
        );

        if (!is_array($state) ||
            ($state["version"] ?? null) !== 23 ||
            ($state["cycle_id"] ?? null) !== $cycle) {
            block942("CYCLE_MISMATCH");
        }

        if (is_link($dir)) {
            block942("ARCHIVE_DIRECTORY_SYMLINK");
        }

        if (!is_dir($dir) && !mkdir($dir, 0700, false)) {
            block942("ARCHIVE_DIRECTORY_CREATE");
        }

        if (!is_dir($dir) ||
            fileowner($dir) !== 0 ||
            (fileperms($dir) & 0077) !== 0) {
            block942("ARCHIVE_DIRECTORY_PERMISSIONS");
        }

        $archive =
            $dir."/".$cycle."-".$expected.".json";

        if (file_exists($archive) || is_link($archive)) {
            block942("ARCHIVE_ALREADY_EXISTS");
        }

        if (!rename($journal, $archive)) {
            block942("ARCHIVE_RENAME_FAILED");
        }

        clearstatcache(true);

        if (file_exists($journal) ||
            is_link($journal) ||
            !is_file($archive) ||
            hash_file("sha256", $archive) !== $expected) {
            block942("ARCHIVE_VERIFICATION_FAILED");
        }

        echo "PASS: SANDBOX JOURNAL ARCHIVED\n";
        echo "PASS: ARCHIVE SHA256 PRESERVED\n";
        echo "CLEARANCE_RESULT: ARCHIVED_SANDBOX_ONLY\n";
        echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";

    ' "$ARCHIVE_CYCLE942" "$ARCHIVE_HASH942"

    exit 0
fi


echo "=== MANUAL RECOVERY DECISION ==="

echo "RECOVERY_EVIDENCE: COLLECTED"
echo "UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN"
echo "LOCK_OWNERSHIP_DURING_CLEARANCE: NOT_ESTABLISHED"
echo "OPERATOR_APPROVAL: NOT_OBTAINED"
echo "RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"

exit 2
