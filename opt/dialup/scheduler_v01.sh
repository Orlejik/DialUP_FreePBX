#!/bin/bash

LOCK=/var/run/dialup-scheduler.lock
LOG=/var/log/dialup-scheduler.log

exec 9>"$LOCK"

if ! flock -n 9; then
    echo "Another Dial Up Scheduler is already running"
    exit 1
fi

echo "$(date '+%F %T') Dial Up Scheduler started" >> "$LOG"

# DIALUP_GRACEFUL_STOP_V01
DIALUP_STOP_FILE=/run/dialup-scheduler.stop

dialup_check_stop() {
    if [ -f "$DIALUP_STOP_FILE" ]; then
        rm -f "$DIALUP_STOP_FILE"
        echo "$(date '+%F %T') Dial Up Scheduler gracefully stopped" >> "$LOG"
        exit 0
    fi
}

while true; do
    dialup_check_stop
    php /opt/dialup/engine_v04_work.php --cleanup-wrapup >> "$LOG" 2>&1
    dialup_check_stop
    /opt/dialup/dispatch_router_v01.sh --execute >> "$LOG" 2>&1
    dialup_check_stop
    sleep 10
done
