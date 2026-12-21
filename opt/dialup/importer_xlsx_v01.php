<?php
// DIALUP_XLSX_READER_V01
// Reads XLSX content, including XLSX files named .csv.
// No database writes, FTP operations or phone calls.

function dialupV02ZipXmlTemp(
    ZipArchive $zip,
    string $entry,
    int $maxBytes
) {
    $info = $zip->statName($entry);

    if ($info === false || (int)$info['size'] > $maxBytes) {
        throw new RuntimeException(
            'Missing or oversized XLSX component: ' . $entry
        );
    }

    $input = $zip->getStream($entry);
    $output = tmpfile();

    if (!is_resource($input) || !is_resource($output)) {
        throw new RuntimeException('Cannot open XLSX XML component');
    }

    $total = 0;

    try {
        while (!feof($input)) {
            $chunk = fread($input, 65536);

            if ($chunk === false ||
                ($chunk === '' && !feof($input))) {
                throw new RuntimeException('Failed reading XLSX entry');
            }

            $total += strlen($chunk);

            if ($total > $maxBytes ||
                fwrite($output, $chunk) !== strlen($chunk)) {
                throw new RuntimeException(
                    'XLSX component exceeds safe limit'
                );
            }
        }

        rewind($output);
        return $output;

    } catch (Throwable $e) {
        fclose($output);
        throw $e;

    } finally {
        fclose($input);
    }
}

function dialupV02XlsxCellText(
    SimpleXMLElement $cell,
    array $strings
): string {
    if ($cell->xpath('./*[local-name()="f"]')) {
        throw new RuntimeException(
            'Formula cells are not accepted'
        );
    }

    $type = (string)$cell['t'];

    if ($type === 'inlineStr') {
        $parts = $cell->xpath('.//*[local-name()="t"]');
        $text = '';

        foreach ($parts ?: [] as $part) {
            $text .= (string)$part;
        }

        return trim($text);
    }

    $values = $cell->xpath('./*[local-name()="v"]');
    $value = $values ? trim((string)$values[0]) : '';

    if ($type === 's') {
        if (!ctype_digit($value) ||
            !array_key_exists((int)$value, $strings)) {
            throw new RuntimeException(
                'Invalid Excel shared string index'
            );
        }

        return trim($strings[(int)$value]);
    }

    if ($type !== '' &&
        !in_array($type, ['n', 'str', 'b', 'e'], true)) {
        throw new RuntimeException(
            'Unsupported Excel cell type'
        );
    }

    return $value;
}

