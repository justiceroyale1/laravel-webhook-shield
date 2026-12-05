<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Date;

final readonly class DatabaseTimestamp
{
    public const string FORMAT = 'Y-m-d H:i:s';

    private function __construct() {}

    public static function now(): DateTimeImmutable
    {
        return Date::now('UTC')->toDateTimeImmutable();
    }

    public static function nowString(): string
    {
        return self::now()->format(self::FORMAT);
    }

    public static function format(?DateTimeInterface $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format(self::FORMAT);
    }

    public static function parse(mixed $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone($utc);
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone($utc);
        }

        return new DateTimeImmutable((string) $value, $utc);
    }

    public static function parseNullable(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : self::parse($value);
    }
}
