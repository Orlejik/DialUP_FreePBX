<?php
// Original V02 CSV parser, unchanged.

function dialupV02CsvRows(
    string $path,
    string $source
): array {
    $fp = fopen($path, 'rb');

    if (!$fp) {
        throw new RuntimeException('Cannot open CSV');
    }

    try {
        $first = null;

        while (($line = fgets($fp)) !== false) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }

        if ($first === null) {
            throw new RuntimeException('Empty CSV');
        }

        $sep = null;

        foreach ([';', ',', "\t"] as $candidate) {
            if (count(str_getcsv($first, $candidate)) === 2) {
                $sep = $candidate;
                break;
            }
        }

        if ($sep === null) {
            throw new RuntimeException(
                'Expected 2 CSV columns separated by ; , or TAB'
            );
        }

        rewind($fp);

        $count = 0;
        $rows = [];
        $record = 0;

        while (($fields = fgetcsv($fp, 65536, $sep)) !== false) {
            $record++;

            if ($fields === [null] ||
                (count($fields) === 1 &&
                 trim((string)$fields[0]) === '')) {
                continue;
            }

            if (count($fields) !== 2) {
                throw new RuntimeException(
                    "Record $record: expected 2 columns"
                );
            }

            $event = preg_replace(
                '/^\xEF\xBB\xBF/',
                '',
                trim((string)$fields[0])
            );

            $phone = trim((string)$fields[1]);

            if ($count === 0 &&
                preg_match(
                    '/^(event[_ ]?id|id[_ ]?eveniment)$/i',
                    $event
                ) &&
                preg_match(
                    '/^(phone|telefon|number)$/i',
                    $phone
                )) {
                continue;
            }

            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $event)) {
                throw new RuntimeException(
                    "Record $record: invalid Event ID"
                );
            }

            if (
                preg_match('/^\+373([0-9]{8})$/D', $phone, $m) ||
                preg_match('/^373([0-9]{8})$/D', $phone, $m)
            ) {
                $phone = '0' . $m[1];
            }

            // Accept original CSV dial prefix 992 without stripping it.
            if (!preg_match('/^(?:0[0-9]{8}|9920[0-9]{8})$/D', $phone)) {
                throw new RuntimeException(
                    "Record $record: invalid Moldova phone"
                );
            }

            $sourceRow = $source . '#' . $record;

            if (strlen($sourceRow) > 190) {
                throw new RuntimeException(
                    "Record $record: source key too long"
                );
            }

            $rows[] = [
                'record' => $record,
                'event' => $event,
                'phone' => $phone
            ];

            $count++;

            if ($count > 100000) {
                throw new RuntimeException(
                    'CSV exceeds 100000 Jobs'
                );
            }
        }

        if ($count === 0) {
            throw new RuntimeException(
                'No valid Jobs in CSV'
            );
        }

        return $rows;

    } finally {
        fclose($fp);
    }
}
