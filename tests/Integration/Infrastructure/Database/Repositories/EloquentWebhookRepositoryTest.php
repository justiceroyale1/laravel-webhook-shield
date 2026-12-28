
<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Infrastructure\Database\DatabaseTimestamp;
use WebhookShield\Infrastructure\Database\Repositories\EloquentWebhookRepository;

use function Pest\Laravel\artisan;

/**
 * @param  array<string, string>  $headers
 */
function makeRepositoryTestEvent(
    ?string $id = null,
    string $source = 'stripe',
    string $eventType = 'payment.succeeded',
    ?string $idempotencyKey = null,
    string $payload = '{"id":"evt-1"}',
    ?string $originalPayload = null,
    array $headers = [],
    EventStatus $status = EventStatus::Pending,
    int $attempts = 0,
    ?string $lastError = null,
    ?DateTimeImmutable $receivedAt = null,
    ?DateTimeImmutable $processedAt = null,
    ?DateTimeImmutable $nextRetryAt = null,
    ?DateTimeImmutable $dispatchedAt = null,
): WebhookEvent {
    return new WebhookEvent(
        id: $id ?? (string) Str::uuid7(),
        source: $source,
        eventType: $eventType,
        idempotencyKey: IdempotencyKey::fromString(
            $idempotencyKey ?? (string) Str::uuid7(),
        ),
        payload: Payload::fromRaw($payload),
        originalPayload: $originalPayload !== null
            ? Payload::fromRaw($originalPayload)
            : null,
        headers: WebhookHeaders::fromArray($headers),
        status: $status,
        attempts: $attempts,
        lastError: $lastError,
        receivedAt: $receivedAt ?? new DateTimeImmutable('2026-01-01 10:00:00 UTC'),
        processedAt: $processedAt,
        nextRetryAt: $nextRetryAt,
        dispatchedAt: $dispatchedAt,
    );
}

beforeEach(function () {
    artisan('migrate', ['--database' => 'sqlite']);
});

function repositoryTable(): string
{
    return (string) config(
        'webhook-shield.table_names.events',
        'webhook_shield_events',
    );
}

/*
|--------------------------------------------------------------------------
| Finding events
|--------------------------------------------------------------------------
*/

test('finds an existing event', function () {
    $repository = app(EloquentWebhookRepository::class);
    $event = makeRepositoryTestEvent();

    $repository->save($event);

    $found = $repository->find($event->id);

    assert($found !== null);

    expect($found)
        ->toBeInstanceOf(WebhookEvent::class)
        ->and($found->id)->toBe($event->id)
        ->and($found->source)->toBe($event->source)
        ->and($found->eventType)->toBe($event->eventType)
        ->and($found->payload->raw())->toBe($event->payload->raw());
});

test('returns null when an event cannot be found', function () {
    $repository = app(EloquentWebhookRepository::class);

    expect($repository->find((string) Str::uuid7()))->toBeNull();
});

test('finds an event by source and idempotency key', function () {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        source: 'github',
        idempotencyKey: 'delivery-123',
    );

    $repository->save($event);

    $found = $repository->findBySourceAndIdempotencyKey(
        'github',
        'delivery-123',
    );

    assert($found !== null);

    expect($found)->not->toBeNull()
        ->and($found->id)->toBe($event->id);
});

