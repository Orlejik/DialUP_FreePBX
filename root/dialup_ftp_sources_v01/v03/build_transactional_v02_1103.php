<?php
// DIALUP TRANSACTIONAL V02 BUILDER

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replace1103(
    string &$code,
    string $old,
    string $new
): void {
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'STRUCTURE_MISMATCH_COUNT_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

replace1103(
    $code,
    'function dialupV03CommitCsv(',
    'function dialupV03CommitCsvV02('
);

replace1103(
    $code,
    <<<'OLD'
    string $checksum,
    array $rows
): string {
OLD,
    <<<'NEW'
    string $checksum,
    array $rows,
    string $expectedCiphertext,
    int $expectedPeriod,
    bool $expectedDelete
): string {
NEW
);

replace1103(
    $code,
    <<<'OLD'
            SELECT mq.queue_id
            FROM dialup_managed_queues mq
OLD,
    <<<'NEW'
            SELECT mq.queue_id,
                   s.uri_ciphertext,
                   s.update_period_seconds,
                   s.delete_after_import
            FROM dialup_managed_queues mq
NEW
);

replace1103(
    $code,
    <<<'OLD'
        if (!$queue->fetchColumn()) {
            throw new RuntimeException(
                'QUEUE_NOT_ENABLED'
            );
        }

        $check = $db->prepare("
OLD,
    <<<'NEW'
        $queueRow = $queue->fetch(PDO::FETCH_ASSOC);

        if (!$queueRow) {
            throw new RuntimeException(
                'QUEUE_NOT_ENABLED'
            );
        }

        if ($expectedCiphertext === '' ||
            $expectedPeriod < 60 ||
            $expectedPeriod > 86400 ||
            !is_string($queueRow['uri_ciphertext']) ||
            !hash_equals(
                $expectedCiphertext,
                $queueRow['uri_ciphertext']
            ) ||
            (int)$queueRow['update_period_seconds'] !==
                $expectedPeriod ||
            (int)$queueRow['delete_after_import'] !==
                ($expectedDelete ? 1 : 0)) {
            throw new RuntimeException(
                'QUEUE_CONFIGURATION_CHANGED'
            );
        }

        $check = $db->prepare("
NEW
);

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: TRANSACTIONAL_V02_BUILT\n";
