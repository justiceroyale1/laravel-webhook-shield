<?php

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use WebhookShield\Application\DTOs\BufferIngestionResult;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;
use WebhookShield\Infrastructure\Queue\DrainWebhookStreamJob;

beforeEach(function () {
    Queue::fake();

    config()->set('webhook-shield.redis.connection', 'default');
    config()->set('webhook-shield.buffer.consumer', 'queue');
    config()->set('webhook-shield.buffer.prefix', 'webhook-shield-test');
    config()->set('webhook-shield.buffer.idempotency_ttl', 86400);
    config()->set('webhook-shield.buffer.max_stream_length', 100000);

    Redis::connection('default')->flushdb();
});

afterEach(function () {
    Redis::connection('default')->flushdb();
});

function makeTestEnvelope(
    string $source = 'stripe',
    string $idempotencyKey = 'evt_123',
    string $eventId = 'uuid-1111-2222',
    string $eventType = 'payment_intent.succeeded',
    string $payload = '{"amount":5000}',
): WebhookEnvelope {
    return new WebhookEnvelope(
        eventId: $eventId,
        source: $source,
        eventType: $eventType,
        idempotencyKey: $idempotencyKey,
        payload: $payload,
    );
}

test('ingests a new webhook event into the provider-sharded stream and sets an idempotency lock', function () {
    $buffer = new RedisStreamIngestBuffer;

    $envelope = makeTestEnvelope(
        source: 'stripe',
        idempotencyKey: 'evt_123',
        eventId: 'uuid-1111-2222',
        eventType: 'payment_intent.succeeded',
        payload: '{"amount":5000}',
    );

    $result = $buffer->push($envelope);

    expect($result)->toBeInstanceOf(BufferIngestionResult::class)
        ->and($result->accepted)->toBeTrue()
        ->and($result->isDuplicate())->toBeFalse()
        ->and($result->eventId)->toBe('uuid-1111-2222')
        ->and($result->streamId)->not->toBeNull();

    $redis = Redis::connection('default');

    // Verify idempotency key and TTL
    $idemKey = 'webhook-shield-test:{stripe}:idem:evt_123';
    expect($redis->get($idemKey))->toBe('uuid-1111-2222')
        ->and($redis->ttl($idemKey))->toBeGreaterThan(86300);

    // Verify stream entry contents
    $streamKey = RedisStreamIngestBuffer::streamKeyFor('stripe');
    expect($streamKey)->toBe('webhook-shield-test:{stripe}:stream');

    $entries = $redis->xrange($streamKey, '-', '+');
    expect($entries)->toHaveCount(1);

    $entry = reset($entries);
    expect($entry['event_id'])->toBe('uuid-1111-2222')
        ->and($entry['source'])->toBe('stripe')
        ->and($entry['event_type'])->toBe('payment_intent.succeeded')
        ->and($entry['idempotency_key'])->toBe('evt_123')
        ->and($entry['payload'])->toBe('{"amount":5000}')
        ->and(json_decode($entry['headers'], true))->toBe($envelope->headers);

});

test('rejects duplicate events and returns the original event id without writing to the stream', function () {
    $buffer = new RedisStreamIngestBuffer;

    $first = $buffer->push(makeTestEnvelope(
        source: 'stripe',
        idempotencyKey: 'evt_dup_001',
        eventId: 'uuid-original',
        eventType: 'payment',
        payload: '{"attempt":1}',
    ));

    $second = $buffer->push(makeTestEnvelope(
        source: 'stripe',
        idempotencyKey: 'evt_dup_001',
        eventId: 'uuid-retry-different',
        eventType: 'payment',
        payload: '{"attempt":2}',
    ));

    expect($first->accepted)->toBeTrue()
        ->and($second->accepted)->toBeFalse()
        ->and($second->isDuplicate())->toBeTrue()
        ->and($second->eventId)->toBe('uuid-original')
        ->and($second->streamId)->toBeNull();

    // Ensure only one message was added to the stream
    $streamKey = RedisStreamIngestBuffer::streamKeyFor('stripe');
    expect(Redis::connection('default')->xlen($streamKey))->toBe(1);
});

test('isolates idempotency keys and streams across different providers', function () {
    $buffer = new RedisStreamIngestBuffer;

    // Same external event ID ('evt_100'), but from two different providers
    $stripeResult = $buffer->push(makeTestEnvelope(
        source: 'stripe',
        idempotencyKey: 'evt_100',
        eventId: 'uuid-stripe',
    ));

    $githubResult = $buffer->push(makeTestEnvelope(
        source: 'github',
        idempotencyKey: 'evt_100',
        eventId: 'uuid-github',
        eventType: 'push',
    ));

    expect($stripeResult->accepted)->toBeTrue()
        ->and($githubResult->accepted)->toBeTrue();

    $redis = Redis::connection('default');
    expect($redis->xlen('webhook-shield-test:{stripe}:stream'))->toBe(1)
        ->and($redis->xlen('webhook-shield-test:{github}:stream'))->toBe(1);
});

