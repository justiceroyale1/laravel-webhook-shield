<?php

use WebhookShield\Application\Policies\RetryPolicy;

describe('fromConfig', function () {
    test('creates a retry policy from integer backoff values', function () {
        $policy = RetryPolicy::fromConfig([10, 30, 60]);

        expect($policy)->toBeInstanceOf(RetryPolicy::class);
    });

    test('accepts numeric strings as backoff values', function () {
        $policy = RetryPolicy::fromConfig(['10', '30', '60']);

        expect($policy)->toBeInstanceOf(RetryPolicy::class);
    });

    test('accepts zero as a backoff value', function () {
        $policy = RetryPolicy::fromConfig([0, 10, 30], 0.0);

        expect($policy->delayForAttempt(1))->toBe(0);
    });

    test('rejects an empty configuration', function () {
        RetryPolicy::fromConfig([]);
    })->throws(
        InvalidArgumentException::class,
        'webhook-shield.backoff_seconds must be a non-empty array.'
    );

    test('rejects non-array configuration', function (mixed $configured) {
        RetryPolicy::fromConfig($configured);
    })->with([
        'null' => [null],
        'string' => ['10,20,30'],
        'integer' => [10],
        'boolean' => [true],
    ])->throws(
        InvalidArgumentException::class,
        'webhook-shield.backoff_seconds must be a non-empty array.'
    );

    test('rejects invalid backoff values', function (mixed $delay) {
        RetryPolicy::fromConfig([$delay]);
    })->with([
        'negative integer' => [-10],
        'negative numeric string' => ['-10'],
        'decimal' => [1.5],
        'decimal string' => ['1.5'],
        'alphabetic string' => ['invalid'],
        'empty string' => [''],
        'null' => [null],
    ])->throws(
        InvalidArgumentException::class,
        'Backoff values must be non-negative integers.'
    );

    test('rejects jitter percentages below zero', function () {
        RetryPolicy::fromConfig([10, 20], -0.1);
    })->throws(
        InvalidArgumentException::class,
        'Jitter percent must be between 0.0 and 1.0.'
    );

    test('rejects jitter percentages above one', function () {
        RetryPolicy::fromConfig([10, 20], 1.1);
    })->throws(
        InvalidArgumentException::class,
        'Jitter percent must be between 0.0 and 1.0.'
    );

    test('rejects backoff values exceeding the maximum supported integer', function (string $delay) {
        RetryPolicy::fromConfig([$delay]);
    })->with([
        'integer overflow' => [
            '999999999999999999999999999999999999',
        ],
        'maximum integer plus one' => [
            (string) PHP_INT_MAX.'0',
        ],
    ])->throws(
        InvalidArgumentException::class,
        'Backoff value exceeds the maximum supported integer.'
    );

    test('accepts the maximum supported integer as a backoff value', function () {
        $policy = RetryPolicy::fromConfig([PHP_INT_MAX], 0.0);

        expect($policy->delayForAttempt(1))->toBe(PHP_INT_MAX);
    });

});

describe('delayForAttempt', function () {
    test('returns the configured delay for each attempt', function (
        int $attempt,
        int $expectedDelay
    ) {
        $policy = RetryPolicy::fromConfig([10, 30, 60], 0.0);

        expect($policy->delayForAttempt($attempt))->toBe($expectedDelay);
    })->with([
        'first attempt' => [1, 10],
        'second attempt' => [2, 30],
        'third attempt' => [3, 60],
    ]);

    test('reuses the last configured delay for subsequent attempts', function () {
        $policy = RetryPolicy::fromConfig([10, 30, 60], 0.0);

        expect($policy->delayForAttempt(4))->toBe(60)
            ->and($policy->delayForAttempt(5))->toBe(60)
            ->and($policy->delayForAttempt(10))->toBe(60);
    });

    test('uses the first configured delay for zero or negative attempt numbers', function () {
        $policy = RetryPolicy::fromConfig([10, 30, 60], 0.0);

        expect($policy->delayForAttempt(0))->toBe(10)
            ->and($policy->delayForAttempt(-1))->toBe(10);
    });

    test('returns zero for a zero backoff delay', function () {
        $policy = RetryPolicy::fromConfig([0, 30], 0.0);

        expect($policy->delayForAttempt(1))->toBe(0)
            ->and($policy->delayForAttempt(2))->toBe(30);
    });

    test('returns the configured delay when jitter is disabled', function () {
        $policy = RetryPolicy::fromConfig([10, 30, 60], 0.0);

        expect($policy->delayForAttempt(1))->toBe(10)
            ->and($policy->delayForAttempt(2))->toBe(30)
            ->and($policy->delayForAttempt(3))->toBe(60);
    });
});

describe('jitter', function () {
    test('keeps the delay within the configured jitter range', function () {
        $policy = RetryPolicy::fromConfig([100], 0.2);

        foreach (range(1, 100) as $attempt) {
            $delay = $policy->delayForAttempt(1);

            expect($delay)->toBeGreaterThanOrEqual(80)
                ->toBeLessThanOrEqual(120);
        }
    });

    test('never returns a delay below one second for positive backoff', function () {
        $policy = RetryPolicy::fromConfig([1], 1.0);

        foreach (range(1, 100) as $attempt) {
            expect($policy->delayForAttempt(1))
                ->toBeGreaterThanOrEqual(1);
        }
    });

    test('returns the base delay when the calculated jitter spread is zero', function () {
        $policy = RetryPolicy::fromConfig([1], 0.2);

        expect($policy->delayForAttempt(1))->toBe(1);
    });
});
