<?php
// DIALUP_QUEUE_SOURCE_CRYPTO_V01
// Compatible with PHP 7.4.
// No logging of FTP URLs or credentials.

function dialupQueueSourceParseUri(string $uri): array
{
    if ($uri === '' ||
        strlen($uri) > 2048 ||
        preg_match('/[\x00-\x20\x7f]/', $uri)) {
        throw new InvalidArgumentException(
            'Invalid FTP URI format'
        );
    }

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

    if (!is_array($parts) ||
        strtolower((string)($parts['scheme'] ?? '')) !== 'ftp' ||
        empty($parts['host']) ||
        !isset($parts['user'], $parts['pass'], $parts['path']) ||
        $parts['user'] === '' ||
        $parts['pass'] === '' ||
        isset($parts['query']) ||
        isset($parts['fragment'])) {
        throw new InvalidArgumentException(
            'Expected complete ftp:// URI with credentials and CSV path'
        );
    }

    $host = strtolower((string)$parts['host']);
    $user = rawurldecode((string)$parts['user']);
    $password = rawurldecode((string)$parts['pass']);
    $path = rawurldecode((string)$parts['path']);
    $port = (int)($parts['port'] ?? 21);

    if (!preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/D', $host) ||
        $port < 1 ||
        $port > 65535 ||
        $user === '' ||
        $password === '' ||
        preg_match('/[\x00-\x1f\x7f]/', $user . $password . $path) ||
        strpos($path, '\\') !== false ||
        substr($path, 0, 1) !== '/') {
        throw new InvalidArgumentException(
            'Invalid FTP URI components'
        );
    }

    foreach (explode('/', $path) as $segment) {
        if ($segment === '.' || $segment === '..') {
            throw new InvalidArgumentException(
                'Relative FTP paths are not allowed'
            );
        }
    }

    // Folder must end with DU_GR_<queue_id>/.
    if (!preg_match(
        '~(?:^|/)DU_GR_([0-9]{2,10})/$~D',
        $path,
        $folderMatch
    )) {
        throw new InvalidArgumentException(
            'FTP folder must end with DU_GR_<queue_id>/'
        );
    }

    $folderQueueId = (int)$folderMatch[1];

    if ($folderQueueId <= 0) {
        throw new InvalidArgumentException(
            'Invalid FTP folder queue'
        );
    }
    $display = 'ftp://' .
        rawurlencode($user) .
        ':********@' .
        $host .
        (isset($parts['port']) ? ':' . $port : '') .
        $parts['path'];

    if (strlen($display) > 255) {
        throw new InvalidArgumentException(
            'FTP display address exceeds 255 characters'
        );
    }

    return [
        'host' => $host,
        'port' => $port,
        'username' => $user,
        'password' => $password,
        'path' => $path,
        'normalized_uri' => $uri,
        'folder_queue_id' => $folderQueueId,
        'display' => $display
    ];
}

function dialupQueueSourceReadKey(string $keyFile): string
{
    $key = @file_get_contents($keyFile);

    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException(
            'FTP encryption key unavailable'
        );
    }

    return $key;
}

function dialupQueueSourceEncrypt(
    string $uri,
    int $queueId,
    string $keyFile
): string {
    if ($queueId <= 0) {
        throw new InvalidArgumentException('Invalid queue');
    }

    $parsed = dialupQueueSourceParseUri($uri);
    if ($parsed["folder_queue_id"] !== $queueId) {
        throw new InvalidArgumentException("FTP folder queue mismatch");
    }

    $uri = $parsed['normalized_uri'];

    $key = dialupQueueSourceReadKey($keyFile);
    $iv = random_bytes(12);
    $tag = '';

    $aad = 'dialup-ftp-source:queue:' . $queueId;

    $cipher = openssl_encrypt(
        $uri,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad,
        16
    );

    if (!is_string($cipher) || strlen($tag) !== 16) {
        throw new RuntimeException('FTP encryption failed');
    }

    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function dialupQueueSourceDecrypt(
    string $stored,
    int $queueId,
    string $keyFile
): string {
    if ($queueId <= 0 ||
        substr($stored, 0, 3) !== 'v1:') {
        throw new RuntimeException('Invalid encrypted FTP source');
    }

    $binary = base64_decode(substr($stored, 3), true);

    if (!is_string($binary) || strlen($binary) <= 28) {
        throw new RuntimeException('Invalid encrypted FTP data');
    }

    $iv = substr($binary, 0, 12);
    $tag = substr($binary, 12, 16);
    $cipher = substr($binary, 28);

    $key = dialupQueueSourceReadKey($keyFile);
    $aad = 'dialup-ftp-source:queue:' . $queueId;

    $uri = openssl_decrypt(
        $cipher,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad
    );

    if (!is_string($uri)) {
        throw new RuntimeException(
            'FTP source decryption or authentication failed'
        );
    }

    $parsed = dialupQueueSourceParseUri($uri);
    if ($parsed["folder_queue_id"] !== $queueId) {
        throw new RuntimeException("FTP folder queue mismatch");
    }

    return $uri;
}
