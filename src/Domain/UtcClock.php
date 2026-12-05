<?php

declare(strict_types=1);

namespace WebhookShield\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final readonly class UtcClock
{
    private function __construct() {}

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function from(DateTimeInterface $date): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new DateTimeZone('UTC'));
    }

    public static function resolve(?DateTimeInterface $date = null): DateTimeImmutable
    {
        return $date === null ? self::now() : self::from($date);
    }
}