test('returns null when source and idempotency key do not match', function () {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        source: 'github',
        idempotencyKey: 'delivery-123',
    );

    $repository->save($event);

    expect($repository->findBySourceAndIdempotencyKey(
        'stripe',
        'delivery-123',
    ))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Single insertion
|--------------------------------------------------------------------------
*/

test('inserts an event when it does not already exist', function () {
    $repository = app(EloquentWebhookRepository::class);
    $event = makeRepositoryTestEvent();

    expect($repository->insertIfNotExists($event))->toBeTrue()
        ->and($repository->find($event->id))->not->toBeNull();
});

test('returns false when an event with the same idempotency key already exists', function () {
    $repository = app(EloquentWebhookRepository::class);

    $first = makeRepositoryTestEvent(
        idempotencyKey: 'duplicate-key',
    );

    $second = makeRepositoryTestEvent(
        idempotencyKey: 'duplicate-key',
    );

    expect($repository->insertIfNotExists($first))->toBeTrue()
        ->and($repository->insertIfNotExists($second))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Bulk insertion
|--------------------------------------------------------------------------
*/

test('returns zero when bulk inserting an empty array', function () {
    $repository = app(EloquentWebhookRepository::class);

    expect($repository->insertManyIfNotExists([]))->toBe(0);
});

test('inserts multiple events in a single operation', function () {
    $repository = app(EloquentWebhookRepository::class);

    $first = makeRepositoryTestEvent(
        idempotencyKey: 'bulk-1',
    );

    $second = makeRepositoryTestEvent(
        idempotencyKey: 'bulk-2',
        eventType: 'payment.failed',
    );

    expect($repository->insertManyIfNotExists([
        $first,
        $second,
    ]))->toBe(2);

    expect($repository->find($first->id))->not->toBeNull()
        ->and($repository->find($second->id))->not->toBeNull();
});

test('ignores duplicate records during bulk insertion', function () {
    $repository = app(EloquentWebhookRepository::class);

    $first = makeRepositoryTestEvent(
        idempotencyKey: 'bulk-duplicate',
    );

    $second = makeRepositoryTestEvent(
        idempotencyKey: 'bulk-duplicate',
    );

    expect($repository->insertManyIfNotExists([
        $first,
        $second,
    ]))->toBe(1);

    expect(DB::table(repositoryTable())
        ->where('source', $first->source)
        ->where('idempotency_key', 'bulk-duplicate')
        ->count())->toBe(1);
});

test('persists event attributes and populated timestamps during bulk insertion', function () {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        headers: [
            'X-Webhook-ID' => 'evt-123',
            'X-Webhook-Signature' => 'signature',
        ],
        status: EventStatus::Failed,
        attempts: 3,
        lastError: 'Temporary failure',
        receivedAt: new DateTimeImmutable('2026-01-01 10:00:00 UTC'),
        processedAt: new DateTimeImmutable('2026-01-01 10:01:00 UTC'),
        nextRetryAt: new DateTimeImmutable('2026-01-01 10:05:00 UTC'),
        dispatchedAt: new DateTimeImmutable('2026-01-01 10:00:30 UTC'),
        originalPayload: '{"id":"original"}',
        payload: '{"id":"edited"}',
    );

    expect($repository->insertManyIfNotExists([$event]))->toBe(1);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored)->not->toBeNull()
        ->and($stored->source)->toBe($event->source)
        ->and($stored->event_type)->toBe($event->eventType)
        ->and($stored->idempotency_key)->toBe($event->idempotencyKey->value())
        ->and($stored->payload)->toBe('{"id":"edited"}')
        ->and($stored->original_payload)->toBe('{"id":"original"}')
        ->and(json_decode($stored->headers, true))->toBe([
            'x-webhook-id' => 'evt-123',
            'x-webhook-signature' => 'signature',
        ])
        ->and($stored->status)->toBe(EventStatus::Failed->value)
        ->and($stored->attempts)->toBe(3)
        ->and($stored->last_error)->toBe('Temporary failure')
        ->and($stored->received_at)->not->toBeNull()
        ->and($stored->processed_at)->not->toBeNull()
        ->and($stored->next_retry_at)->not->toBeNull()
        ->and($stored->dispatched_at)->not->toBeNull()
        ->and($stored->created_at)->not->toBeNull()
        ->and($stored->updated_at)->not->toBeNull();
});

test('persists null optional timestamps and original payload during bulk insertion', function () {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        originalPayload: null,
        processedAt: null,
        nextRetryAt: null,
        dispatchedAt: null,
    );

    $repository->insertManyIfNotExists([$event]);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->original_payload)->toBeNull()
        ->and($stored->processed_at)->toBeNull()
        ->and($stored->next_retry_at)->toBeNull()
        ->and($stored->dispatched_at)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Saving events
|--------------------------------------------------------------------------
*/

test('updates an existing event', function () {
    $repository = app(EloquentWebhookRepository::class);
    $event = makeRepositoryTestEvent();

    $repository->save($event);

    $event->startProcessing();
    $event->markFailed(
        'Connection timeout',
        new DateTimeImmutable('2026-01-01 10:05:00 UTC'),
    );

    $repository->save($event);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->status)->toBe(EventStatus::Failed->value)
        ->and($stored->attempts)->toBe(1)
        ->and($stored->last_error)->toBe('Connection timeout')
        ->and($stored->next_retry_at)->not->toBeNull()
        ->and($stored->dispatched_at)->not->toBeNull();
});

test('persists an edited payload when an event is pending', function () {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        payload: '{"id":"original"}',
    );

    $repository->save($event);

    $event->startProcessing();
    $event->markFailed('Temporary failure');

    $event->replacePayloadForReplay(
        Payload::fromRaw('{"id":"edited"}'),
    );

    $event->replay();

    $repository->save($event);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->status)->toBe(EventStatus::Pending->value)
        ->and($stored->payload)->toBe('{"id":"edited"}')
        ->and($stored->processed_at)->toBeNull()
        ->and($stored->next_retry_at)->toBeNull()
        ->and($stored->dispatched_at)->toBeNull()
        ->and($stored->last_error)->toBeNull();
});

dataset('non-pending save statuses', [
    'delivered' => [EventStatus::Delivered],
    'failed' => [EventStatus::Failed],
]);

