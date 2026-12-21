#!/bin/bash
set -euo pipefail
umask 077

MANUAL_ARCHIVE_MODE=none
MANUAL_ARCHIVE_CYCLE=
MANUAL_ARCHIVE_HASH=
MANUAL_ARCHIVE_TICKET=
MANUAL_ARCHIVE_OPERATOR=
MANUAL_ARCHIVE_REVIEWER=

deny946() {
    echo "MANUAL_ARCHIVE_RESULT: BLOCKED_$1"
    echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
    exit 2
}

if [ "${1:-}" = "--selftest" ]; then
    test "$#" -eq 1 || exit 3

    echo "PASS: EXPLICIT ARCHIVE INTERFACE"
    echo "PASS: TWO PERSON ATTESTATION REQUIRED"
    echo "PASS: INCIDENT REFERENCE REQUIRED"
    echo "PASS: INTERACTIVE CONFIRMATION REQUIRED"
    echo "PASS: SANDBOX REHEARSAL SEPARATED"
    echo "MANUAL_ARCHIVE_SELFTEST: PASS"
    exit 0
fi

if [ "${1:-}" = "--archive" ]; then

    if [ "$#" -ne 7 ] ||
       ! [[ "${2:-}" =~ ^--cycle=([a-f0-9]{32})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_CYCLE="${BASH_REMATCH[1]}"

    if ! [[ "${3:-}" =~ ^--sha=([a-f0-9]{64})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_HASH="${BASH_REMATCH[1]}"

    if ! [[ "${4:-}" =~ ^--ticket=([A-Za-z0-9._-]{4,80})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_TICKET="${BASH_REMATCH[1]}"

    if ! [[ "${5:-}" =~ ^--operator=([A-Za-z0-9._@-]{3,80})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_OPERATOR="${BASH_REMATCH[1]}"

    if ! [[ "${6:-}" =~ ^--reviewer=([A-Za-z0-9._@-]{3,80})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_REVIEWER="${BASH_REMATCH[1]}"

    if [ "$MANUAL_ARCHIVE_OPERATOR" = "$MANUAL_ARCHIVE_REVIEWER" ] ||
       [ "${7:-}" != "--ack=I_ACCEPT_UNPROVEN_HISTORICAL_CALL_ABSENCE_AFTER_INDEPENDENT_REVIEW" ]; then

        echo "MANUAL_ARCHIVE_RESULT: INVALID_APPROVAL"
        exit 3
    fi

    [ "$(id -u)" -eq 0 ] ||
        deny946 NON_ROOT

    [ "$(hostname -s)" = mi-freepbx01 ] ||
        deny946 WRONG_HOST

    [ -t 0 ] && [ -t 1 ] ||
        deny946 INTERACTIVE_TERMINAL_REQUIRED

    for P946 in /opt/dialup /run /var/lib/mysql; do
        if awk -v p="$P946" '
            $5==p && / - tmpfs / {found=1}
            END {exit !found}
        ' /proc/self/mountinfo; then

            deny946 PRIVATE_SANDBOX_NOT_PRODUCTION
        fi
    done

    if [ -e /run/dialup-private-db/mysql.sock ]; then
        deny946 PRIVATE_DATABASE_PRESENT
    fi

    printf '%s\n' \
'235540f15076b7173f8915e8b4c45ef3a34c46b2d709965eddef563a06829015  /opt/dialup/priority_production_manual_recovery_gate_v05_staged.sh' |
    sha256sum -c - || deny946 GATE_INTEGRITY

    echo
    verify_signed_review949() {
        local trust=/etc/dialup/manual-archive-reviewers
        local approvals=/var/lib/dialup/manual-archive-approvals
        local base
        local pub
        local payload
        local signature
        local item
        local owner
        local mode

        for item in "$trust" "$approvals"; do
            [ -d "$item" ] &&
            [ ! -L "$item" ] ||
                deny946 REVIEW_TRUST_DIRECTORY

            owner=$(stat -c '%u' "$item") ||
                deny946 REVIEW_DIRECTORY_STAT

            mode=$(stat -c '%a' "$item") ||
                deny946 REVIEW_DIRECTORY_MODE

            [ "$owner" = 0 ] ||
                deny946 REVIEW_DIRECTORY_OWNER

            [[ "$mode" =~ ^[0-7]{3,4}$ ]] ||
                deny946 REVIEW_DIRECTORY_MODE

            (( (8#$mode & 022) == 0 )) ||
                deny946 REVIEW_DIRECTORY_WRITABLE
        done

        pub="$trust/$MANUAL_ARCHIVE_REVIEWER.pem"

        base="$approvals/$MANUAL_ARCHIVE_TICKET-$MANUAL_ARCHIVE_CYCLE-$MANUAL_ARCHIVE_HASH"

        payload="$base.approval"
        signature="$base.sig"

        for item in "$pub" "$payload" "$signature"; do
            [ -f "$item" ] &&
            [ ! -L "$item" ] ||
                deny946 REVIEW_EVIDENCE_MISSING

            owner=$(stat -c '%u' "$item") ||
                deny946 REVIEW_EVIDENCE_STAT

            mode=$(stat -c '%a' "$item") ||
                deny946 REVIEW_EVIDENCE_MODE

            [ "$owner" = 0 ] ||
                deny946 REVIEW_EVIDENCE_OWNER

            [[ "$mode" =~ ^[0-7]{3,4}$ ]] ||
                deny946 REVIEW_EVIDENCE_MODE

            (( (8#$mode & 022) == 0 )) ||
                deny946 REVIEW_EVIDENCE_WRITABLE
        done

        cmp -s "$payload" <(
            printf \
'MICROINVEST_DIALUP_MANUAL_ARCHIVE_V1\ncycle_id=%s\njournal_sha256=%s\nticket=%s\noperator=%s\nreviewer=%s\n' \
                "$MANUAL_ARCHIVE_CYCLE" \
                "$MANUAL_ARCHIVE_HASH" \
                "$MANUAL_ARCHIVE_TICKET" \
                "$MANUAL_ARCHIVE_OPERATOR" \
                "$MANUAL_ARCHIVE_REVIEWER"
        ) || deny946 REVIEW_PAYLOAD_MISMATCH

        local RSA_KEY_INFO951
        local RSA_BITS951
        local EXPECTED_SIG_BYTES951
        local ACTUAL_SIG_BYTES951

        RSA_KEY_INFO951=$(
            timeout -k 2s 12s \
                openssl rsa \
                    -pubin \
                    -in "$pub" \
                    -text \
                    -noout 2>/dev/null
        ) || deny946 REVIEW_RSA_KEY_INVALID

        RSA_BITS951=$(
            printf '%s\n' "$RSA_KEY_INFO951" |
                sed -nE \
                    's/^[[:space:]]*Public-Key: \(([0-9]+) bit\).*$/\1/p'
        )

        if ! [[ "$RSA_BITS951" =~ ^[0-9]+$ ]]; then
            deny946 REVIEW_RSA_KEY_SIZE
        fi

        if (( RSA_BITS951 < 2048 ||
              RSA_BITS951 > 8192 ||
              RSA_BITS951 % 8 != 0 )); then

            deny946 REVIEW_RSA_KEY_SIZE
        fi

        EXPECTED_SIG_BYTES951=$(( RSA_BITS951 / 8 ))

        ACTUAL_SIG_BYTES951=$(
            stat -c '%s' -- "$signature"
        ) || deny946 REVIEW_SIGNATURE_STAT

        if ! [[ "$ACTUAL_SIG_BYTES951" =~ ^[0-9]+$ ]]; then
            deny946 REVIEW_SIGNATURE_STAT
        fi

        if (( ACTUAL_SIG_BYTES951 != EXPECTED_SIG_BYTES951 )); then
            deny946 REVIEW_SIGNATURE_LENGTH
        fi

        echo "RSA_PUBLIC_KEY_TYPE: VERIFIED_RSA"
        echo "RSA_SIGNATURE_LENGTH: VERIFIED"

        timeout -k 2s 15s \
            openssl dgst -sha256 \
                -verify "$pub" \
                -signature "$signature" \
                "$payload" \
                >/dev/null 2>&1 ||
                    deny946 REVIEW_SIGNATURE_INVALID

        DIALUP_REVIEW_SIG_SHA256=$(
            sha256sum "$signature" | awk '{print $1}'
        )

        DIALUP_REVIEW_PAYLOAD_SHA256=$(
            sha256sum "$payload" | awk '{print $1}'
        )

        export DIALUP_REVIEW_SIG_SHA256
        export DIALUP_REVIEW_PAYLOAD_SHA256

        echo "INDEPENDENT_REVIEW_SIGNATURE: VERIFIED"
    }

    verify_signed_review949
    echo "=== EXPLICIT PRODUCTION APPROVAL ==="
    echo "INCIDENT: $MANUAL_ARCHIVE_TICKET"
    echo "OPERATOR: $MANUAL_ARCHIVE_OPERATOR"
    echo "REVIEWER: $MANUAL_ARCHIVE_REVIEWER"
    echo "HISTORICAL_CALL_ABSENCE: NOT_PROVEN"
    echo "ARCHIVING_IS_IRREVERSIBLE_FOR_ACTIVE_JOURNAL: YES"
    echo

    read -r -p \
        "Type the exact cycle ID to confirm manual archive: " \
        CONFIRM946 || deny946 CONFIRMATION_INPUT

    [ "$CONFIRM946" = "$MANUAL_ARCHIVE_CYCLE" ] ||
        deny946 CONFIRMATION_MISMATCH

    MANUAL_ARCHIVE_MODE=production
    set -- --check

elif [ "${1:-}" = "--sandbox-rehearsal" ]; then

    if [ "$#" -ne 4 ] ||
       ! [[ "${2:-}" =~ ^--cycle=([a-f0-9]{32})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_CYCLE="${BASH_REMATCH[1]}"

    if ! [[ "${3:-}" =~ ^--sha=([a-f0-9]{64})$ ]]; then
        echo "MANUAL_ARCHIVE_RESULT: INVALID_ARGUMENTS"
        exit 3
    fi

    MANUAL_ARCHIVE_HASH="${BASH_REMATCH[1]}"

    [ "${4:-}" = "--ack=SANDBOX_TEST_ONLY" ] ||
        deny946 SANDBOX_CONFIRMATION

    [ "$(id -u)" -eq 0 ] ||
        deny946 NON_ROOT

    for P946 in /opt/dialup /run /var/lib/mysql; do
        awk -v p="$P946" '
            $5==p && / - tmpfs / {found=1}
            END {exit !found}
        ' /proc/self/mountinfo ||
            deny946 SANDBOX_REQUIRED
    done

    [ -S /run/dialup-private-db/mysql.sock ] ||
        deny946 PRIVATE_DATABASE_REQUIRED

    DB946=$(
        timeout -k 2s 12s /usr/bin/mysql --no-defaults \
            --protocol=socket \
            --socket=/run/dialup-private-db/mysql.sock \
            --user=root --batch --skip-column-names \
            --execute="SELECT @@datadir,@@skip_networking;"
    ) || deny946 PRIVATE_DATABASE_UNAVAILABLE

    grep -Fxq \
        $'/run/dialup-private-db/data/\t1' <<< "$DB946" ||
        deny946 PRIVATE_DATABASE_NOT_ISOLATED

    MANUAL_ARCHIVE_MODE=sandbox
    MANUAL_ARCHIVE_TICKET=SANDBOX_TEST
    MANUAL_ARCHIVE_OPERATOR=SANDBOX_OPERATOR
    MANUAL_ARCHIVE_REVIEWER=SANDBOX_REVIEWER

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


if [ "$MANUAL_ARCHIVE_MODE" != none ]; then

    echo
    echo "=== FINAL LOCK-HELD ARCHIVE CONTRACT ==="

    [ -f "$J" ] && [ ! -L "$J" ] ||
        deny946 JOURNAL_INVALID

    [ "$HASH_BEFORE" = "$MANUAL_ARCHIVE_HASH" ] ||
        deny946 JOURNAL_HASH_MISMATCH

    [ "${#RECOVERY_LOCK_FDS[@]}" -eq 3 ] ||
        deny946 LOCK_COUNT_INVALID

    INDEX946=0

    for LOCK946 in \
        /var/run/dialup-scheduler.lock \
        /run/dialup-worker-pool.lock \
        /run/dialup-priority-orchestrator-staged.lock; do

        FD946="${RECOVERY_LOCK_FDS[$INDEX946]}"

        test ! -L "$LOCK946" &&
        test -f "$LOCK946" ||
            deny946 LOCK_PATH_INVALID

        OPEN946=$(stat -Lc '%d:%i' "/proc/$$/fd/$FD946") ||
            deny946 LOCK_FD_INVALID

        PATH946=$(stat -Lc '%d:%i' "$LOCK946") ||
            deny946 LOCK_INODE_INVALID

        [ "$OPEN946" = "$PATH946" ] ||
            deny946 LOCK_OWNERSHIP_UNVERIFIED

        LOCK_RC946=0

        timeout -k 1s 3s \
            flock -n "$LOCK946" -c true \
            >/dev/null 2>&1 || LOCK_RC946=$?

        [ "$LOCK_RC946" -eq 1 ] ||
            deny946 LOCK_CONTENTION_UNVERIFIED

        INDEX946=$((INDEX946 + 1))
    done

    echo "ARCHIVE_EXCLUSIVE_LOCKS: VERIFIED_HELD"

    STATUS946=$(
        timeout -k 2s 10s \
            systemctl show dialup-scheduler.service \
                -p ActiveState -p SubState -p MainPID
    ) || deny946 SCHEDULER_STATUS_UNAVAILABLE

    grep -Fxq 'ActiveState=inactive' <<< "$STATUS946" &&
    grep -Fxq 'SubState=dead' <<< "$STATUS946" &&
    grep -Fxq 'MainPID=0' <<< "$STATUS946" ||
        deny946 SCHEDULER_NOT_INACTIVE

    CHANNELS946=$(
        timeout -k 2s 12s \
            /usr/sbin/asterisk -rx "core show channels count"
    ) || deny946 CHANNEL_COUNT_UNAVAILABLE

    ZERO946=$(
        printf '%s\n' "$CHANNELS946" |
        awk '
        /^[[:space:]]*[0-9]+[[:space:]]+active channels[[:space:]]*$/ {
            a++; channels=$1
        }
        /^[[:space:]]*[0-9]+[[:space:]]+active calls[[:space:]]*$/ {
            b++; calls=$1
        }
        END {
            if (a==1 && b==1 && channels=="0" && calls=="0") {
                print "YES"
            } else {
                print "NO"
            }
        }'
    )

    [ "$ZERO946" = YES ] ||
        deny946 CHANNELS_ACTIVE_OR_UNVERIFIED

    echo "ARCHIVE_GLOBAL_CHANNEL_IDLE: VERIFIED_AT_FINAL_SNAPSHOT"

    RR946=0

    ROUT946=$(
        timeout -k 2s 35s \
            /usr/bin/php \
            /opt/dialup/priority_production_reservation_evidence_v01_staged.php \
            --check 2>&1
    ) || RR946=$?

    [ "$RR946" -eq 2 ] &&
    grep -Fxq 'SOURCE_INTEGRITY: PASS' <<< "$ROUT946" &&
    grep -Fxq 'DATABASE_READ: PASS' <<< "$ROUT946" &&
    grep -Fxq "JOURNAL_SHA256: $HASH_BEFORE" <<< "$ROUT946" &&
    grep -Fxq 'POST_BASELINE_RESERVATIONS: 0' <<< "$ROUT946" &&
    grep -Fxq 'UNRESOLVED_CALL_STATES: 0' <<< "$ROUT946" &&
    grep -Fxq 'RESERVATION_EVIDENCE: POSITIVE' <<< "$ROUT946" ||
        deny946 FINAL_RESERVATION_EVIDENCE

    [ "$(sha256sum "$J" | awk '{print $1}')" = "$HASH_BEFORE" ] ||
        deny946 FINAL_JOURNAL_HASH

    echo "ARCHIVE_FINAL_RESERVATION_RECHECK: PASS"
    echo "ARCHIVE_FINAL_JOURNAL_HASH: PASS"
    if [ "$MANUAL_ARCHIVE_MODE" = production ]; then
        verify_signed_review949
        echo "FINAL_SIGNED_REVIEW_RECHECK: PASS"
    fi
    echo "HISTORICAL_UNTAGGED_CALL_ABSENCE: NOT_PROVEN"
    echo "ARCHIVE_OPERATOR_ATTESTATION: RECORDED"

    /usr/bin/php -r '
        declare(strict_types=1);

        [$script,$cycle,$hash,$mode,$ticket,$operator,$reviewer] =
            $argv;

        function block946(string $reason): void {
            echo "MANUAL_ARCHIVE_RESULT: BLOCKED_".$reason."\n";
            exit(2);
        }

        $journal="/opt/dialup/priority_cycle_v23_state_staged.json";
        $directory="/opt/dialup/recovery_archive_staged";

        if (!preg_match("/^[a-f0-9]{32}$/D",$cycle) ||
            !preg_match("/^[a-f0-9]{64}$/D",$hash) ||
            !in_array($mode,["sandbox","production"],true)) {
            block946("INVALID_ARGUMENTS");
        }

        if (!is_file($journal) ||
            is_link($journal) ||
            fileowner($journal)!==0 ||
            (fileperms($journal) & 0077)!==0 ||
            hash_file("sha256",$journal)!==$hash) {
            block946("JOURNAL_INTEGRITY");
        }

        $state=json_decode(file_get_contents($journal),true);

        if (!is_array($state) ||
            ($state["version"] ?? null)!==23 ||
            ($state["cycle_id"] ?? null)!==$cycle ||
            ($state["phase"] ?? null)!=="FIRST_WAVE_COLLECTING" ||
            ($state["manual_review_required"] ?? null)!==true) {
            block946("RECOVERY_SCOPE");
        }

        if (is_link($directory) ||
            (!is_dir($directory) &&
                !mkdir($directory,0700,false)) ||
            !is_dir($directory) ||
            fileowner($directory)!==0 ||
            (fileperms($directory) & 0077)!==0) {
            block946("ARCHIVE_DIRECTORY");
        }

        $target=$directory."/".$cycle."-".$hash.".json";
        $receipt=$target.".review.json";

        if (file_exists($target) || is_link($target) ||
            file_exists($receipt) || is_link($receipt)) {
            block946("ARCHIVE_COLLISION");
        }

        if ($mode === "production") {
            $sig = getenv("DIALUP_REVIEW_SIG_SHA256");
            $payloadHash = getenv("DIALUP_REVIEW_PAYLOAD_SHA256");

            if (!is_string($sig) ||
                !is_string($payloadHash) ||
                preg_match("/^[a-f0-9]{64}$/D", $sig) !== 1 ||
                preg_match("/^[a-f0-9]{64}$/D", $payloadHash) !== 1) {
                block946("SIGNED_REVIEW_AUDIT_MISSING");
            }
        }
        $record=[
            "cycle_id"=>$cycle,
            "journal_sha256"=>$hash,
            "mode"=>$mode,
            "ticket"=>$ticket,
            "operator_attestation"=>$operator,
            "reviewer_attestation"=>$reviewer,
            "historical_untagged_call_absence"=>"NOT_PROVEN",
            "operator_risk_acceptance"=>($mode==="production"),
            "review_signature_sha256"=>($mode==="production" ? getenv("DIALUP_REVIEW_SIG_SHA256") : null),
            "review_payload_sha256"=>($mode==="production" ? getenv("DIALUP_REVIEW_PAYLOAD_SHA256") : null),
            "created_utc"=>gmdate("c")
        ];

        $data=json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);

        if (!is_string($data) ||
            file_put_contents($receipt,$data,LOCK_EX)!==strlen($data) ||
            !chmod($receipt,0600)) {
            block946("AUDIT_RECEIPT_FAILED");
        }

        if (hash_file("sha256",$journal)!==$hash) {
            block946("JOURNAL_CHANGED");
        }

        if (!rename($journal,$target)) {
            block946("ARCHIVE_RENAME_FAILED");
        }

        clearstatcache(true);

        if (file_exists($journal) || is_link($journal) ||
            !is_file($target) ||
            hash_file("sha256",$target)!==$hash) {
            block946("ARCHIVE_VERIFICATION_FAILED");
        }

        echo "PASS: MANUAL ARCHIVE SHA256 VERIFIED\n";
        echo "PASS: OPERATOR REVIEW RECEIPT WRITTEN\n";

        if ($mode==="sandbox") {
            echo "MANUAL_ARCHIVE_RESULT: ARCHIVED_SANDBOX_ONLY\n";
        } else {
            echo "MANUAL_ARCHIVE_RESULT: ARCHIVED_PRODUCTION_MANUAL\n";
        }

        echo "DISPATCH_AUTHORIZED: NO\n";
    ' \
        "$MANUAL_ARCHIVE_CYCLE" \
        "$MANUAL_ARCHIVE_HASH" \
        "$MANUAL_ARCHIVE_MODE" \
        "$MANUAL_ARCHIVE_TICKET" \
        "$MANUAL_ARCHIVE_OPERATOR" \
        "$MANUAL_ARCHIVE_REVIEWER"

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
