
<?php

use WebhookShield\Domain\UtcClock;

test('it returns the current time in UTC', function () {
    $now = UtcClock::now();

    expect($now)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($now->getTimezone()->getName())->toBe('UTC');
});

test('it converts a date to UTC', function () {
    $date = new DateTimeImmutable(
        '2026-12-10 12:00:00',
        new DateTimeZone('Africa/Lagos')
    );

    $utc = UtcClock::from($date);

    expect($utc)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($utc->getTimezone()->getName())->toBe('UTC')
        ->and($utc->format('Y-m-d H:i:s'))->toBe('2026-12-10 11:00:00');
});

test('it accepts mutable DateTime instances without modifying the original', function () {
    $date = new DateTime(
        '2026-12-10 12:00:00',
        new DateTimeZone('Africa/Lagos')
    );

    $originalTimezone = $date->getTimezone()->getName();
    $originalValue = $date->format('Y-m-d H:i:s');

    $utc = UtcClock::from($date);

    expect($utc)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($utc->getTimezone()->getName())->toBe('UTC')
        ->and($utc->format('Y-m-d H:i:s'))->toBe('2026-12-10 11:00:00')
        ->and($date->getTimezone()->getName())->toBe($originalTimezone)
        ->and($date->format('Y-m-d H:i:s'))->toBe($originalValue);
});

test('it preserves the instant when converting an already UTC date', function () {
    $date = new DateTimeImmutable(
        '2026-12-10 12:00:00',
        new DateTimeZone('UTC')
    );

    $utc = UtcClock::from($date);

    expect($utc->format('U'))->toBe($date->format('U'))
        ->and($utc->getTimezone()->getName())->toBe('UTC');
});

test('it resolves the current time when no date is provided', function () {
    $before = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $resolved = UtcClock::resolve();

    $after = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    expect($resolved)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($resolved->getTimezone()->getName())->toBe('UTC')
        ->and($resolved->getTimestamp())->toBeGreaterThanOrEqual($before->getTimestamp())
        ->and($resolved->getTimestamp())->toBeLessThanOrEqual($after->getTimestamp());
});

test('it resolves a supplied date to UTC', function () {
    $date = new DateTimeImmutable(
        '2026-12-10 12:00:00',
        new DateTimeZone('Africa/Lagos')
    );

    $resolved = UtcClock::resolve($date);

    expect($resolved)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($resolved->getTimezone()->getName())->toBe('UTC')
        ->and($resolved->format('Y-m-d H:i:s'))->toBe('2026-12-10 11:00:00');
});
