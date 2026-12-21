<?php
// DIALUP_PRIORITY_WORKER_PARSER_V02
// STAGED / PHP 7.4 / PURE LOGIC
// No DB, AMI or Originate.

function dialupParseWorkerFinalV02(
    string $output,
    int $exitCode,
    string $cycle,
    int $worker,
    int $workers,
    int $queue
): array {
    $unknown = function (string $reason): array {
        return [
            'status'=>'UNKNOWN',
            'retry_worker'=>false,
            'reason'=>$reason
        ];
    };

    if (!preg_match('/^[a-f0-9]{32}$/D', $cycle) ||
        $workers < 1 || $workers > 8 ||
        $worker < 0 || $worker >= $workers ||
        $queue <= 0) {
        return $unknown('invalid_context');
    }

    if (strlen($output) > 1048576) {
        return $unknown('oversized_output');
    }

    $prefix = 'DIALUP_WORKER_FINAL_V02 ';
    $records = [];

    foreach (preg_split('/\r\n|\n|\r/', $output) as $line) {
        if (strpos($line, 'DIALUP_WORKER_FINAL_V0') !== false) {
            if (strpos($line, $prefix) !== 0) {
                return $unknown('invalid_marker');
            }
            $records[] = substr($line, strlen($prefix));
        }
    }

    if (count($records) !== 1) {
        return $unknown(
            count($records) ? 'duplicate_result' : 'missing_result'
        );
    }

    $r = json_decode($records[0], true);

    if (!is_array($r) ||
        json_last_error() !== JSON_ERROR_NONE) {
        return $unknown('invalid_json');
    }

    $required = [
        'protocol','cycle_id','worker_id','worker_count',
        'queue_id','call_id','status','retry_worker','reason'
    ];

    foreach ($required as $field) {
        if (!array_key_exists($field, $r)) {
            return $unknown('missing_field');
        }
    }

    if ($r['protocol'] !== 2 ||
        $r['cycle_id'] !== $cycle ||
        $r['worker_id'] !== $worker ||
        $r['worker_count'] !== $workers ||
        ($r['queue_id'] !== null && $r['queue_id'] !== $queue) ||
        !is_bool($r['retry_worker']) ||
        !is_string($r['status']) ||
        !is_string($r['reason']) ||
        $r['reason'] === '' ||
        ($r['call_id'] !== null &&
         (!is_int($r['call_id']) || $r['call_id'] <= 0))) {
        return $unknown('identity_or_structure_mismatch');
    }

    $status = $r['status'];

    if ($status === 'SUCCESS') {
        if ($exitCode !== 0 ||
            $r['retry_worker'] ||
            $r['queue_id'] !== $queue ||
            $r['call_id'] === null ||
            $r['reason'] !== 'originate_accepted') {
            return $unknown('invalid_success');
        }
    } elseif ($status === 'SAFE_FAILURE') {
        $safeReasons = [
            'scan_exhausted_without_dispatch',
            'operator_reserved',
            'job_not_pending',
            'retry_not_eligible',
            'retry_not_due',
            'queue_concurrency_limit',
            'global_concurrency_limit',
            'queue_disabled',
            'outside_calling_schedule',
            'attempts_limit_reached'
        ];

        if ($exitCode !== 0 ||
            !$r['retry_worker'] ||
            $r['call_id'] !== null ||
            !in_array($r['reason'], $safeReasons, true)) {
            return $unknown('invalid_safe_failure');
        }
    } elseif ($status === 'TERMINAL_FAILURE') {
        if ($exitCode === 0 ||
            $r['retry_worker'] ||
            $r['queue_id'] !== $queue ||
            $r['call_id'] === null ||
            $r['reason'] !== 'originate_rejected') {
            return $unknown('invalid_terminal_failure');
        }
    } elseif ($status === 'UNKNOWN') {
        return $unknown('worker_reported_unknown');
    } else {
        return $unknown('unknown_status');
    }

    return $r;
}