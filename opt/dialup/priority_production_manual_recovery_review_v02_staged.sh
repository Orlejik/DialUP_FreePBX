#!/usr/bin/env bash
set -euo pipefail

G=/opt/dialup/priority_production_manual_recovery_gate_v05_staged.sh
J=/opt/dialup/priority_cycle_v23_state_staged.json

receipt_valid934() {
    local DATA="$1"
    local LINE

    for LINE in \
        'EXCLUSIVE_RECOVERY_LOCKS: HELD_DURING_EVIDENCE' \
        'ZERO_CALL_SCOPE_VERIFICATION: PASS' \
        'RESERVATION_EVIDENCE_VERIFICATION: PASS' \
        'AMI_CORE_SHOW_CHANNELS: SUCCESS' \
        'GLOBAL_ACTIVE_CHANNELS: 0' \
        'GLOBAL_ACTIVE_CALLS: 0' \
        'GLOBAL_ASTERISK_IDLE: VERIFIED_AT_SNAPSHOT' \
        'FINAL_RESERVATION_RECHECK: PASS' \
        'FINAL_JOURNAL_INTEGRITY: PASS' \
        'EXCLUSIVE_RECOVERY_LOCKS: STILL_HELD' \
        'RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED' \
        'PRODUCTION_CLEARANCE_AUTHORIZED: NO' \
        'UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN' \
        'LOCK_OWNERSHIP_DURING_CLEARANCE: NOT_ESTABLISHED' \
        'OPERATOR_APPROVAL: NOT_OBTAINED'; do

        grep -Fxq "$LINE" <<< "$DATA" || return 1
    done

    return 0
}

if [ "$#" -ne 1 ]; then
    echo "REVIEW_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

case "$1" in
    --selftest)
        SAMPLE934=$(cat <<'SAMPLE'
EXCLUSIVE_RECOVERY_LOCKS: HELD_DURING_EVIDENCE
ZERO_CALL_SCOPE_VERIFICATION: PASS
RESERVATION_EVIDENCE_VERIFICATION: PASS
AMI_CORE_SHOW_CHANNELS: SUCCESS
GLOBAL_ACTIVE_CHANNELS: 0
GLOBAL_ACTIVE_CALLS: 0
GLOBAL_ASTERISK_IDLE: VERIFIED_AT_SNAPSHOT
FINAL_RESERVATION_RECHECK: PASS
FINAL_JOURNAL_INTEGRITY: PASS
EXCLUSIVE_RECOVERY_LOCKS: STILL_HELD
RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED
PRODUCTION_CLEARANCE_AUTHORIZED: NO
UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN
LOCK_OWNERSHIP_DURING_CLEARANCE: NOT_ESTABLISHED
OPERATOR_APPROVAL: NOT_OBTAINED
SAMPLE
)

        receipt_valid934 "$SAMPLE934"

        if receipt_valid934 "${SAMPLE934/AMI_CORE_SHOW_CHANNELS: SUCCESS/AMI_CORE_SHOW_CHANNELS: UNAVAILABLE}"; then
            echo "FAIL: MISSING_AMI_EVIDENCE_ACCEPTED"
            exit 1
        fi

        if receipt_valid934 "${SAMPLE934/RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED/RECOVERY_GATE_RESULT: BLOCKED}"; then
            echo "FAIL: BLOCKED_GATE_ACCEPTED"
            exit 1
        fi

        if receipt_valid934 "${SAMPLE934/PRODUCTION_CLEARANCE_AUTHORIZED: NO/PRODUCTION_CLEARANCE_AUTHORIZED: YES}"; then
            echo "FAIL: UNEXPECTED_CLEARANCE_ACCEPTED"
            exit 1
        fi

        echo "PASS: VALID MANUAL REVIEW RECEIPT"
        echo "PASS: MISSING AMI EVIDENCE REJECTED"
        echo "PASS: BLOCKED RECOVERY GATE REJECTED"
        echo "PASS: UNEXPECTED CLEARANCE REJECTED"
        if receipt_valid934 "${SAMPLE934/GLOBAL_ACTIVE_CHANNELS: 0/GLOBAL_ACTIVE_CHANNELS: 1}"; then
            echo "FAIL: ACTIVE_CHANNEL_ACCEPTED"
            exit 1
        fi

        if receipt_valid934 "${SAMPLE934/FINAL_RESERVATION_RECHECK: PASS/FINAL_RESERVATION_RECHECK: FAILED}"; then
            echo "FAIL: RESERVATION_RECHECK_FAILURE_ACCEPTED"
            exit 1
        fi

        if receipt_valid934 "${SAMPLE934/FINAL_JOURNAL_INTEGRITY: PASS/FINAL_JOURNAL_INTEGRITY: FAILED}"; then
            echo "FAIL: JOURNAL_INTEGRITY_FAILURE_ACCEPTED"
            exit 1
        fi

        if receipt_valid934 "${SAMPLE934/EXCLUSIVE_RECOVERY_LOCKS: STILL_HELD/EXCLUSIVE_RECOVERY_LOCKS: RELEASED}"; then
            echo "FAIL: RELEASED_LOCK_ACCEPTED"
            exit 1
        fi

        echo "PASS: ACTIVE CHANNEL REJECTED"
        echo "PASS: FAILED RESERVATION RECHECK REJECTED"
        echo "PASS: FAILED JOURNAL INTEGRITY REJECTED"
        echo "PASS: RELEASED LOCK REJECTED"
        echo "MANUAL_REVIEW_V02_SELFTEST: PASS"
        echo "MANUAL_REVIEW_SELFTEST: PASS"
        exit 0
        ;;

    --check)
        ;;

    *)
        echo "REVIEW_RESULT: INVALID_ARGUMENTS"
        exit 3
        ;;
