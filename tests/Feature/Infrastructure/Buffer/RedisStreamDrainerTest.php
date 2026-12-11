<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    config()->set('webhook-shield.redis.connection', 'default');
    config()->set('webhook-shield.buffer.consumer', 'daemon');
    config()->set('webhook-shield.buffer.prefix', 'webhook-shield-test');
    config()->set('webhook-shield.buffer.consumer_group', 'webhook-shield-test-consumers');

    Redis::connection('default')->flushdb();
});

afterEach(function () {
    Redis::connection('default')->flushdb();
});

test('returns zero when the stream has no messages', function () {
    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(0);

    expect(DB::table('webhook_shield_events')->count())->toBe(0);

    Queue::assertNothingPushed();
});

test('drains messages across multiple batches', function () {
    $buffer = new RedisStreamIngestBuffer;

    foreach (range(1, 3) as $number) {
        $buffer->push(new WebhookEnvelope(
            eventId: sprintf('11111111-1111-1111-1111-%012d', $number),
            source: 'stripe',
            eventType: 'payment_intent.succeeded',
            idempotencyKey: "evt_{$number}",
            payload: json_encode(['id' => "evt_{$number}"], JSON_THROW_ON_ERROR),
        ));
    }

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain(
        source: 'stripe',
        batchSize: 1,
        maxBatches: 3,
    ))->toBe(3);

    expect(DB::table('webhook_shield_events')->count())->toBe(3);

    Queue::assertPushed(ProcessWebhookJob::class, 3);
});

test('does not exceed the configured maximum number of batches', function () {
    $buffer = new RedisStreamIngestBuffer;

    foreach (range(1, 3) as $number) {
        $buffer->push(new WebhookEnvelope(
            eventId: sprintf('22222222-2222-2222-2222-%012d', $number),
            source: 'stripe',
            eventType: 'payment_intent.succeeded',
            idempotencyKey: "evt_{$number}",
            payload: '{"id":"test"}',
        ));
    }

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain(
        source: 'stripe',
        batchSize: 1,
        maxBatches: 2,
    ))->toBe(2);

    expect(DB::table('webhook_shield_events')->count())->toBe(2);

    Queue::assertPushed(ProcessWebhookJob::class, 2);
});

test('does not read messages when maximum batches is zero', function () {
    $buffer = new RedisStreamIngestBuffer;

    $buffer->push(new WebhookEnvelope(
        eventId: '33333333-3333-3333-3333-333333333333',
        source: 'stripe',
        eventType: 'payment_intent.succeeded',
        idempotencyKey: 'evt_1',
        payload: '{"id":"evt_1"}',
    ));

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain(
        source: 'stripe',
        maxBatches: 0,
    ))->toBe(0);

    expect(DB::table('webhook_shield_events')->count())->toBe(0);

    Queue::assertNothingPushed();
});

test('supports blocking reads', function () {
    $buffer = new RedisStreamIngestBuffer;

    $buffer->push(new WebhookEnvelope(
        eventId: '44444444-4444-4444-4444-444444444444',
        source: 'stripe',
        eventType: 'payment_intent.succeeded',
        idempotencyKey: 'evt_1',
        payload: '{"id":"evt_1"}',
    ));

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain(
        source: 'stripe',
        batchSize: 100,
        maxBatches: 10,
        blockMs: 1,
    ))->toBe(1);

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('drains serialized webhook envelopes from redis streams', function () {
    $envelope = new WebhookEnvelope(
        eventId: '55555555-5555-5555-5555-555555555555',
        source: 'stripe',
        eventType: 'invoice.paid',
        idempotencyKey: 'evt_serialized',
        payload: '{"id":"evt_serialized"}',
        headers: [
            'Stripe-Signature' => 'test-signature',
        ],
    );

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        'stripe',
        'webhook-shield-test',
    );

    Redis::connection('default')->xadd(
        $streamKey,
        '*',
        ['envelope' => json_encode($envelope, JSON_THROW_ON_ERROR)],
    );

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(1);

    assertDatabaseHas('webhook_shield_events', [
        'id' => $envelope->eventId,
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_serialized',
    ]);

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('acknowledges messages with invalid fields without dispatching jobs', function () {
    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        'stripe',
        'webhook-shield-test',
    );

    Redis::connection('default')->xadd(
        $streamKey,
        '*',
        ['unexpected' => 'value'],
    );

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(0);

    expect(DB::table('webhook_shield_events')->count())->toBe(0);

    Queue::assertNothingPushed();

    // The invalid message was acknowledged and is no longer pending.
    $pending = Redis::connection('default')->xpending(
        $streamKey,
        'webhook-shield-test-consumers',
    );

    expect((int) $pending[0])->toBe(0);
});

test('skips stream entries whose fields are not supported', function () {
    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        'stripe',
        'webhook-shield-test',
    );

    $redis = Redis::connection('default');

    $redis->xadd($streamKey, '*', [
        'event_id' => '66666666-6666-6666-6666-666666666666',
    ]);

    $redis->xadd($streamKey, '*', [
        'payload' => '{"id":"missing-event-id"}',
    ]);

    $redis->xadd($streamKey, '*', [
        'unexpected' => 'value',
    ]);

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(0);

    expect(DB::table('webhook_shield_events')->count())->toBe(0);

    Queue::assertNothingPushed();
});

