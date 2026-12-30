#!/bin/bash
set -euo pipefail
umask 027
BASE=$(cd "$(dirname "$0")/.." && pwd)
[[ $# -ge 1 && $# -le 2 ]] || { echo "Usage: $0 --fresh|--upgrade [--apply]"; exit 2; }
MODE=$1; APPLY=${2:-}
[[ "$MODE" == --fresh || "$MODE" == --upgrade ]] || exit 2
[[ -z "$APPLY" || "$APPLY" == --apply ]] || exit 2
"$BASE/scripts/precheck.sh"
count=$(mysql -NBe "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='asterisk' AND LEFT(table_name,7)='dialup_'")
if [[ "$MODE" == --fresh ]]; then
    [[ "$count" == 0 ]] || { echo 'Fresh install requires zero Dial Up tables'; exit 1; }
    for f in /etc/dialup/enable-importer-v02 /etc/dialup/enable-importer-v03 /etc/dialup/enable-stale-recovery /etc/dialup/enable-post-originate-recovery; do
        [[ ! -e "$f" && ! -L "$f" ]] || { echo "Existing gate: $f"; exit 1; }
    done
else
    actual=$(mktemp); trap 'rm -f "$actual"' EXIT
    mysql -NBe "SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE FROM information_schema.columns WHERE table_schema='asterisk' AND LEFT(table_name,7)='dialup_'" > "$actual"
    while IFS= read -r row; do grep -Fxq -- "$row" "$actual" || { echo "Schema mismatch: $row"; exit 1; }; done < "$BASE/database/columns.tsv"
    [[ $(mysql -NBe "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='asterisk' AND LEFT(table_name,7)='dialup_' AND engine <> 'InnoDB'") == 0 ]] || { echo 'Non-InnoDB Dial Up table'; exit 1; }
    [[ -s /etc/dialup/ami.ini && -f /etc/dialup/queue_source.key && $(stat -c %s /etc/dialup/queue_source.key) == 32 ]] || { echo 'Existing AMI config or FTP key missing; restore first'; exit 1; }
    rm -f "$actual"; trap - EXIT
fi
# Verify merge before any mutations, including a fresh install.
for pair in 'extensions_custom.conf dialup_custom.conf' 'extensions_override_freepbx.conf dialup_cdr_hook.conf'; do
    read -r target fragment <<<"$pair"
    php "$BASE/scripts/merge-dialplan.php" "/etc/asterisk/$target" "$BASE/config/asterisk/$fragment" >/dev/null
done
echo "PASS: $MODE compatibility. No changes applied."
[[ "$APPLY" == --apply ]] || exit 0
"$BASE/scripts/maintenance-check.sh"
exec 9>/run/dialup-recovery.lock
flock -n 9 || { echo 'Recovery busy'; exit 1; }
# No active cron, existing importer lock must be free. Avoid creating it with wrong permissions.
if [[ -e /var/lib/asterisk/dialup-importer.lock ]]; then
    exec 8</var/lib/asterisk/dialup-importer.lock
    flock -n 8 || { echo 'Importer busy'; exit 1; }
fi
BACKUP=$(mktemp -d /root/dialup-git-backup.XXXXXXXX)
mkdir -m 700 "$BACKUP/files"
echo "$BACKUP" > /dev/stderr
: > "$BACKUP/manifest.tsv"
trap 'echo "Installation incomplete; files backup: $BACKUP. Database DDL is NOT rolled back." >&2' ERR
put() {
    local source=$1 dest=$2 mode=$3 owner=$4 group=$5 status=absent temp
    [[ ! -L "$dest" ]] || { echo "Refuse symlink: $dest"; return 1; }
    if [[ -e "$dest" ]]; then
        [[ -f "$dest" ]] || return 1
        status=present
        mkdir -p "$BACKUP/files$(dirname "$dest")"
        cp -a -- "$dest" "$BACKUP/files$dest"
    fi
    [[ -d "$(dirname "$dest")" ]] || install -d -m 0755 "$(dirname "$dest")"
    temp=$(mktemp "$(dirname "$dest")/.dialup-install.XXXXXXXX")
    install -o "$owner" -g "$group" -m "$mode" "$source" "$temp"
    # Register before replace; rollback checks digest.
    printf '%s\t%s\t%s\n' "$status" "$dest" "$(sha256sum "$temp" | cut -d' ' -f1)" >> "$BACKUP/manifest.tsv"
    mv -f -- "$temp" "$dest"
}
[[ -d /opt/dialup ]] || install -d -m 0755 -o root -g root /opt/dialup
while IFS= read -r -d '' f; do
    rel=${f#"$BASE/src/runtime/"}; mode=0644; [[ "$f" != *.sh ]] || mode=0755
    put "$f" "/opt/dialup/$rel" "$mode" root root
done < <(find "$BASE/src/runtime" -type f -print0)
while IFS= read -r -d '' f; do
    put "$f" "/var/www/html/admin/modules/dialup/${f##*/}" 0644 asterisk asterisk
done < <(find "$BASE/src/freepbx/dialup" -type f -print0)
for f in "$BASE/config/systemd/"*; do put "$f" "/etc/systemd/system/${f##*/}" 0644 root root; done
for f in "$BASE/scripts/helpers/"*; do
    dest=/usr/local/sbin/${f##*/}
    if [[ "$MODE" == --upgrade && -f "$dest" && ! -L "$dest" ]]; then echo "Preserved existing $dest"; else put "$f" "$dest" 0755 root root; fi
done
for pair in 'extensions_custom.conf dialup_custom.conf' 'extensions_override_freepbx.conf dialup_cdr_hook.conf'; do
    read -r target fragment <<<"$pair"
    dest="/etc/asterisk/$target"; temp=$(mktemp)
    php "$BASE/scripts/merge-dialplan.php" "$dest" "$BASE/config/asterisk/$fragment" > "$temp"
    if ! cmp -s "$temp" "$dest"; then put "$temp" "$dest" "$(stat -c %a "$dest")" "$(stat -c %U "$dest")" "$(stat -c %G "$dest")"; fi
    rm -f "$temp"
done
[[ -d /etc/dialup ]] || install -d -o root -g asterisk -m 0750 /etc/dialup
[[ -d /var/log/dialup ]] || install -d -o asterisk -g asterisk -m 0750 /var/log/dialup
if [[ "$MODE" == --fresh ]]; then
    # Install sample only; never generate or override real AMI credentials.
    put "$BASE/config/examples/ami.ini.example" /etc/dialup/ami.ini.example 0640 root asterisk
    if [[ ! -e /etc/dialup/queue_source.key && ! -L /etc/dialup/queue_source.key ]]; then
        key=$(mktemp); openssl rand -out "$key" 32
        # The secret is deliberately excluded from the rollback manifest.
        install -m 0640 -o root -g asterisk "$key" /etc/dialup/queue_source.key; rm -f "$key"
    fi
    visudo -cf "$BASE/config/examples/dialup-sudoers.example" >/dev/null
    put "$BASE/config/examples/dialup-sudoers.example" /etc/sudoers.d/dialup-git-ready 0440 root root
    visudo -c >/dev/null
    mysql asterisk < "$BASE/database/schema.sql"
fi
systemctl daemon-reload
echo "INSTALL COMPLETE: $MODE; backup=$BACKUP"
echo 'Services NOT started, cron NOT installed, dialplan NOT reloaded. Follow INSTALL.md.'
