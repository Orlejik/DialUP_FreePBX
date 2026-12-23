# Dial Up 2.0 - Access Control

## FreePBX permissions

Dial Up:
- Allows access to the Dial Up module.
- Queue access is restricted by Queue ACL.

DialUp Admin:
- Requires the Dial Up permission.
- Provides administrative access to Dial Up functions.
- Provides access to all managed Dial Up queues.
- Does not grant administrator rights to other FreePBX modules.

ALL SECTIONS:
- Provides full FreePBX administrative access.

## Queue ACL

Ordinary Dial Up users can receive:
- view_history
- manage_jobs

Permissions are assigned separately for each managed queue.

## Manual number management

Users with manage_jobs can add numbers to authorized queues.

DialUp Admin can manage numbers in all managed queues.

Duplicate Test Mode remains subject to its existing
production safety restrictions.

## User Queue Permissions

Location:
Dial Up > Settings > User Queue Permissions

Visible only to Dial Up administrators.

## Implementation

FreePBX module:
- module.xml
- page.dialup.php

ACL:
- queue_permissions_v01_staged.php
- queue_permissions_save_v01_staged.php

## Deployment

Assign both Dial Up and DialUp Admin in:
Admin > Administrators > Admin Access

Do not grant ALL SECTIONS unless full FreePBX
administration is required.

## Verification

2026-12-23:
- DialUp Admin registered.
- PHP authorization checks verified.
- test.test has dialup;queues;dialup_admin.
- test.test does not have ALL SECTIONS.
- Administrative controls visible.
- User Queue Permissions moved into Settings.
- Browser layout visually confirmed.

Queue ACL save behavior has not been regression-tested
after the role change.
