<?php

use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;

describe('drainLockKeyFor', function () {
    test('generates a drain lock key using the configured prefix', function () {
        config()->set('webhook-shield.buffer.prefix', 'webhook-shield-test');

        expect(RedisStreamIngestBuffer::drainLockKeyFor('stripe'))
            ->toBe('webhook-shield-test:{stripe}:drain_lock');
    });

    test('generates a drain lock key using a custom prefix', function () {
        expect(RedisStreamIngestBuffer::drainLockKeyFor(
            source: 'stripe',
            prefix: 'custom-prefix',
        ))->toBe('custom-prefix:{stripe}:drain_lock');
    });

    test('removes curly braces from the source before generating the key', function () {
        expect(RedisStreamIngestBuffer::drainLockKeyFor(
            source: '{stripe}',
            prefix: 'webhook-shield-test',
        ))->toBe('webhook-shield-test:{stripe}:drain_lock');
    });
});
