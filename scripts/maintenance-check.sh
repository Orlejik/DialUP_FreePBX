#!/bin/bash
set -euo pipefail
for u in dialup-scheduler.service dialup-listener.service dialup-live-channels.timer dialup-live-channels.service; do
    state=$(systemctl show -p ActiveState "$u" | cut -d= -f2)
    case "$state" in inactive|failed) ;; *) echo "BLOCKED: $u state=$state"; exit 1;; esac
done
for f in /etc/cron.d/dialup-importer-v03 /etc/cron.d/dialup-recovery-monitor /etc/cron.d/dialup-recovery-v03; do
    [[ ! -e "$f" && ! -L "$f" ]] || { echo "BLOCKED: pause cron $f"; exit 1; }
done
for p in $(pgrep -f '^(/usr/bin/)?php /opt/dialup/|^(/bin/)?bash /opt/dialup/' || true); do
    echo "BLOCKED: Dial Up process PID $p"; exit 1
done
if [[ $(mysql -NBe "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='asterisk' AND table_name='dialup_calls'") == 1 ]]; then
    [[ $(mysql -NBe "SELECT COUNT(*) FROM dialup_calls WHERE status IN ('reserved','originating','ringing','client_answered','agent_connected')" asterisk) == 0 ]] || { echo "BLOCKED: active Dial Up records"; exit 1; }
fi
channels=$(asterisk -rx 'core show channels concise')
[[ "$channels" == *'!'* || -z "$channels" || "$channels" == *'active channel'* ]] || { echo "BLOCKED: unfamiliar channel output"; exit 1; }
if grep -qiE 'dialup-|from-promo-agent' <<<"$channels"; then echo "BLOCKED: Dial Up channels"; exit 1; fi
echo 'PASS: maintenance state (also confirm no custom Dial Up cron entries or active calls before applying)'
