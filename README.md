# Dial Up 2.0 — Microinvest / FreePBX

**Git-ready snapshot: 2026-12-29 17:55:56 EET.** Source: production export `dialup_export_20261229-175556.7z`. Packaging prepared 2026-12-30.

Dial Up automates outbound customer calls from FreePBX queues, assigns available SIP operators, imports CSV events from 1C and records a correlation identifier in Asterisk CDR. This package contains the active implementation and its dependencies; it is not a whole-server backup.

## Compatibility

Exported environment: FreePBX 16, Asterisk 16.30.0 (chan_sip), PHP 7.4.16, MariaDB 5.5.65. Module metadata version remains 16.0.1. The installer is a new deployment wrapper; validate it on a test FreePBX before production. No dependency upgrades or PJSIP migration are included.

## Repository structure

| Directory / file | Purpose |
|---|---|
| `src/runtime/` | Active PHP engine, AMI, scheduler, importer, listener, recovery, guards |
| `src/freepbx/dialup/` | FreePBX module and UI |
| `config/asterisk/` | Dial Up-only dialplan fragments; merge, do not replace complete FreePBX files |
| `config/systemd/` | Effective service and timer definitions |
| `config/cron.d/` | Import and recovery schedules |
| `config/examples/` | AMI and sudoers templates only |
| `database/` | Fresh schema (26 tables, no business data), field contract |
| `scripts/` | Precheck, setup, upgrade, rollback, verification, cron activation |
| `docs/` | Technical architecture, operations, end-user guide, change history, Git import, audit |
| `MANIFEST.sha256` | Integrity of files in this package |

## Quick start (test FreePBX first)

```bash
sha256sum -c MANIFEST.sha256
sudo bash scripts/install.sh --fresh          # preflight only
sudo bash scripts/install.sh --fresh --apply  # explicit installation
```

For an existing Dial Up installation use `--upgrade` instead; read [INSTALL.md](INSTALL.md) before applying. Neither mode starts calling automatically.

## Documents

- [Installation and upgrade](INSTALL.md)
- [Architecture](docs/ARCHITECTURE.md)
- [End-user manual](docs/USER_GUIDE.md)
- [Operations and 1C integration](docs/OPERATIONS.md)
- [Changelog](docs/CHANGELOG.md)
- [Git import instructions](docs/GIT_IMPORT.md)
- [Source audit and test limitations](docs/SOURCE_AUDIT.md)

No passwords, private keys, CSV client files, live CDR/CEL data, private backup, recordings, logs, .git directory or full PBX configuration are included. Keep secrets in target server configuration, never in Git. Access to this repository should remain internal.
