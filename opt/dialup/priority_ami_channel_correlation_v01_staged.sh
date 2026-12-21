#!/bin/bash
set -euo pipefail
umask 077

if [ "$#" -ne 1 ] ||
   { [ "$1" != "--check" ] && [ "$1" != "--selftest" ]; }; then
    echo "CORRELATION_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

MODE="$1"
TMP=$(mktemp -d /run/dialup-ami-correlation-XXXXXX)
trap 'rm -rf -- "$TMP"' EXIT

cat > "$TMP/correlation.php" <<'PHP893'
<?php
error_reporting(E_ALL);

function classifyChannels(array $channels, array $dbCalls): array
{
    $r = [
        'CHANNEL_EVENTS' => 0,
        'CHANNELS_WITH_EXACT_DIALUP_IDS' => 0,
        'CHANNELS_MATCHING_DATABASE' => 0,
        'CHANNELS_WITH_UNKNOWN_DIALUP_IDS' => 0,
        'CHANNELS_WITH_TERMINAL_DB_STATUS' => 0,
        'CHANNELS_WITH_LOOSE_DIALUP_MARKERS' => 0,
        'PROMO_CONTEXT_CHANNELS' => 0,
        'INVALID_AMI_EVENTS' => 0
    ];

    foreach ($channels as $event) {
        if (!is_array($event)) {
            $r['INVALID_AMI_EVENTS']++;
            continue;
        }

        $r['CHANNEL_EVENTS']++;

        $exact = false;
        $known = false;
        $unknown = false;
        $terminal = false;

        foreach (['Uniqueid', 'Linkedid'] as $field) {
            $value = $event[$field] ?? '';

            if (!is_string($value)) {
                continue;
            }

            if (preg_match(
                '/^dialup-([1-9][0-9]{0,19})-[ab]$/D',
                $value,
                $match
            )) {
                $exact = true;
                $id = $match[1];

                if (array_key_exists($id, $dbCalls)) {
                    $known = true;

                    if (in_array(
                        $dbCalls[$id],
                        ['ended', 'failed'],
                        true
                    )) {
                        $terminal = true;
                    }
                } else {
                    $unknown = true;
                }
            }
        }

        if ($exact) {
            $r['CHANNELS_WITH_EXACT_DIALUP_IDS']++;
        }

        if ($known) {
            $r['CHANNELS_MATCHING_DATABASE']++;
        }

        if ($unknown) {
            $r['CHANNELS_WITH_UNKNOWN_DIALUP_IDS']++;
        }

        if ($terminal) {
            $r['CHANNELS_WITH_TERMINAL_DB_STATUS']++;
        }

        $context = (string)($event['Context'] ?? '');

        if ($context === 'from-promo-agent') {
            $r['PROMO_CONTEXT_CHANNELS']++;
        }

        $combined = strtolower(
            (string)($event['Channel'] ?? '') . ' ' .
            (string)($event['Uniqueid'] ?? '') . ' ' .
            (string)($event['Linkedid'] ?? '') . ' ' .
            $context
        );

        if (
            !$exact &&
            (
                strpos($combined, 'dialup-') !== false ||
                strpos($combined, 'from-promo-agent') !== false
            )
        ) {
            $r['CHANNELS_WITH_LOOSE_DIALUP_MARKERS']++;
        }
    }

    return $r;
}

function printMetrics(array $result): void
{
    foreach ($result as $key => $value) {
        echo $key . '=' . $value . PHP_EOL;
    }
}

if (($argv[1] ?? '') === '--selftest') {
    $fixture = [
        [
            'Uniqueid' => '1700000.1',
            'Linkedid' => '1700000.1',
            'Context' => 'from-internal',
            'Channel' => 'SIP/100-000001'
        ],
        [
            'Uniqueid' => 'dialup-77-a',
            'Linkedid' => 'dialup-77-b',
            'Context' => 'from-promo-agent',
            'Channel' => 'Local/555@from-internal-000002;1'
        ],
        [
            'Uniqueid' => 'dialup-999-a',
            'Linkedid' => 'dialup-999-b',
            'Context' => 'from-internal',
            'Channel' => 'Local/test'
        ]
    ];

    $r = classifyChannels($fixture, ['77' => 'ringing']);

    printMetrics($r);

    $expected = [
        'CHANNEL_EVENTS' => 3,
        'CHANNELS_WITH_EXACT_DIALUP_IDS' => 2,
        'CHANNELS_MATCHING_DATABASE' => 1,
        'CHANNELS_WITH_UNKNOWN_DIALUP_IDS' => 1,
        'CHANNELS_WITH_TERMINAL_DB_STATUS' => 0,
        'CHANNELS_WITH_LOOSE_DIALUP_MARKERS' => 0,
        'PROMO_CONTEXT_CHANNELS' => 1,
        'INVALID_AMI_EVENTS' => 0
    ];

    if ($r !== $expected) {
        echo "SELFTEST_RESULT: FAIL\n";
        exit(1);
    }

    echo "SELFTEST_RESULT: PASS\n";
    exit(0);
}

