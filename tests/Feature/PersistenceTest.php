<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use WebhookShield\Application\Actions\ReplayWebhookAction;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Application\Contracts\EventQueryContract;
use WebhookShield\Application\Contracts\ReplayOperationContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\DeliveryAttempt;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Domain\ValueObjects\WebhookSource;

use function Pest\Laravel\artisan;

beforeEach(function () {
    artisan('migrate', ['--database' => 'sqlite']);
});

test('creates webhook persistence tables and required indexes', function () {
    $eventsTable = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
    $attemptsTable = (string) config('webhook-shield.table_names.attempts', 'webhook_shield_attempts');

    expect(Schema::hasTable($eventsTable))->toBeTrue()
        ->and(Schema::hasTable($attemptsTable))->toBeTrue()
        ->and(Schema::hasColumns($eventsTable, [
            'source', 'event_type', 'idempotency_key', 'payload', 'headers',
            'status', 'attempts', 'last_error', 'received_at', 'processed_at', 'next_retry_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns($attemptsTable, [
            'webhook_event_id', 'attempt_number', 'status', 'started_at', 'completed_at',
            'duration_ms', 'exception_class', 'error_message', 'response_metadata',
        ]))->toBeTrue();
});

test('persists events and enforces source and idempotency uniqueness', function () {
    /** @var WebhookRepositoryContract $repository */
    $repository = app(WebhookRepositoryContract::class);

    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString('evt-unique'),
        payload: Payload::fromRaw('{"id":"evt-unique"}'),
        headers: WebhookHeaders::fromArray(['X-Webhook-ID' => 'evt-unique']),
    );

    $repository->save($event);

    expect($repository->find($event->id)?->payload->raw())->toBe('{"id":"evt-unique"}')
        ->and($repository->findBySourceAndIdempotencyKey(WebhookSource::Stripe->value, 'evt-unique')?->id)->toBe($event->id);

    $duplicate = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString('evt-unique'),
        payload: Payload::fromRaw('{}'),
        headers: WebhookHeaders::fromArray([]),
    );

    expect(fn () => $repository->save($duplicate))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('replays an event while preserving its attempt history', function () {
    $events = app(WebhookRepositoryContract::class);
    $attempts = app(DeliveryAttemptRepositoryContract::class);
    $replay = app(ReplayOperationContract::class);

    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-1'),
        payload: Payload::fromRaw('{"id":"payment-1"}'),
        headers: WebhookHeaders::fromArray([]),
    );
    $events->save($event);

    $attempt = new DeliveryAttempt(
        id: (string) Str::uuid7(),
        webhookEventId: $event->id,
        attemptNumber: 1,
        status: EventStatus::Failed,
        startedAt: new DateTimeImmutable,
        completedAt: new DateTimeImmutable,
        durationMs: 20,
        exceptionClass: RuntimeException::class,
        errorMessage: 'Temporary failure',
        responseMetadata: ['status' => 503],
    );
    $attempts->save($attempt);

    $event->startProcessing();
    $event->markFailed('Temporary failure');
    $events->save($event);

    $replayed = $replay->replay($event);

    expect($replayed->status->value)->toBe('processing')
        ->and($attempts->forEvent($event->id))->toHaveCount(2);
});

test('preserves delivery attempts and supports event queries', function () {
    /** @var WebhookRepositoryContract $events */
    $events = app(WebhookRepositoryContract::class);
    /** @var DeliveryAttemptRepositoryContract $attempts */
    $attempts = app(DeliveryAttemptRepositoryContract::class);

    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::GitHub->value,
        eventType: 'push',
        idempotencyKey: IdempotencyKey::fromString('push-1'),
        payload: Payload::fromRaw('{"ref":"main"}'),
        headers: WebhookHeaders::fromArray([WebhookHeader::GitHubEvent->value => 'push']),
    );
    $events->save($event);

    $attempt = new DeliveryAttempt(
        id: (string) Str::uuid7(),
        webhookEventId: $event->id,
        attemptNumber: 1,
        status: EventStatus::Delivered,
        startedAt: new DateTimeImmutable,
        completedAt: new DateTimeImmutable,
        durationMs: 15,
        exceptionClass: null,
        errorMessage: null,
        responseMetadata: ['status' => 200],
    );
    $attempts->save($attempt);

    expect($attempts->forEvent($event->id))->toHaveCount(1)
        ->and($attempts->forEvent($event->id)[0]->attemptNumber)->toBe(1);

    /** @var EventQueryContract $queries */
    $queries = app(EventQueryContract::class);
    expect($queries->paginate())->toHaveCount(1);
});

