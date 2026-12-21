<?php
// PHP 7.4 compatible.

if ($argc !== 3) {
    fwrite(STDERR, "Invalid arguments\n");
    exit(1);
}

$source = file_get_contents($argv[1]);

if (!is_string($source)) {
    throw new RuntimeException('Cannot read importer');
}

$start = strpos(
    $source,
    'function dialupV02CsvRows('
);

$end = strpos(
    $source,
    "\n\$found = 0;",
    $start === false ? 0 : $start
);

if ($start === false ||
    $end === false ||
    $end <= $start) {
    throw new RuntimeException(
        'CSV parser boundaries not found'
    );
}

$parser = "<?php\n" .
    "// Original V02 CSV parser, unchanged.\n\n" .
    substr($source, $start, $end - $start);

if (substr_count(
    $parser,
    'function dialupV02CsvRows('
) !== 1) {
    throw new RuntimeException(
        'CSV parser extraction failed'
    );
}

if (file_put_contents($argv[2], $parser) === false) {
    throw new RuntimeException(
        'Cannot write CSV parser'
    );
}

echo "PASS: Original CSV parser extracted\n";