if (($argv[1] ?? '') !== '--check' || $argc !== 3) {
    echo "CORRELATION_RESULT: INVALID_ARGUMENTS\n";
    exit(3);
}

$dbCalls = [];
$fp = @fopen($argv[2], 'rb');

if (!is_resource($fp)) {
    echo "DATABASE_SNAPSHOT: UNAVAILABLE\n";
    exit(2);
}

$allowed = [
    'reserved', 'originating', 'ringing',
    'client_answered', 'agent_connected',
    'ended', 'failed'
];

while (($line = fgets($fp)) !== false) {
    $parts = explode("\t", trim($line));

    if (count($parts) !== 2 ||
        !preg_match('/^[1-9][0-9]{0,19}$/D', $parts[0]) ||
        !in_array($parts[1], $allowed, true) ||
        array_key_exists($parts[0], $dbCalls)) {

        fclose($fp);
        echo "DATABASE_SNAPSHOT: INVALID\n";
        exit(2);
    }

    $dbCalls[$parts[0]] = $parts[1];
}

fclose($fp);

echo "DATABASE_SNAPSHOT: VALID\n";
echo "DATABASE_CALL_RECORDS=" . count($dbCalls) . "\n";

try {
    require_once '/opt/dialup/ami_client.php';

    $ami = new DialupAmiClient();
    $channels = $ami->coreShowChannels();
    $ami->close();

    if (!is_array($channels)) {
        throw new RuntimeException('INVALID_CHANNEL_RESPONSE');
    }

    echo "AMI_CORE_SHOW_CHANNELS: SUCCESS\n";

    $r = classifyChannels($channels, $dbCalls);
    printMetrics($r);

    if ($r['INVALID_AMI_EVENTS'] > 0) {
        echo "CORRELATION_RESULT: INVALID_AMI_EVENTS\n";
    } elseif (
        $r['CHANNELS_WITH_UNKNOWN_DIALUP_IDS'] > 0 ||
        $r['CHANNELS_WITH_TERMINAL_DB_STATUS'] > 0
    ) {
        echo "CORRELATION_RESULT: ACTIVE_CHANNEL_ANOMALY\n";
    } elseif (
        $r['CHANNELS_WITH_EXACT_DIALUP_IDS'] > 0 ||
        $r['CHANNELS_WITH_LOOSE_DIALUP_MARKERS'] > 0 ||
        $r['PROMO_CONTEXT_CHANNELS'] > 0
    ) {
        echo "CORRELATION_RESULT: DIALUP_CHANNEL_EVIDENCE\n";
    } else {
        echo "CORRELATION_RESULT: NO_TAGGED_CHANNELS_OBSERVED\n";
    }
} catch (Throwable $e) {
    // Do not disclose AMI credentials or connection details.
    echo "AMI_CORE_SHOW_CHANNELS: UNAVAILABLE\n";
    echo "CORRELATION_RESULT: AMI_READ_FAILED\n";
}

echo "SNAPSHOT_ATOMIC: NO\n";
echo "UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN\n";
echo "CLEARANCE_EVIDENCE: INSUFFICIENT\n";
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";
echo "DISPATCH_AUTHORIZED: NO\n";

exit(2);
PHP893

chmod 0600 "$TMP/correlation.php"
php -l "$TMP/correlation.php"

if [ "$MODE" = "--selftest" ]; then
    php "$TMP/correlation.php" --selftest
    exit 
fi

echo "=== AMI CHANNEL CORRELATION V01 ==="
echo "MODE: READ_ONLY"
echo "AMI_ACTION: CoreShowChannels"
echo "AMI_ORIGINATE: NOT_REQUESTED"
echo "AMI_HANGUP: NOT_REQUESTED"

echo
echo "=== READ-ONLY DATABASE SNAPSHOT ==="

DB_RC=0

timeout -k 2s 12s \
    /usr/bin/mysql \
    --batch --skip-column-names \
    --connect-timeout=3 \
    --database=asterisk \
    --execute="
SELECT id,status
FROM dialup_calls
ORDER BY id;
" >"$TMP/calls.tsv" 2>"$TMP/mysql.err" || DB_RC=$?

if [ "$DB_RC" -ne 0 ]; then
    echo "DATABASE_SNAPSHOT: FAILED"
    echo "CORRELATION_RESULT: BLOCKED"
    echo "CLEARANCE_EVIDENCE: INSUFFICIENT"
    exit 2
fi

echo
echo "=== LIVE AMI READ-ONLY CORRELATION ==="

AMI_RC=0

timeout -k 2s 25s \
    php "$TMP/correlation.php" \
    --check "$TMP/calls.tsv" || AMI_RC=$?

echo "AMI_CORRELATION_EXIT_CODE: $AMI_RC"

echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"

exit 2