esac

echo "=== MANUAL RECOVERY REVIEW V02 ==="
echo "MODE: READ_ONLY"
echo "JOURNAL_ARCHIVING: DISABLED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "DISPATCH_AUTHORIZED: NO"

if [ "$(id -u)" -ne 0 ]; then
    echo "REVIEW_RESULT: BLOCKED_NON_ROOT"
    exit 2
fi

if ! printf '%s\n' \
'235540f15076b7173f8915e8b4c45ef3a34c46b2d709965eddef563a06829015  /opt/dialup/priority_production_manual_recovery_gate_v05_staged.sh' |
sha256sum -c -; then
    echo "REVIEW_RESULT: BLOCKED_GATE_INTEGRITY"
    exit 2
fi

if [ -L "$J" ]; then
    echo "REVIEW_RESULT: BLOCKED_JOURNAL_SYMLINK"
    exit 2
fi

if [ ! -e "$J" ]; then
    echo "JOURNAL_STATUS: ABSENT"
    echo "REVIEW_RESULT: NOT_APPLICABLE"
    exit 2
fi

if [ ! -f "$J" ]; then
    echo "REVIEW_RESULT: BLOCKED_UNSAFE_JOURNAL"
    exit 2
fi

HASH_BEFORE934=$(sha256sum "$J" | awk '{print $1}')

CYCLE934=$(
    timeout -k 2s 8s /usr/bin/php -r '
    $p="/opt/dialup/priority_cycle_v23_state_staged.json";
    $s=@file_get_contents($p);
    $j=is_string($s) ? json_decode($s,true) : null;
    $id=is_array($j) ? ($j["cycle_id"] ?? null) : null;

    if (!is_string($id) ||
        preg_match("/^[0-9a-f]{32}$/D",$id)!==1 ||
        ($j["version"] ?? null)!==23) {
        exit(2);
    }

    echo $id;
    '
) || {
    echo "REVIEW_RESULT: BLOCKED_CYCLE_METADATA"
    exit 2
}

echo "CYCLE_ID: $CYCLE934"
echo "JOURNAL_SHA256: $HASH_BEFORE934"

echo
echo "=== VERIFIED GATE V04 EXECUTION ==="

RC934=0

OUT934=$(
    timeout -k 3s 185s bash "$G" --check 2>&1
) || RC934=$?

echo "GATE_EXIT_CODE: $RC934"

printf '%s\n' "$OUT934" |
grep -E \
'^EXCLUSIVE_RECOVERY_LOCKS:|^ZERO_CALL_SCOPE_VERIFICATION:|^RESERVATION_EVIDENCE_VERIFICATION:|^AMI_CORE_SHOW_CHANNELS:|^RECOVERY_GATE_RESULT:|^BLOCKER:|^REPORT_BLOCKER:|^UNTAGGED_CALLS_EXCLUDED:|^LOCK_OWNERSHIP_DURING_CLEARANCE:|^OPERATOR_APPROVAL:' ||
true

if [ ! -f "$J" ] ||
   [ -L "$J" ] ||
   [ "$(sha256sum "$J" | awk '{print $1}')" != "$HASH_BEFORE934" ]; then

    echo "REVIEW_RESULT: BLOCKED_JOURNAL_CHANGED"
    exit 2
fi

if [ "$RC934" -ne 2 ] ||
   ! receipt_valid934 "$OUT934"; then

    echo "REVIEW_RESULT: BLOCKED_EVIDENCE_INCOMPLETE"
    echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
    exit 2
fi

echo
echo "=== MANUAL OPERATOR HANDOFF ==="
echo "GATE_V04_EVIDENCE: VERIFIED"
echo "JOURNAL_INTEGRITY: PRESERVED"
echo "REVIEW_RESULT: READY_FOR_MANUAL_ASSESSMENT"
echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO"
echo "OPERATOR_APPROVAL: NOT_OBTAINED"
echo "ARCHIVE_AUTHORIZED: NO"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "NEXT_ACTION: INDEPENDENT_OPERATOR_REVIEW_REQUIRED"

exit 2
