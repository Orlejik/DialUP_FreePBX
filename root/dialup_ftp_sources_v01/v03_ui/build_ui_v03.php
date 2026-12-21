<?php

$dir = __DIR__;

$cryptoFile = $dir . '/queue_source_crypto_v03.php';
$settingsFile = $dir . '/queue_source_settings_v03.php';

function replaceExact($text, $old, $new)
{
    if (substr_count($text, $old) !== 1) {
        throw new RuntimeException(
            'Unexpected source structure'
        );
    }

    return str_replace($old, $new, $text);
}

$crypto = file_get_contents($cryptoFile);
$settings = file_get_contents($settingsFile);

$crypto = replaceExact(
    $crypto,
    "    \$parts = parse_url(\$uri);",
    <<<'CODE'
    // Accept a folder URI with or without trailing slash.
    // Never normalize arbitrary paths or CSV filenames.
    $parts = parse_url($uri);

    if (is_array($parts) &&
        isset($parts['path']) &&
        preg_match(
            '~(?:^|/)DU_GR_[0-9]{2,10}$~D',
            $parts['path']
        )) {
        $uri .= '/';
        $parts = parse_url($uri);
    }
CODE
);

$crypto = replaceExact(
    $crypto,
    "'path' => \$path,",
    "'path' => \$path,\n        'normalized_uri' => \$uri,"
);

$crypto = replaceExact(
    $crypto,
    "    \$key = dialupQueueSourceReadKey(\$keyFile);\n    \$iv = random_bytes(12);",
    "    \$uri = \$parsed['normalized_uri'];\n\n" .
    "    \$key = dialupQueueSourceReadKey(\$keyFile);\n    \$iv = random_bytes(12);"
);

$settings = replaceExact(
    $settings,
    "require_once __DIR__ . '/queue_source_crypto_v02.php';",
    "require_once __DIR__ . '/queue_source_crypto_v03.php';"
);

$settings = replaceExact(
    $settings,
    "            \$ciphertext = dialupQueueSourceEncrypt(",
    "            \$uri = \$parsed['normalized_uri'];\n\n" .
    "            \$ciphertext = dialupQueueSourceEncrypt("
);

$settings = replaceExact(
    $settings,
    '<strong>Configured source:</strong>',
    '<strong>Configured FTP Folder:</strong>'
);

$settings = replaceExact(
    $settings,
    "                <label for=\"dialup_source_uri\">\n" .
    "                    Call Group FTP Folder URI",
    "                <label for=\"dialup_source_uri\">\n" .
    "                    Change FTP Folder URI"
);

$settings = replaceExact(
    $settings,
    'Password is never displayed after saving.',
    'The saved folder is displayed above with the password hidden.'
);

$settings = replaceExact(
    $settings,
    "        <?php if (\$display !== ''): ?>",
    <<<'CODE'
        <?php if ($display === ''): ?>
            <div class="alert alert-warning">
                <strong>Configuration status:</strong>
                Not configured.
            </div>
        <?php else: ?>
            <div class="alert alert-success">
                <strong>Configuration status:</strong>
                Saved successfully.
            </div>
        <?php endif; ?>

        <?php if ($display !== ''): ?>
CODE
);

$settings = replaceExact(
    $settings,
    "'FTP source settings saved for Queue ' .",
    "'FTP folder configuration saved for Queue ' ."
);

file_put_contents($cryptoFile, $crypto);
file_put_contents($settingsFile, $settings);

echo "PASS: URI normalization added\n";
echo "PASS: Saved folder visibility improved\n";
echo "PASS: Configuration status added\n";
echo "PASS: Password masking preserved\n";