test('uses default values when optional redis fields are missing', function () {
    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        'stripe',
        'webhook-shield-test',
    );

    Redis::connection('default')->xadd($streamKey, '*', [
        'event_id' => '77777777-7777-7777-7777-777777777777',
        'idempotency_key' => 'evt_defaults',
        'payload' => '{"id":"evt_defaults"}',
    ]);

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(1);

    $eventsTable = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
    assertDatabaseHas($eventsTable, [
        'id' => '77777777-7777-7777-7777-777777777777',
        'source' => '',
        'event_type' => 'unknown',
        'idempotency_key' => 'evt_defaults',
    ]);

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('handles missing and invalid headers json', function () {
    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        'stripe',
        'webhook-shield-test',
    );

    $redis = Redis::connection('default');

    $redis->xadd($streamKey, '*', [
        'event_id' => '88888888-8888-8888-8888-888888888888',
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_missing_headers',
        'payload' => '{"id":"evt_missing_headers"}',
    ]);

    $redis->xadd($streamKey, '*', [
        'event_id' => '99999999-9999-9999-9999-999999999999',
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_invalid_headers',
        'payload' => '{"id":"evt_invalid_headers"}',
        'headers' => '{invalid-json',
    ]);

    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(2);

    expect(DB::table('webhook_shield_events')->count())->toBe(2);

    Queue::assertPushed(ProcessWebhookJob::class, 2);
});

test('reclaims and processes messages left pending by another consumer', function () {
    $buffer = new RedisStreamIngestBuffer;

    $envelope = new WebhookEnvelope(
        eventId: 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        source: 'stripe',
        eventType: 'invoice.paid',
        idempotencyKey: 'evt_stale',
        payload: '{"id":"evt_stale"}',
    );

    $buffer->push($envelope);

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        'stripe',
        'webhook-shield-test',
    );

    $redis = Redis::connection('default');

    $group = 'webhook-shield-test-consumers';
    $crashedConsumer = 'crashed-consumer';

    // Create the consumer group before reading.
    $redis->xgroup(
        'CREATE',
        $streamKey,
        $group,
        '0',
        true,
    );

    // Simulate a consumer receiving the message and crashing.
    $entries = $redis->xreadgroup(
        $group,
        $crashedConsumer,
        [$streamKey => '>'],
        1,
    );

    expect($entries)->not->toBeEmpty();

    $messages = reset($entries);

    expect($messages)->toBeArray()
        ->and($messages)->not->toBeEmpty();

    $streamId = array_key_first($messages);

    expect($streamId)->not->toBeNull();

    // Transfer ownership and set the message's idle time to 61 seconds.
    $claimed = $redis->xclaim(
        $streamKey,
        $group,
        'temporary-consumer',
        0,
        [$streamId],
        ['IDLE' => 61000],
    );

    expect($claimed)->not->toBeEmpty();

    // Verify that the message remains pending.
    $pending = $redis->xpending(
        $streamKey,
        $group,
    );

    expect($pending)->not->toBeEmpty();

    // The drainer should reclaim and process the stale message.
    $drainer = app(RedisStreamDrainer::class);

    expect($drainer->drain('stripe'))->toBe(1);

    $eventsTable = config(
        'webhook-shield.table_names.events',
        'webhook_shield_events',
    );

    assertDatabaseHas($eventsTable, [
        'id' => $envelope->eventId,
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_stale',
    ]);

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});