test('throws an exception when the webhook event is not found', function () {
    $webhookEventId = (string) Str::uuid7();

    expect(fn () => app(ReplayWebhookAction::class)->replay($webhookEventId))
        ->toThrow(
            InvalidArgumentException::class,
            'The webhook event was not found.',
        );
});

dataset('ineligible replay statuses', [
    'pending' => [EventStatus::Pending],
    'processing' => [EventStatus::Processing],
]);

test('throws an exception when the webhook event is not eligible for replay', function (EventStatus $status) {
    $events = app(WebhookRepositoryContract::class);

    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-1'),
        payload: Payload::fromRaw('{"id":"payment-1"}'),
        headers: WebhookHeaders::fromArray([]),
    );

    if ($status === EventStatus::Processing) {
        $event->startProcessing();
    }

    $events->save($event);

    expect(fn () => app(ReplayWebhookAction::class)->replay($event->id))
        ->toThrow(
            InvalidArgumentException::class,
            'The webhook event is not eligible for replay.',
        );
})->with('ineligible replay statuses');

dataset('payload edit actors', [
    'authenticated user' => ['123'],
    'unauthenticated user' => [null],
]);

test('records an audit when replaying an event with an edited payload', function (?string $editorId) {
    $events = app(WebhookRepositoryContract::class);

    $originalPayload = Payload::fromRaw('{"id":"payment-1"}');
    $editedPayload = Payload::fromRaw('{"id":"payment-2"}');

    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-1'),
        payload: $originalPayload,
        headers: WebhookHeaders::fromArray([]),
    );

    $event->startProcessing();
    $event->markFailed('Temporary failure');

    $events->save($event);

    if ($editorId !== null) {
        $this->actingAs(
            new GenericUser(['id' => $editorId]),
        );
    }

    $replayed = app(ReplayWebhookAction::class)->replay(
        $event->id,
        $editedPayload,
    );

    $auditTable = config('webhook-shield.table_names.events', 'webhook_shield_events')
        .'_payload_edits';

    $this->assertDatabaseHas($auditTable, [
        'webhook_event_id' => $replayed->id,
        'original_payload' => '{"id":"payment-1"}',
        'edited_payload' => '{"id":"payment-2"}',
        'edited_by' => $editorId,
    ]);

    if ($editorId !== null) {
        $this->actingAs(new GenericUser(['id' => $editorId]));
    } else {
        $this->assertGuest();
    }

    expect(DB::table($auditTable)
        ->where('webhook_event_id', $replayed->id)
        ->count())->toBe(1);
})->with('payload edit actors');

test('does not record a payload audit when replaying without an edited payload', function () {
    $events = app(WebhookRepositoryContract::class);

    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-1'),
        payload: Payload::fromRaw('{"id":"payment-1"}'),
        headers: WebhookHeaders::fromArray([]),
    );

    $event->startProcessing();
    $event->markFailed('Temporary failure');

    $events->save($event);

    $replayed = app(ReplayWebhookAction::class)->replay($event->id);

    $auditTable = config('webhook-shield.table_names.events', 'webhook_shield_events')
        .'_payload_edits';

    expect(DB::table($auditTable)
        ->where('webhook_event_id', $replayed->id)
        ->exists())->toBeFalse();
});

test('continues replaying remaining events when an event is not eligible for replay', function () {
    $events = app(WebhookRepositoryContract::class);
    $attempts = app(DeliveryAttemptRepositoryContract::class);
    $replay = app(ReplayOperationContract::class);

    // First event: not eligible for replay.
    $invalidEvent = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-1'),
        payload: Payload::fromRaw('{"id":"payment-1"}'),
        headers: WebhookHeaders::fromArray([]),
    );

    $events->save($invalidEvent);

    // Second event: eligible for replay.
    $validEvent = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-2'),
        payload: Payload::fromRaw('{"id":"payment-2"}'),
        headers: WebhookHeaders::fromArray([]),
    );

    $events->save($validEvent);

    $validEvent->startProcessing();
    $validEvent->markFailed('Temporary failure');
    $events->save($validEvent);

    $replayed = app(ReplayWebhookAction::class)->replayMany([
        $invalidEvent->id,
        $validEvent->id,
    ]);

    expect($replayed)->toBe(1)
        ->and($attempts->forEvent($validEvent->id))->toHaveCount(2);
});
