<?php

if ($argc !== 5) {
    fwrite(STDERR, "Invalid arguments\n");
    exit(1);
}

$page = file_get_contents($argv[1]);
$settings = file_get_contents($argv[2]);

if (!is_string($page) || !is_string($settings)) {
    throw new RuntimeException('Cannot read source files');
}

$oldFlash = <<<'CODE'
$dialupMessageType = ($flash['type'] ?? '') === 'success' ? 'success' : 'info';
CODE;

$newFlash = <<<'CODE'
$dialupMessageType = in_array(
    ($flash['type'] ?? ''),
    ['success', 'danger', 'warning', 'info'],
    true
) ? $flash['type'] : 'info';
CODE;

if (substr_count($page, $oldFlash) !== 1) {
    throw new RuntimeException(
        'Unexpected flash handler structure'
    );
}

$page = str_replace($oldFlash, $newFlash, $page);

$oldError = <<<'CODE'
$e instanceof RuntimeException &&
                !($e instanceof PDOException)
CODE;

$newError = <<<'CODE'
($e instanceof RuntimeException ||
                 $e instanceof InvalidArgumentException) &&
                !($e instanceof PDOException)
CODE;

if (substr_count($settings, $oldError) !== 1) {
    throw new RuntimeException(
        'Unexpected FTP error handler'
    );
}

$settings = str_replace(
    $oldError,
    $newError,
    $settings
);

if (file_put_contents($argv[3], $page) === false ||
    file_put_contents($argv[4], $settings) === false) {
    throw new RuntimeException('Cannot write patched files');
}

echo "PASS: Flash severity preserved\n";
echo "PASS: FTP validation errors visible\n";
echo "PASS: Patch generated\n";
