#!/bin/bash
# Dial Up Recovery Runner V01
# READ ONLY. No automatic release.

set -u
umask 027

LOCK=/run/dialup-recovery.lock
LOG=/var/log/dialup-recovery.log
RECOVERY=/opt/dialup/stale_call_recovery_v02.php

if [ ! -f "$RECOVERY" ]; then
    echo "ERROR: Recovery detector missing"
    exit 1
fi

exec 9>"$LOCK" || exit 1

if ! flock -n 9; then
    echo "Another Dial Up Recovery is already running"
    exit 0
fi

echo "$(date '+%F %T') RECOVERY CYCLE START" >> "$LOG"

/usr/bin/timeout -k 2s 12s \
    /usr/bin/php "$RECOVERY" --dry-run >> "$LOG" 2>&1

RESULT=$?

# DIALUP_RECOVERY_EXECUTOR_INTEGRATION_V02
# Automatic release is disabled unless the explicit gate is valid.
if [ "$RESULT" -eq 0 ]; then
    MODE=--dry-run

    if [ -f /etc/dialup/enable-stale-recovery ]; then
        MODE=--execute
    fi

    echo "$(date '+%F %T') RECOVERY EXECUTOR $MODE START" >> "$LOG"

    /usr/bin/timeout -k 2s 12s \
        /usr/bin/php /opt/dialup/stale_call_executor_v03.php "$MODE" >> "$LOG" 2>&1

    RESULT=$?
fi

if [ "$RESULT" -eq 0 ]; then
    echo "$(date '+%F %T') RECOVERY CYCLE OK" >> "$LOG"
elif [ "$RESULT" -eq 124 ] || [ "$RESULT" -eq 137 ]; then
    echo "$(date '+%F %T') RECOVERY TIMEOUT: $RESULT" >> "$LOG"
else
    echo "$(date '+%F %T') RECOVERY ERROR: $RESULT" >> "$LOG"
fi

# POST_ORIGINATE_V05_GATED_1366
# Uses the existing Recovery Runner flock.
# Execution requires independent PHP gate validation.
if [ "$RESULT" -eq 0 ]; then
    POST_MODE=--dry-run

    if [ -e /etc/dialup/enable-post-originate-recovery ] ||
       [ -L /etc/dialup/enable-post-originate-recovery ]; then
        POST_MODE=--execute
    fi

    echo "$(date '+%F %T') POST-ORIGINATE V05 $POST_MODE START" >> "$LOG"

    /usr/bin/timeout -k 2s 15s \
        /usr/bin/php \
        /opt/dialup/recovery_v05_1366/post_originate_executor_v05.php \
        "$POST_MODE" >> "$LOG" 2>&1

    POST_RESULT=$?

    if [ "$POST_RESULT" -eq 0 ]; then
        echo "$(date '+%F %T') POST-ORIGINATE V05 OK" >> "$LOG"
    else
        echo "$(date '+%F %T') POST-ORIGINATE V05 ERROR: $POST_RESULT" >> "$LOG"
        RESULT=$POST_RESULT
    fi
fi
# Publish a small status snapshot for FreePBX.
STATUS=error

if [ "$RESULT" -eq 0 ]; then
    STATUS=ok
elif [ "$RESULT" -eq 124 ] || [ "$RESULT" -eq 137 ]; then
    STATUS=timeout
fi

/usr/bin/php /opt/dialup/recovery_status_publish_v01.php "$STATUS" >> "$LOG" 2>&1
PUBLISH_RESULT=$?

if [ "$PUBLISH_RESULT" -ne 0 ]; then
    echo "$(date '+%F %T') STATUS PUBLISH ERROR: $PUBLISH_RESULT" >> "$LOG"
    if [ "$RESULT" -eq 0 ]; then
        RESULT=1
    fi
fi

exit "$RESULT"
