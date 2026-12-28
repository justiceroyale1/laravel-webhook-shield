<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;
use WebhookShield\Infrastructure\Queue\DrainWebhookStreamJob;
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

test('drains buffered webhooks for a provider into the database and dispatches ProcessWebhookJob', function () {
    $buffer = new RedisStreamIngestBuffer;

    $buffer->push(new WebhookEnvelope(
        eventId: '11111111-1111-1111-1111-111111111111',
        source: 'stripe',
        eventType: 'payment_intent.succeeded',
        idempotencyKey: 'evt_1',
        headers: ['Stripe-Signature' => ['t=123,v1=abc']],
        payload: '{"id":"evt_1"}',
        receivedAt: now()->toIso8601String()
    ));

    $buffer->push(new WebhookEnvelope(
        eventId: '22222222-2222-2222-2222-222222222222',
        source: 'stripe',
        eventType: 'charge.refunded',
        idempotencyKey: 'evt_2',
        headers: [],
        payload: '{"id":"evt_2"}',
        receivedAt: now()->toIso8601String()
    ));

    $job = new DrainWebhookStreamJob('stripe');
    $job->handle(app(RedisStreamDrainer::class));

    expect(DB::table('webhook_shield_events')->count())->toBe(2);

    assertDatabaseHas('webhook_shield_events', [
        'id' => '11111111-1111-1111-1111-111111111111',
        'source' => 'stripe',
        'event_type' => 'payment_intent.succeeded',
        'idempotency_key' => 'evt_1',
        'status' => 'pending',
    ]);

    assertDatabaseHas('webhook_shield_events', [
        'id' => '22222222-2222-2222-2222-222222222222',
        'source' => 'stripe',
        'event_type' => 'charge.refunded',
        'idempotency_key' => 'evt_2',
        'status' => 'pending',
    ]);

    Queue::assertPushed(ProcessWebhookJob::class, 2);
    expect(DB::table('webhook_shield_events')->whereNull('dispatched_at')->count())->toBe(0);

    // Because fewer than 1,000 messages were drained, no follow-up DrainWebhookStreamJob should be chained
    Queue::assertNotPushed(DrainWebhookStreamJob::class);

    // Running the job again on an already-acknowledged stream does nothing
    $job->handle(app(RedisStreamDrainer::class));
    Queue::assertPushed(ProcessWebhookJob::class, 2);
});

test('chains a follow-up DrainWebhookStreamJob when a single run hits the 1,000-message cap', function () {
    $buffer = new RedisStreamIngestBuffer;

    // Seed 1,050 buffered events in Redis
    for ($i = 1; $i <= 1050; $i++) {
        $uuid = sprintf('00000000-0000-0000-0000-%012d', $i);

        $buffer->push(new WebhookEnvelope(
            eventId: $uuid,
            source: 'stripe',
            eventType: 'invoice.paid',
            idempotencyKey: "evt_burst_{$i}",
            headers: [],
            payload: '{"seq":'.$i.'}',
            receivedAt: now()->toIso8601String()
        ));
    }

    $job = (new DrainWebhookStreamJob('stripe'))
        ->onConnection('redis')
        ->onQueue('webhooks');

    $job->handle(app(RedisStreamDrainer::class));

    // First run drains exactly 1,000 messages (10 batches x 100)
    expect(DB::table('webhook_shield_events')->count())->toBe(1000);
    Queue::assertPushed(ProcessWebhookJob::class, 1000);

    // And chains a follow-up DrainWebhookStreamJob on the same connection & queue for the remaining 50
    Queue::assertPushed(DrainWebhookStreamJob::class, function (DrainWebhookStreamJob $nextJob): bool {
        return $nextJob->source === 'stripe'
            && $nextJob->connection === 'redis'
            && $nextJob->queue === 'webhooks';
    });
});

test('completes cleanly without dispatching jobs when the stream is empty', function () {
    $job = new DrainWebhookStreamJob('stripe');
    $job->handle(app(RedisStreamDrainer::class));

    expect(DB::table('webhook_shield_events')->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('webhooks that arrive just after a drain share one follow-up drain', function () {
    config()->set('webhook-shield.buffer.consumer', 'queue');
    config()->set('webhook-shield.queue.name', 'webhooks');
    $buffer = new RedisStreamIngestBuffer;

    $push = function (string $id) use ($buffer): void {
        $buffer->push(new WebhookEnvelope(
            eventId: (string) Str::uuid7(),
            source: 'stripe',
            eventType: 'invoice.paid',
            idempotencyKey: $id,
            headers: [],
            payload: '{"id":"'.$id.'"}',
            receivedAt: now()->toIso8601String()
        ));
        // Run ->afterResponse() and terminating callbacks once, as Laravel's HTTP kernel does.
        app()->terminate();
        (new ReflectionProperty(app(), 'terminatingCallbacks'))->setValue(app(), []);
    };

    $push('evt_first');
    Queue::assertPushed(DrainWebhookStreamJob::class, 1);

    $job = new DrainWebhookStreamJob('stripe');
    $job->handle(app(RedisStreamDrainer::class));

    // Both arrive within a second of the first, after its drain has finished.
    $push('evt_second');
    $push('evt_third');
    Queue::assertPushed(DrainWebhookStreamJob::class, 2);
    Queue::assertPushedOn('webhooks', DrainWebhookStreamJob::class);

    // The follow-up drains both, and lets a later webhook schedule another.
    $job->handle(app(RedisStreamDrainer::class));
    expect(DB::table('webhook_shield_events')->count())->toBe(3);

    $push('evt_fourth');
    Queue::assertPushed(DrainWebhookStreamJob::class, 3);
});