test('does not overwrite the payload for non-pending events', function (EventStatus $status) {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        payload: '{"id":"original"}',
    );

    $repository->save($event);

    $event->startProcessing();

    if ($status === EventStatus::Delivered) {
        $event->markDelivered();
    } else {
        $event->markFailed('Temporary failure');
    }

    $event->replacePayloadForReplay(
        Payload::fromRaw('{"id":"edited"}'),
    );

    $repository->save($event);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->status)->toBe($status->value)
        ->and($stored->payload)->toBe('{"id":"original"}');
})->with('non-pending save statuses');

test('inserts an event when saving a nonexistent record', function () {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        status: EventStatus::Failed,
        attempts: 2,
        lastError: 'Previous failure',
        processedAt: new DateTimeImmutable('2026-01-01 10:01:00 UTC'),
        nextRetryAt: new DateTimeImmutable('2026-01-01 10:05:00 UTC'),
        dispatchedAt: new DateTimeImmutable('2026-01-01 10:00:30 UTC'),
    );

    $repository->save($event);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored)->not->toBeNull()
        ->and($stored->status)->toBe(EventStatus::Failed->value)
        ->and($stored->attempts)->toBe(2)
        ->and($stored->last_error)->toBe('Previous failure')
        ->and($stored->processed_at)->not->toBeNull()
        ->and($stored->next_retry_at)->not->toBeNull()
        ->and($stored->dispatched_at)->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Deleting events
|--------------------------------------------------------------------------
*/

test('deletes an existing event', function () {
    $repository = app(EloquentWebhookRepository::class);
    $event = makeRepositoryTestEvent();

    $repository->save($event);

    $found = $repository->find($event->id);

    assert($found !== null);

    expect($found)->not->toBeNull();

    $repository->delete($event->id);

    expect($repository->find($event->id))->toBeNull();
});

test('does not throw when deleting a nonexistent event', function () {
    $repository = app(EloquentWebhookRepository::class);

    $repository->delete((string) Str::uuid7());

    expect(true)->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Claiming events for processing
|--------------------------------------------------------------------------
*/

dataset('claimable event statuses', [
    'pending' => [EventStatus::Pending],
    'processing' => [EventStatus::Processing],
    'failed' => [EventStatus::Failed],
]);

test('claims events with claimable statuses', function (EventStatus $status) {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        status: $status,
        attempts: 2,
        lastError: $status === EventStatus::Failed
            ? 'Previous failure'
            : null,
    );

    $repository->save($event);

    $claimed = $repository->claimForProcessing($event->id);

    assert($claimed !== null);

    expect($claimed)->not->toBeNull()
        ->and($claimed->id)->toBe($event->id)
        ->and($claimed->status)->toBe(EventStatus::Processing)
        ->and($claimed->attempts)->toBe(3);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->status)->toBe(EventStatus::Processing->value)
        ->and($stored->attempts)->toBe(3)
        ->and($stored->dispatched_at)->not->toBeNull();
})->with('claimable event statuses');

test('preserves an existing dispatched timestamp when claiming an event', function () {
    $repository = app(EloquentWebhookRepository::class);

    $dispatchedAt = new DateTimeImmutable('2026-01-01 09:00:00 UTC');

    $event = makeRepositoryTestEvent(
        dispatchedAt: $dispatchedAt,
    );

    $repository->save($event);

    $repository->claimForProcessing($event->id);

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->dispatched_at)
        ->toBe(DatabaseTimestamp::format($dispatchedAt));
});

test('marks only pending events as dispatched', function () {
    $repository = app(EloquentWebhookRepository::class);

    $pending = makeRepositoryTestEvent(status: EventStatus::Pending);
    $failed = makeRepositoryTestEvent(status: EventStatus::Failed);
    $repository->save($pending);
    $repository->save($failed);

    $repository->markDispatched([$pending->id, $failed->id]);
    $repository->markDispatched([]);

    expect($repository->find($pending->id)?->dispatchedAt)->not->toBeNull()
        ->and($repository->find($failed->id)?->dispatchedAt)->toBeNull();
});

test('returns null when claiming an event that does not exist', function () {
    $repository = app(EloquentWebhookRepository::class);

    expect($repository->claimForProcessing((string) Str::uuid7()))
        ->toBeNull();
});

dataset('non-claimable event statuses', [
    'delivered' => [EventStatus::Delivered],
    'dead lettered' => [EventStatus::DeadLettered],
]);

test('returns null when an event has a non-claimable status', function (EventStatus $status) {
    $repository = app(EloquentWebhookRepository::class);

    $event = makeRepositoryTestEvent(
        status: $status,
    );

    $repository->save($event);

    expect($repository->claimForProcessing($event->id))->toBeNull();

    $stored = DB::table(repositoryTable())
        ->where('id', $event->id)
        ->first();

    assert($stored !== null);

    expect($stored->status)->toBe($status->value)
        ->and($stored->attempts)->toBe(0);
})->with('non-claimable event statuses');
