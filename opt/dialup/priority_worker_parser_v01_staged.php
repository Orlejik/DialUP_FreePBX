<?php
// DIALUP_WORKER_RESULT_PARSER_V01
// PHP 7.4 / STAGED / PURE LOGIC
// No AMI, database or subprocess execution.

function dialupParseWorkerFinal(
    string $output,
    int $exitCode
): array {
    $unknown = function (string $reason): array {
        return [
            'status' => 'UNKNOWN',
            'retry_worker' => false,
            'reason' => $reason
        ];
    };

    if (strlen($output) > 1048576) {
        return $unknown('oversized_output');
    }

    $prefix = 'DIALUP_WORKER_FINAL_V01 ';
    $matches = [];

    foreach (preg_split('/\r\n|\n|\r/', $output) as $line) {
        if (strpos($line, 'DIALUP_WORKER_FINAL_V01') !== false) {
            if (strpos($line, $prefix) !== 0) {
                return $unknown('malformed_final_marker');
            }
            $matches[] = substr($line, strlen($prefix));
        }
    }

    if (count($matches) !== 1) {
        return $unknown(
            count($matches) === 0
                ? 'missing_final_result'
                : 'duplicate_final_result'
        );
    }

    $result = json_decode($matches[0], true);

    if (!is_array($result) ||
        json_last_error() !== JSON_ERROR_NONE ||
        !isset($result['status'],
               $result['retry_worker'],
               $result['reason']) ||
        !is_string($result['status']) ||
        !is_bool($result['retry_worker']) ||
        !is_string($result['reason']) ||
        $result['reason'] === '') {
        return $unknown('invalid_final_json');
    }

    $status = $result['status'];

    if (!in_array($status, [
        'SUCCESS',
        'SAFE_FAILURE',
        'TERMINAL_FAILURE',
        'UNKNOWN'
    ], true)) {
        return $unknown('invalid_final_status');
    }

    if ($status === 'SUCCESS' &&
        ($exitCode !== 0 || $result['retry_worker'])) {
        return $unknown('success_exit_mismatch');
    }

    if ($status === 'SAFE_FAILURE' &&
        ($exitCode !== 0 || !$result['retry_worker'])) {
        return $unknown('safe_failure_exit_mismatch');
    }

    if ($status === 'TERMINAL_FAILURE' &&
        ($exitCode === 0 || $result['retry_worker'])) {
        return $unknown('terminal_exit_mismatch');
    }

    if ($status === 'UNKNOWN') {
        return $unknown('worker_reported_unknown');
    }

    return $result;
}