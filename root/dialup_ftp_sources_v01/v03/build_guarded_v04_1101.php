<?php
// DIALUP_GUARDED_V04_BUILDER_1101
// PHP 7.4 compatible.

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

$old = <<<'OLD'
                    switch ($result) {
OLD;

$new = <<<'NEW'
                    // Stop this queue if its configuration
                    // changed during file processing.
                    // Do not update last_checked_at.
                    if ($result === 'SOURCE_CONFIGURATION_CHANGED') {
                        $queueSuccessful = false;
                        $stats['errors']++;

                        echo "QUEUE_CONFIG_CHANGED_STOP\n";

                        // Exit this queue's file loop.
                        break;
                    }

                    switch ($result) {
NEW;

$count = substr_count($code, $old);

if ($count !== 1) {
    throw new RuntimeException(
        'UNEXPECTED_SWITCH_STRUCTURE_' . $count
    );
}

$code = str_replace($old, $new, $code);

if (substr_count($code, 'QUEUE_CONFIG_CHANGED_STOP') !== 1) {
    throw new RuntimeException('CHANGE_STOP_NOT_UNIQUE');
}

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: QUEUE_CHANGE_STOP_ADDED\n";