test('sanitizes curly braces in provider names to preserve Redis Cluster hash tags', function () {
    expect(RedisStreamIngestBuffer::streamKeyFor('{malicious}stripe'))
        ->toBe('webhook-shield-test:{maliciousstripe}:stream');

    $buffer = new RedisStreamIngestBuffer;
    $buffer->push(makeTestEnvelope(
        source: '{malicious}stripe',
        idempotencyKey: 'evt_999',
        eventId: 'uuid-999',
    ));

    $redis = Redis::connection('default');
    expect($redis->exists('webhook-shield-test:{maliciousstripe}:idem:evt_999'))->toBe(1)
        ->and($redis->exists('webhook-shield-test:{maliciousstripe}:stream'))->toBe(1);
});

test('respects custom TTL overrides and configured default TTL', function () {
    config()->set('webhook-shield.buffer.idempotency_ttl', 3600);
    $buffer = new RedisStreamIngestBuffer;

    // Uses config default (3600s)
    $buffer->push(makeTestEnvelope(
        source: 'stripe',
        idempotencyKey: 'evt_default_ttl',
        eventId: 'uuid-1',
    ));

    // Uses explicit override (120s)
    $buffer->push(
        envelope: makeTestEnvelope(
            source: 'stripe',
            idempotencyKey: 'evt_custom_ttl',
            eventId: 'uuid-2',
        ),
        ttlSeconds: 120,
    );

    $redis = Redis::connection('default');

    $defaultTtl = $redis->ttl('webhook-shield-test:{stripe}:idem:evt_default_ttl');
    $customTtl = $redis->ttl('webhook-shield-test:{stripe}:idem:evt_custom_ttl');

    expect($defaultTtl)->toBeGreaterThan(3500)->toBeLessThanOrEqual(3600)
        ->and($customTtl)->toBeGreaterThan(100)->toBeLessThanOrEqual(120);
});

test('accepts an event again after its idempotency key expires', function () {
    $buffer = new RedisStreamIngestBuffer;

    $first = $buffer->push(
        envelope: makeTestEnvelope(
            source: 'stripe',
            idempotencyKey: 'evt_expiring',
            eventId: 'uuid-first',
            payload: '{"v":1}',
        ),
        ttlSeconds: 1,
    );
    expect($first->accepted)->toBeTrue();

    // Wait for the 1-second TTL to expire
    sleep(2);

    $second = $buffer->push(
        envelope: makeTestEnvelope(
            source: 'stripe',
            idempotencyKey: 'evt_expiring',
            eventId: 'uuid-second',
            payload: '{"v":2}',
        ),
        ttlSeconds: 60,
    );
    expect($second->accepted)->toBeTrue()
        ->and($second->eventId)->toBe('uuid-second');

    $streamKey = RedisStreamIngestBuffer::streamKeyFor('stripe');
    expect(Redis::connection('default')->xlen($streamKey))->toBe(2);
});

test('caps stream growth approximately according to max_stream_length', function () {
    config()->set('webhook-shield.buffer.max_stream_length', 100);
    $buffer = new RedisStreamIngestBuffer;

    for ($i = 1; $i <= 500; $i++) {
        $buffer->push(makeTestEnvelope(
            source: 'stripe',
            idempotencyKey: "evt_{$i}",
            eventId: "uuid-{$i}",
            payload: '{"index":'.$i.'}',
        ));
    }

    $streamKey = RedisStreamIngestBuffer::streamKeyFor('stripe');
    $length = Redis::connection('default')->xlen($streamKey);

    expect($length)->toBeLessThan(300)
        ->and($length)->toBeGreaterThanOrEqual(100);
});

test('dispatches one drain and one follow-up during a burst in queue consumer mode', function () {
    config()->set('webhook-shield.buffer.consumer', 'queue');
    $buffer = new RedisStreamIngestBuffer;

    // Push 5 distinct events within the same 1-second debounce window
    for ($i = 1; $i <= 5; $i++) {
        $buffer->push(makeTestEnvelope(
            source: 'stripe',
            idempotencyKey: "evt_burst_{$i}",
            eventId: "uuid-burst-{$i}",
            payload: '{"i":'.$i.'}',
        ));
    }

    // Flush ->afterResponse() callbacks just as Laravel's HTTP kernel does
    app()->terminate();

    // One drain straight away, and one follow-up for the events that arrived after it started
    Queue::assertPushed(DrainWebhookStreamJob::class, 2);
    Queue::assertPushed(DrainWebhookStreamJob::class, fn (DrainWebhookStreamJob $job) => $job->source === 'stripe');
});

test('does not dispatch DrainWebhookStreamJob when consumer mode is set to daemon', function () {
    config()->set('webhook-shield.buffer.consumer', 'daemon');
    $buffer = new RedisStreamIngestBuffer;

    $buffer->push(makeTestEnvelope(
        source: 'stripe',
        idempotencyKey: 'evt_daemon_1',
        eventId: 'uuid-daemon-1',
    ));

    Queue::assertNothingPushed();
});
