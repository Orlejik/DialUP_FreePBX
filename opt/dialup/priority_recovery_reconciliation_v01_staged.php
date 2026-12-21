<?php
declare(strict_types=1);

// Recovery Reconciliation V01 - STAGED.
// Strictly read-only. Never authorizes journal removal.
error_reporting(E_ALL);

$journal = $argv[1] ??
    '/opt/dialup/priority_cycle_v23_state_staged.json';

$classifier =
    '/opt/dialup/cdr_cel_evidence_v01_staged.php';

echo "=== RECOVERY RECONCILIATION V01 ===\n";
echo "MODE: READ_ONLY\n";
echo "MANUAL_CLEARANCE_AUTHORIZED: NO\n";

if (count($argv) > 2 || !is_string($journal) ||
    $journal === '') {
    echo "RECOVERY_RECONCILIATION: INVALID_ARGUMENT\n";
    exit(2);
}

if (!file_exists($journal) && !is_link($journal)) {
    echo "RECOVERY_RECONCILIATION: NO_JOURNAL\n";
    exit(0);
}

if (is_link($journal) || !is_file($journal)) {
    echo "RECOVERY_RECONCILIATION: UNSAFE_JOURNAL\n";
    exit(2);
}

clearstatcache(true, $journal);

$size = filesize($journal);

if ($size === false || $size < 2 || $size > 1048576 ||
    fileowner($journal) !== 0 ||
    (fileperms($journal) & 0077) !== 0) {
    echo "RECOVERY_RECONCILIATION: UNSAFE_JOURNAL_METADATA\n";
    exit(2);
}

$state = json_decode(
    (string)file_get_contents($journal),
    true
);

if (
    !is_array($state) ||
    ($state['version'] ?? null) !== 23 ||
    ($state['manual_review_required'] ?? null) !== true ||
    ($state['reconciliation_required'] ?? null) !== true ||
    !is_string($state['cycle_id'] ?? null) ||
    strlen($state['cycle_id']) < 1 ||
    strlen($state['cycle_id']) > 128 ||
    !is_int($state['baseline_call_id'] ?? null) ||
    $state['baseline_call_id'] < 0 ||
    !is_array($state['first_wave_call_ids'] ?? null) ||
    !is_array($state['first_wave_assignments'] ?? null) ||
    !is_array($state['second_wave_assignments'] ?? null)
) {
    echo "RECOVERY_RECONCILIATION: INCOMPLETE_OR_INVALID_METADATA\n";
    exit(2);
}

$baseline = $state['baseline_call_id'];
$ids = $state['first_wave_call_ids'];

if (
    count($ids) > 40 ||
    count($state['first_wave_assignments']) > 5 ||
    count($state['second_wave_assignments']) > 5
) {
    echo "RECOVERY_RECONCILIATION: UNSAFE_SCOPE_SIZE\n";
    exit(2);
}

foreach ($ids as $id) {
    if (!is_int($id) || $id <= $baseline) {
        echo "RECOVERY_RECONCILIATION: INVALID_RECORDED_CALL_ID\n";
        exit(2);
    }
}

if (count(array_unique($ids)) !== count($ids)) {
    echo "RECOVERY_RECONCILIATION: DUPLICATE_CALL_ID\n";
    exit(2);
}

echo 'CYCLE_ID: '.$state['cycle_id']."\n";
echo "BASELINE_CALL_ID: {$baseline}\n";
echo 'FIRST_WAVE_RECORDED_CALL_IDS: '.count($ids)."\n";
echo 'SECOND_WAVE_ASSIGNMENTS: '.
    count($state['second_wave_assignments'])."\n";

// V25 does not yet persist second-wave Call IDs.
// Any cycle with such assignments must remain blocked.
if ($state['second_wave_assignments']) {
    echo "ALERT: SECOND_WAVE_CALL_IDS_NOT_JOURNALED\n";
    echo "RECOVERY_RECONCILIATION: SECOND_WAVE_SCOPE_UNVERIFIED\n";
    exit(2);
}

if (!is_file($classifier) || is_link($classifier)) {
    echo "RECOVERY_RECONCILIATION: CLASSIFIER_UNAVAILABLE\n";
    exit(2);
}

require_once $classifier;

if (!function_exists('dialupClassifyCdrCelEvidence')) {
    echo "RECOVERY_RECONCILIATION: CLASSIFIER_MISSING\n";
    exit(2);
}

