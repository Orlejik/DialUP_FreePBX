#!/bin/bash
set -euo pipefail
umask 077

if [ "$#" -ne 1 ]; then
    echo "EVIDENCE_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

if [ "$1" != "--check" ] && [ "$1" != "--selftest" ]; then
    echo "EVIDENCE_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

classify() {
    awk -F '!' '
    /^[[:space:]]*$/ { next }

    {
        if (NF < 13 || $1 !~ /^[A-Za-z0-9_-]+\//) {
            malformed++
            next
        }

        total++
        exact=0
        suspect=0
        context=0

        for (i=1; i<=NF; i++) {
            value=tolower($i)

            if (value ~ /^dialup-[0-9]+-[ab]$/) {
                exact=1
            }

            if (index(value,"dialup-") > 0 ||
                index(value,"from-promo-agent") > 0) {
                suspect=1
            }
        }

        if (tolower($2) == "from-promo-agent") {
            context=1
        }

        if (exact) tagged++
        if (suspect) suspicious++
        if (context) contexts++
    }

    END {
        print "CHANNEL_RECORDS=" total+0
        print "EXACT_DIALUP_ID_CHANNELS=" tagged+0
        print "SUSPICIOUS_DIALUP_CHANNELS=" suspicious+0
        print "PROMO_CONTEXT_CHANNELS=" contexts+0
        print "MALFORMED_RECORDS=" malformed+0
    }' "$1"
}

RAW=$(mktemp /run/dialup-channels-XXXXXX)
ERR=$(mktemp /run/dialup-channels-error-XXXXXX)

cleanup() {
    rm -f "$RAW" "$ERR"
}
trap cleanup EXIT

if [ "$1" = "--selftest" ]; then
    cat > "$RAW" <<'FIXTURE890'
SIP/100-00000001!macro-dialout-trunk!s!1!Up!Dial!test!100!5!account!peer!3!SIP/101!169000001.1!169000001.1
Local/555@from-internal-00000002;1!from-promo-agent!s!1!Up!Dial!test!555!5!account!peer!3!SIP/102!dialup-77-a!dialup-77-b
FIXTURE890

    RESULT=$(classify "$RAW")
    printf '%s\n' "$RESULT"

    for expected in \
        'CHANNEL_RECORDS=2' \
        'EXACT_DIALUP_ID_CHANNELS=1' \
        'SUSPICIOUS_DIALUP_CHANNELS=1' \
        'PROMO_CONTEXT_CHANNELS=1' \
        'MALFORMED_RECORDS=0'; do

        if ! grep -Fxq "$expected" <<< "$RESULT"; then
            echo "SELFTEST_RESULT: FAIL"
            exit 1
        fi
    done

    echo "SELFTEST_RESULT: PASS"
    exit 0
fi

echo "=== LIVE CHANNEL EVIDENCE V01 ==="
echo "MODE: READ_ONLY"
echo "AMI_ORIGINATE: DISABLED"
echo "CHANNEL_HANGUP: DISABLED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"

echo
echo "=== ASTERISK GLOBAL COUNTER ==="

COUNT_RC=0
COUNT_OUTPUT=$(
    timeout -k 2s 10s \
        /usr/sbin/asterisk -rx \
        "core show channels count" 2>"$ERR"
) || COUNT_RC=$?

if [ "$COUNT_RC" -ne 0 ]; then
    echo "EVIDENCE_RESULT: ASTERISK_COUNTER_UNAVAILABLE"
    echo "CLEARANCE_EVIDENCE: INSUFFICIENT"
    exit 2
fi

GLOBAL_COUNT=$(
    printf '%s\n' "$COUNT_OUTPUT" |
    awk '$1 ~ /^[0-9]+$/ && $2 == "active" &&
         $3 ~ /^channels?$/ { print $1; exit }'
)

if [[ ! "$GLOBAL_COUNT" =~ ^[0-9]+$ ]]; then
    echo "EVIDENCE_RESULT: INVALID_GLOBAL_COUNTER"
    echo "CLEARANCE_EVIDENCE: INSUFFICIENT"
    exit 2
fi

echo "GLOBAL_ACTIVE_CHANNELS=$GLOBAL_COUNT"

echo
echo "=== ASTERISK CHANNEL SNAPSHOT ==="

SNAPSHOT_RC=0

timeout -k 2s 12s \
    /usr/sbin/asterisk -rx \
    "core show channels concise" \
    >"$RAW" 2>"$ERR" || SNAPSHOT_RC=$?

if [ "$SNAPSHOT_RC" -ne 0 ]; then
    echo "EVIDENCE_RESULT: SNAPSHOT_UNAVAILABLE"
    echo "CLEARANCE_EVIDENCE: INSUFFICIENT"
    exit 2
fi

RESULT=$(classify "$RAW")
printf '%s\n' "$RESULT"

get_metric() {
    printf '%s\n' "$RESULT" |
        awk -F '=' -v key="$1" '$1 == key {print $2}'
}

RECORDS=$(get_metric CHANNEL_RECORDS)
TAGGED=$(get_metric EXACT_DIALUP_ID_CHANNELS)
SUSPICIOUS=$(get_metric SUSPICIOUS_DIALUP_CHANNELS)
MALFORMED=$(get_metric MALFORMED_RECORDS)

echo
echo "=== EVIDENCE DECISION ==="

if [ "$MALFORMED" -ne 0 ]; then
    echo "EVIDENCE_RESULT: UNVERIFIED_RECORD_FORMAT"
elif [ "$GLOBAL_COUNT" -gt 0 ] && [ "$RECORDS" -eq 0 ]; then
    echo "EVIDENCE_RESULT: INCOMPLETE_SNAPSHOT"
elif [ "$TAGGED" -gt 0 ] || [ "$SUSPICIOUS" -gt 0 ]; then
    echo "EVIDENCE_RESULT: DIALUP_CHANNELS_DETECTED"
else
    echo "EVIDENCE_RESULT: NO_DIALUP_MARKERS_OBSERVED"
fi

echo "SNAPSHOT_IS_NOT_ATOMIC: YES"
echo "LEGACY_OR_UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN"
echo "CLEARANCE_EVIDENCE: INSUFFICIENT"
echo "INDEPENDENT_CORRELATION: STILL_REQUIRED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "DISPATCH_AUTHORIZED: NO"

exit 2
