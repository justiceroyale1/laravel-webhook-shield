
<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;

afterEach(function () {
    Date::setTestNow();
});

test('returns the current timestamp in UTC', function () {
    Date::setTestNow(
        CarbonImmutable::parse('2026-12-11 10:30:00', 'Africa/Lagos')
    );

    $timestamp = DatabaseTimestamp::now();

    expect($timestamp)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($timestamp->getTimezone()->getName())->toBe('UTC')
        ->and($timestamp->format('Y-m-d H:i:s'))->toBe('2026-12-11 09:30:00');
});

test('returns the current timestamp as a formatted UTC string', function () {
    Date::setTestNow(
        CarbonImmutable::parse('2026-12-11 10:30:00', 'Africa/Lagos')
    );

    expect(DatabaseTimestamp::nowString())
        ->toBe('2026-12-11 09:30:00');
});

test('formats a datetime as a UTC string', function () {
    $date = new DateTimeImmutable(
        '2026-12-11 10:30:00',
        new DateTimeZone('Africa/Lagos')
    );

    expect(DatabaseTimestamp::format($date))
        ->toBe('2026-12-11 09:30:00');
});

test('returns null when formatting a null datetime', function () {
    expect(DatabaseTimestamp::format(null))->toBeNull();
});

test('formats a mutable datetime as a UTC string', function () {
    $date = new DateTime(
        '2026-12-11 10:30:00',
        new DateTimeZone('Africa/Lagos')
    );

    expect(DatabaseTimestamp::format($date))
        ->toBe('2026-12-11 09:30:00');
});

test('parses an immutable datetime and converts it to UTC', function () {
    $date = new DateTimeImmutable(
        '2026-12-11 10:30:00',
        new DateTimeZone('Africa/Lagos')
    );

    $result = DatabaseTimestamp::parse($date);

    expect($result)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($result->getTimezone()->getName())->toBe('UTC')
        ->and($result->format('Y-m-d H:i:s'))->toBe('2026-12-11 09:30:00');
});

test('parses a mutable datetime and converts it to UTC', function () {
    $date = new DateTime(
        '2026-12-11 10:30:00',
        new DateTimeZone('Africa/Lagos')
    );

    $result = DatabaseTimestamp::parse($date);

    expect($result)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($result->getTimezone()->getName())->toBe('UTC')
        ->and($result->format('Y-m-d H:i:s'))->toBe('2026-12-11 09:30:00');
});

test('parses a datetime string using UTC as the default timezone', function () {
    $result = DatabaseTimestamp::parse('2026-12-11 10:30:00');

    expect($result)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($result->getTimezone()->getName())->toBe('UTC')
        ->and($result->format('Y-m-d H:i:s'))->toBe('2026-12-11 10:30:00');
});

test('parses a nullable datetime value', function () {
    $result = DatabaseTimestamp::parseNullable('2026-12-11 10:30:00');

    assert($result !== null);

    expect($result)
        ->toBeInstanceOf(DateTimeImmutable::class)
        ->and($result->getTimezone()->getName())->toBe('UTC');
});

test('returns null when parsing a null datetime value', function () {
    expect(DatabaseTimestamp::parseNullable(null))->toBeNull();
});
