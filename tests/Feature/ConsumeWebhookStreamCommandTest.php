<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\PendingCommand;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

use function Pest\Laravel\artisan;
use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    config()->set('webhook-shield.redis.connection', 'default');
    config()->set('webhook-shield.buffer.consumer', 'daemon');
    config()->set('webhook-shield.buffer.prefix', 'webhook-shield-test');
    config()->set('webhook-shield.buffer.consumer_group', 'webhook-shield-test-consumers');
    config()->set('webhook-shield.sources', [
        'stripe' => ['secret' => 'whsec_test_stripe'],
        'github' => ['secret' => 'whsec_test_github'],
    ]);

    Redis::connection('default')->flushdb();
});

afterEach(function () {
    Redis::connection('default')->flushdb();
});

/** @param array<string, mixed> $parameters */
function consumeCommand(array $parameters = []): PendingCommand
{
    $command = artisan('webhook-shield:consume', $parameters);
    assert($command instanceof PendingCommand);

    return $command;
}

test('drains buffered webhooks across all configured sources into the database and dispatches processing jobs', function () {
    $buffer = new RedisStreamIngestBuffer;

    $buffer->push(new WebhookEnvelope(
        eventId: '11111111-1111-1111-1111-111111111111',
        source: 'stripe',
        eventType: 'payment_intent.succeeded',
        idempotencyKey: 'evt_stripe_1',
        headers: ['Stripe-Signature' => ['t=123,v1=abc']],
        payload: '{"id":"evt_stripe_1"}',
        receivedAt: now()->toIso8601String()
    ));

    $buffer->push(new WebhookEnvelope(
        eventId: '22222222-2222-2222-2222-222222222222',
        source: 'github',
        eventType: 'push',
        idempotencyKey: 'evt_github_1',
        headers: ['X-Hub-Signature-256' => ['sha256=def']],
        payload: '{"ref":"refs/heads/main"}',
        receivedAt: now()->toIso8601String()
    ));

    consumeCommand(['--once' => true])
        ->expectsOutput('Drained 2 webhook(s) from Redis Streams.')
        ->assertSuccessful();

    // 1. Assert both records were persisted in the database
    expect(DB::table('webhook_shield_events')->count())->toBe(2);

    assertDatabaseHas('webhook_shield_events', [
        'id' => '11111111-1111-1111-1111-111111111111',
        'source' => 'stripe',
        'event_type' => 'payment_intent.succeeded',
        'idempotency_key' => 'evt_stripe_1',
        'status' => 'pending',
    ]);

    assertDatabaseHas('webhook_shield_events', [
        'id' => '22222222-2222-2222-2222-222222222222',
        'source' => 'github',
        'event_type' => 'push',
        'idempotency_key' => 'evt_github_1',
        'status' => 'pending',
    ]);

    // 2. Assert ProcessWebhookJob was dispatched for each event
    Queue::assertPushed(ProcessWebhookJob::class, 2);

    // 3. Assert messages were XACK'd so running the command again drains 0 items
    consumeCommand(['--once' => true])
        ->expectsOutput('Drained 0 webhook(s) from Redis Streams.')
        ->assertSuccessful();

    Queue::assertPushed(ProcessWebhookJob::class, 2);
});

test('drains only specified providers when --source option is passed', function () {
    $buffer = new RedisStreamIngestBuffer;

    $buffer->push(new WebhookEnvelope(
        eventId: '11111111-1111-1111-1111-111111111111',
        source: 'stripe',
        eventType: 'charge.succeeded',
        idempotencyKey: 'evt_s_1',
        headers: [],
        payload: '{}',
        receivedAt: now()->toIso8601String()
    ));

    $buffer->push(new WebhookEnvelope(
        eventId: '22222222-2222-2222-2222-222222222222',
        source: 'github',
        eventType: 'issues.opened',
        idempotencyKey: 'evt_g_1',
        headers: [],
        payload: '{}',
        receivedAt: now()->toIso8601String()
    ));

    consumeCommand([
        '--source' => ['stripe'],
        '--once' => true,
    ])
        ->expectsOutput('Drained 1 webhook(s) from Redis Streams.')
        ->assertSuccessful();
    // dump(Artisan::output());

    // Only Stripe event should be persisted; GitHub event remains buffered in Redis
    expect(DB::table('webhook_shield_events')->count())->toBe(1)
        ->and(DB::table('webhook_shield_events')->where('source', 'stripe')->exists())->toBeTrue()
        ->and(DB::table('webhook_shield_events')->where('source', 'github')->exists())->toBeFalse();

    $githubStream = RedisStreamIngestBuffer::streamKeyFor('github');
    expect(Redis::connection('default')->xlen($githubStream))->toBe(1);
});

test('handles batches larger than --batch size cleanly across multiple loop iterations', function () {
    $buffer = new RedisStreamIngestBuffer;

    for ($i = 1; $i <= 12; $i++) {
        $uuid = sprintf('00000000-0000-0000-0000-%012d', $i);

        $buffer->push(new WebhookEnvelope(
            eventId: $uuid,
            source: 'stripe',
            eventType: 'invoice.paid',
            idempotencyKey: "evt_batch_{$i}",
            headers: [],
            payload: '{"seq":'.$i.'}',
            receivedAt: now()->toIso8601String()
        ));
    }

    consumeCommand([
        '--source' => ['stripe'],
        '--batch' => 5,
        '--once' => true,
    ])
        ->expectsOutput('Drained 12 webhook(s) from Redis Streams.')
        ->assertSuccessful();

    expect(DB::table('webhook_shield_events')->count())->toBe(12);
    Queue::assertPushed(ProcessWebhookJob::class, 12);
});

test('exits gracefully with a warning when no webhook sources are configured', function () {
    config()->set('webhook-shield.sources', []);

    consumeCommand(['--once' => true])
        ->expectsOutput('No webhook sources configured to consume.')
        ->assertSuccessful();
});
