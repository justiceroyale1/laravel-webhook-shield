
<?php

use WebhookShield\Application\Policies\RateLimitPolicy;

describe('RateLimitPolicy', function () {
    test('parses a rate limit expressed in seconds', function () {
        $policy = RateLimitPolicy::parse('10/second');

        expect($policy->limit)->toBe(10)
            ->and($policy->decaySeconds)->toBe(1);
    });

    test('parses a rate limit expressed in minutes', function () {
        $policy = RateLimitPolicy::parse('20/minute');

        expect($policy->limit)->toBe(20)
            ->and($policy->decaySeconds)->toBe(60);
    });

    test('parses a rate limit expressed in hours', function () {
        $policy = RateLimitPolicy::parse('100/hour');

        expect($policy->limit)->toBe(100)
            ->and($policy->decaySeconds)->toBe(3600);
    });

    test('supports plural time units', function (string $expression, int $decaySeconds) {
        $policy = RateLimitPolicy::parse($expression);

        expect($policy->decaySeconds)->toBe($decaySeconds);
    })->with([
        ['10/seconds', 1],
        ['20/minutes', 60],
        ['100/hours', 3600],
    ]);

    test('trims whitespace and ignores case', function () {
        $policy = RateLimitPolicy::parse('  10/MINUTES  ');

        expect($policy->limit)->toBe(10)
            ->and($policy->decaySeconds)->toBe(60);
    });

    test('rejects malformed expressions', function (string $expression) {
        RateLimitPolicy::parse($expression);
    })->with([
        'missing limit' => ['/minute'],
        'missing unit' => ['10'],
        'missing separator' => ['10 minute'],
        'invalid separator' => ['10:minute'],
        'unsupported unit' => ['10/day'],
        'decimal limit' => ['1.5/minute'],
        'negative limit' => ['-10/minute'],
        'empty expression' => [''],
    ])->throws(InvalidArgumentException::class);

    test('rejects a zero limit', function () {
        RateLimitPolicy::parse('0/minute');
    })->throws(
        InvalidArgumentException::class,
        'Webhook rate limit must be at least 1.'
    );

    test('provides the unsupported unit in the exception message', function () {
        RateLimitPolicy::parse('10/day');
    })->throws(
        InvalidArgumentException::class,
        'Unsupported webhook rate limit unit: [day].'
    );

    test('rejects rate limits exceeding the maximum supported integer', function (string $expression) {
        RateLimitPolicy::parse($expression);
    })->with([
        'integer overflow' => [
            '999999999999999999999999999999999999/minute',
        ],
        'maximum integer plus one' => [
            (string) PHP_INT_MAX.'0/minute',
        ],
    ])->throws(
        InvalidArgumentException::class,
        'Webhook rate limit exceeds the maximum supported integer.'
    );

    test('accepts the maximum supported integer as a rate limit', function () {
        $policy = RateLimitPolicy::parse(PHP_INT_MAX.'/minute');

        expect($policy->limit)->toBe(PHP_INT_MAX)
            ->and($policy->decaySeconds)->toBe(60);
    });

    test('provides the invalid expression in the exception message', function () {
        RateLimitPolicy::parse('10 minute');
    })->throws(
        InvalidArgumentException::class,
        'Invalid webhook rate limit expression: [10 minute].'
    );
});