// Every query is SELECT-only, bounded, and uses integer call IDs.
function reconDb(string $sql): array
{
    $command =
        '/usr/bin/timeout -k 2s 12s /usr/bin/mysql'.
        ' --batch --skip-column-names --connect-timeout=3'.
        ' --database=asterisk --execute='.
        escapeshellarg($sql);

    $rows = [];
    $rc = -1;

    exec($command.' 2>&1', $rows, $rc);

    if ($rc !== 0) {
        throw new RuntimeException(
            'DATABASE_READ_FAILED_EXIT_'.$rc
        );
    }

    return $rows;
}

try {
    $calls = reconDb(
        'SELECT id,status,IF(ended_at IS NULL,0,1) '.
        'FROM asterisk.dialup_calls WHERE id > '.
        $baseline.' ORDER BY id ASC LIMIT 41'
    );

    if (count($calls) > 40) {
        echo "ALERT: CALL_SCOPE_OVER_40\n";
        exit(2);
    }

    $observedIds = [];
    $evidenceReview = false;

    foreach ($calls as $row) {
        $parts = explode("\t", $row);

        if (
            count($parts) !== 3 ||
            !ctype_digit($parts[0]) ||
            !in_array($parts[1], [
                'ended', 'failed', 'reserved',
                'originating', 'ringing',
                'client_answered', 'agent_connected'
            ], true) ||
            !in_array($parts[2], ['0', '1'], true)
        ) {
            throw new RuntimeException(
                'INVALID_CALL_QUERY_RESULT'
            );
        }

        $id = (int)$parts[0];
        $observedIds[] = $id;

        if (
            !in_array($parts[1], ['ended', 'failed'], true) ||
            $parts[2] !== '1'
        ) {
            echo "ALERT: NONTERMINAL_CALL_ID={$id}\n";
            $evidenceReview = true;
            continue;
        }

        $cdr = [];

        foreach (reconDb(
            'SELECT calldate,uniqueid,linkedid,disposition,billsec '.
            'FROM asteriskcdrdb.cdr WHERE uniqueid IN ('.
            "'dialup-{$id}-a','dialup-{$id}-b') LIMIT 21"
        ) as $line) {
            $p = explode("\t", $line);

            if (count($p) !== 5) {
                throw new RuntimeException('INVALID_CDR_ROW');
            }

            $cdr[] = array_combine(
                [
                    'calldate',
                    'uniqueid',
                    'linkedid',
                    'disposition',
                    'billsec'
                ],
                $p
            );
        }

        $cel = [];

        foreach (reconDb(
            'SELECT eventtype,eventtime,uniqueid,linkedid '.
            'FROM asteriskcdrdb.cel '.
            "WHERE linkedid='dialup-{$id}-a' ".
            'ORDER BY id ASC LIMIT 101'
        ) as $line) {
            $p = explode("\t", $line);

            if (count($p) !== 4) {
                throw new RuntimeException('INVALID_CEL_ROW');
            }

            $cel[] = array_combine(
                [
                    'eventtype',
                    'eventtime',
                    'uniqueid',
                    'linkedid'
                ],
                $p
            );
        }

        $result = dialupClassifyCdrCelEvidence(
            $id,
            $cdr,
            $cel
        );

        $classification = (string)(
            $result['classification'] ?? 'REQUIRES_REVIEW'
        );

        $reason = (string)(
            $result['reason'] ?? 'unknown'
        );

        echo "CALL_ID={$id} STATUS={$parts[1]} ".
            'CDR='.count($cdr).
            ' CEL='.count($cel).
            ' EVIDENCE='.$classification.
            ' REASON='.$reason."\n";

        if (!in_array(
            $classification,
            ['EVIDENCE_BUSY', 'EVIDENCE_NO_ANSWER'],
            true
        )) {
            $evidenceReview = true;
        }
    }

    sort($observedIds, SORT_NUMERIC);
    sort($ids, SORT_NUMERIC);

    if ($observedIds !== $ids) {
        echo "ALERT: JOURNAL_CALL_SCOPE_MISMATCH ".
            'OBSERVED='.count($observedIds).
            ' RECORDED='.count($ids)."\n";
    } else {
        echo "PASS: FIRST_WAVE_CALL_SCOPE_MATCHES_JOURNAL\n";
    }

    echo $evidenceReview
        ? "EVIDENCE_REVIEW_REQUIRED: YES\n"
        : "EVIDENCE_REVIEW_REQUIRED: ".
          "NO_FOR_SUPPORTED_NONANSWER_CASES\n";

    // Even perfect evidence NEVER clears a cycle automatically.
    echo "RECOVERY_RECONCILIATION: MANUAL_REVIEW_REQUIRED\n";
    echo "AUTO_DELETE: DISABLED\n";
    exit(2);

} catch (Throwable $e) {
    echo 'RECOVERY_RECONCILIATION: FAIL_CLOSED '.
        $e->getMessage()."\n";
    exit(2);
}
