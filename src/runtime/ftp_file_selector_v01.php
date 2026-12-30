<?php
// DIALUP_FTP_FILE_SELECTOR_V01
// PHP 7.4 compatible. No network or database operations.

function dialupFtpToday(): string
{
    return (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y.m.d');
}

function dialupFtpEligibleFile(
    string $folder,
    string $filename,
    int $queueId,
    bool $isManaged,
    string $today
): bool {
    if (!$isManaged || $queueId <= 0) {
        return false;
    }

    if ($folder !== 'DU_GR_' . $queueId) {
        return false;
    }

    if (!preg_match(
        '/^[0-9]{4}\.[0-9]{2}\.[0-9]{2}$/D',
        $today
    )) {
        return false;
    }

    if (!preg_match(
        '/^([0-9]{4}\.[0-9]{2}\.[0-9]{2})_([0-9]{1,40})\.csv$/D',
        $filename,
        $matches
    )) {
        return false;
    }

    if ($matches[1] !== $today) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y.m.d',
        $matches[1],
        new DateTimeZone('Europe/Chisinau')
    );

    return $date instanceof DateTimeImmutable
        && $date->format('Y.m.d') === $today;
}