function dialupV02XlsxRows(
    string $path,
    string $source
): array {
    $zip = new ZipArchive();

    if ($zip->open($path) !== true) {
        throw new RuntimeException(
            'Invalid Excel XLSX ZIP container'
        );
    }

    $sheetTemp = null;
    $stringsTemp = null;
    $reader = null;

    try {
        if ($zip->locateName('xl/workbook.xml') === false ||
            $zip->locateName('xl/worksheets/sheet1.xml') === false) {
            throw new RuntimeException(
                'Not an XLSX workbook with sheet1'
            );
        }

        $strings = [];

        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $stringsTemp = dialupV02ZipXmlTemp(
                $zip,
                'xl/sharedStrings.xml',
                16777216
            );

            $reader = new XMLReader();

            $uri = stream_get_meta_data($stringsTemp)['uri'];

            if (!$reader->open(
                $uri,
                null,
                LIBXML_NONET | LIBXML_COMPACT
            )) {
                throw new RuntimeException(
                    'Cannot parse XLSX shared strings'
                );
            }

            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT ||
                    $reader->localName !== 'si') {
                    continue;
                }

                $outer = $reader->readOuterXML();

                if (strlen($outer) > 65536) {
                    throw new RuntimeException(
                        'Excel shared string too long'
                    );
                }

                $node = simplexml_load_string(
                    $outer,
                    'SimpleXMLElement',
                    LIBXML_NONET
                );

                if ($node === false) {
                    throw new RuntimeException(
                        'Invalid Excel shared string XML'
                    );
                }

                $parts = $node->xpath('.//*[local-name()="t"]');
                $text = '';

                foreach ($parts ?: [] as $part) {
                    $text .= (string)$part;
                }

                $strings[] = $text;

                if (count($strings) > 200000) {
                    throw new RuntimeException(
                        'Too many Excel shared strings'
                    );
                }
            }

            $reader->close();
            $reader = null;

            fclose($stringsTemp);
            $stringsTemp = null;
        }

        $sheetTemp = dialupV02ZipXmlTemp(
            $zip,
            'xl/worksheets/sheet1.xml',
            67108864
        );

        $reader = new XMLReader();

        $uri = stream_get_meta_data($sheetTemp)['uri'];

        if (!$reader->open(
            $uri,
            null,
            LIBXML_NONET | LIBXML_COMPACT
        )) {
            throw new RuntimeException(
                'Cannot parse Excel worksheet'
            );
        }

        $rows = [];
        $seen = 0;

        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT ||
                $reader->localName !== 'row') {
                continue;
            }

            $rowNumber = (int)$reader->getAttribute('r');

            if ($rowNumber < 1 || $rowNumber > 1048576) {
                throw new RuntimeException(
                    'Invalid Excel worksheet row number'
                );
            }

            $outer = $reader->readOuterXML();

            if (strlen($outer) > 262144) {
                throw new RuntimeException(
                    'Excel row too long'
                );
            }

            $node = simplexml_load_string(
                $outer,
                'SimpleXMLElement',
                LIBXML_NONET
            );

            if ($node === false) {
                throw new RuntimeException(
                    'Invalid Excel row XML'
                );
            }

            $values = ['A' => '', 'B' => ''];
            $cells = $node->xpath('./*[local-name()="c"]');

            foreach ($cells ?: [] as $cell) {
                $ref = (string)$cell['r'];

                if (!preg_match(
                    '/^([A-Z]{1,3})([1-9][0-9]*)$/D',
                    $ref,
                    $m
                ) || (int)$m[2] !== $rowNumber) {
                    throw new RuntimeException(
                        'Invalid Excel cell reference at row ' .
                        $rowNumber
                    );
                }

                $value = dialupV02XlsxCellText(
                    $cell,
                    $strings
                );

                if ($m[1] === 'A' || $m[1] === 'B') {
                    $values[$m[1]] = $value;
                } elseif ($value !== '') {
                    throw new RuntimeException(
                        'Unexpected data outside A/B in row ' .
                        $rowNumber
                    );
                }
            }

            $event = trim($values['A']);
            $phone = trim($values['B']);

            if ($event === '' && $phone === '') {
                continue;
            }

            if (!$seen &&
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

            if (!preg_match('/^[0-9]{1,64}$/D', $event)) {
                throw new RuntimeException(
                    'Excel row ' . $rowNumber .
                    ': invalid Event ID'
                );
            }

            if (
                preg_match('/^\+373([0-9]{8})$/D', $phone, $m) ||
                preg_match('/^373([0-9]{8})$/D', $phone, $m)
            ) {
                $phone = '0' . $m[1];
            }

            if (!preg_match('/^0[0-9]{8}$/D', $phone)) {
                throw new RuntimeException(
                    'Excel row ' . $rowNumber .
                    ': invalid phone'
                );
            }

            if (strlen($source . '#' . $rowNumber) > 190) {
                throw new RuntimeException(
                    'Excel source key too long'
                );
            }

            $rows[] = [
                'record' => $rowNumber,
                'event' => $event,
                'phone' => $phone
            ];

            $seen++;

            if ($seen > 100000) {
                throw new RuntimeException(
                    'Excel exceeds 100000 Jobs'
                );
            }
        }

        if (!$rows) {
            throw new RuntimeException(
                'Excel contains no valid Jobs'
            );
        }

        return $rows;

    } finally {
        if ($reader instanceof XMLReader) {
            $reader->close();
        }

        if (is_resource($sheetTemp)) {
            fclose($sheetTemp);
        }

        if (is_resource($stringsTemp)) {
            fclose($stringsTemp);
        }

        $zip->close();
    }
}
