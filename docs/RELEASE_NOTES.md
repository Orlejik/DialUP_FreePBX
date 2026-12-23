# Dial Up 2.0 - Production Updates
Date: 2026-12-22

## 1. Integration with 1C

The original Event ID received from 1C through CSV
is stored in dialup_jobs.event_id.

During AMI Originate, the Event ID is passed to Asterisk
through PROMO_EVENT_ID.

The from-promo-agent dialplan generates:

Event: UserEvent
UserEvent: DialUpClientConnected

Fields:
- EventID: original Event ID from CSV, unchanged
- CallID: internal Dial Up call identifier
- Linkedid: Asterisk linked channel identifier
- Operator: SIP extension

Example EventID:
DU_GR_60100000000000004955036

The event is generated after the operator answers,
immediately before Asterisk bridges the channels.

This does not independently prove that a conversation occurred.

The existing DialEnd AMI event remains unchanged.

1C must subscribe to AMI user events and handle
DialUpClientConnected separately.

AMI read=user permission was verified for amiuser.

Asterisk execution of UserEvent was confirmed on 2026-12-22.
Delivery and handling by 1C have not yet been confirmed.

## 2. Manual Duplicate Test Mode

An administrator-only option allows a duplicate phone number
to be added for testing.

The server-side guard requires queue dialing to be disabled.

Normal duplicate protection remains in place.

## 3. FTP Source Settings

FTP import can be enabled or disabled separately per queue.

FTP Import Enabled and Dial Up Calls Enabled are
independent settings.

The per-queue FTP configuration remains in the corresponding
settings module.

## 4. CSV Import

Event ID validation supports alphanumeric characters
and underscores.

Identifiers from 1C are preserved without conversion.

## 5. Importer Logging

The wrapper writes import start time, end time and exit code
using the Europe/Chisinau timezone.

## 6. Deployment Notes

Do not overwrite the entire Asterisk dialplan configuration
from this archive.

Review and integrate the patch into the intended
from-promo-agent context.

Validate PHP files, dialplan and permissions before deployment.

Create production backups before applying changes.

Review pending jobs before enabling queue dialing.

## 7. Verification Status

Confirmed:
- Dialplan patch installed.
- UserEvent executed by Asterisk.
- Original Event ID present in generated event.
- Existing DialEnd retained.

Pending:
- Confirm UserEvent reception in 1C.
- Confirm automated CRM card opening.
- Confirm event timing meets operational requirements.
- Perform release-wide regression testing.

## 8. MicroSIP Caller ID (STEP 268.50.1227)

The from-promo-agent dialplan now sets:

    CALLERID(name)=DialUp ${PROMO_EVENT_ID}

The caller number remains the client's phone number.

Expected incoming call display:

    DialUp DU_GR_60100000000000004955036
    079101956

The Event ID is identical to the original value
imported from the 1C CSV file.

Manual jobs display their MANUAL-* Event ID.

The SIP headers X-Dialup-Event-ID and X-Dialup-Phone
remain unchanged.

The DialUpClientConnected AMI UserEvent integration
is preserved.

Production dialplan reload succeeded on 2026-12-22.

Actual MicroSIP display verification is pending.
