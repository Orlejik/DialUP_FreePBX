#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 && $# == 1 ]] || { echo "Usage: $0 /root/dialup-git-backup.XXXXXXXX"; exit 2; }
B=$1
[[ "$B" == /root/dialup-git-backup.* && -f "$B/manifest.tsv" ]] || exit 2
"$(dirname "$0")/maintenance-check.sh"
# Verify every installed file before any restoration; abort on drift or partial install.
while IFS=$'\t' read -r status dest hash; do
    case "$dest" in /opt/dialup/*|/var/www/html/admin/modules/dialup/*|/etc/systemd/system/dialup-*|/etc/asterisk/extensions_custom.conf|/etc/asterisk/extensions_override_freepbx.conf|/usr/local/sbin/dialup-*|/etc/dialup/ami.ini.example|/etc/sudoers.d/dialup-git-ready) ;; *) exit 2;; esac
    [[ "$dest" != *'/../'* && -f "$dest" && ! -L "$dest" && $(sha256sum "$dest" | cut -d' ' -f1) == "$hash" ]] || { echo "Changed/missing: $dest; manual restoration required"; exit 1; }
    case "$status" in present) [[ -f "$B/files$dest" ]] || exit 1;; absent) ;; *) exit 2;; esac
done < "$B/manifest.tsv"
while IFS=$'\t' read -r status dest hash; do
    if [[ "$status" == present ]]; then cp -a -- "$B/files$dest" "$dest"; else rm -- "$dest"; fi
done < "$B/manifest.tsv"
systemctl daemon-reload
echo 'Files restored. Database, keys, gates, cron and service state unchanged; review before resuming.'
