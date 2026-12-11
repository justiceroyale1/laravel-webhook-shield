
<?php

use Illuminate\Support\Carbon;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Infrastructure\Database\Repositories\DomainMapper;
use WebhookShield\Infrastructure\Database\Repositories\EloquentEventQuery;

beforeEach(function () {
    Carbon::setTestNow('2026-12-11 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Create a persisted webhook event for repository tests.
 *
 * @param  array<string, mixed>  $overrides
 */
function createEventQueryModel(array $overrides = []): WebhookEventModel
{
    static $sequence = 0;

    $sequence++;

    return WebhookEventModel::query()->create(array_merge([
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_query_'.$sequence,
        'payload' => '{"id":"evt_'.$sequence.'"}',
        'headers' => ['content-type' => 'application/json'],
        'status' => EventStatus::Pending->value,
        'attempts' => 0,
        'last_error' => null,
        'received_at' => now(),
        'dispatched_at' => null,
        'processed_at' => null,
        'next_retry_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

function createEventQuery(): EloquentEventQuery
{
    return new EloquentEventQuery(new DomainMapper);
}

/**
 * Get a status that is not eligible for retry.
 */
function nonRetryableEventStatus(): EventStatus
{
    $retryableStatuses = EventStatus::retryableStatuses();

    foreach (EventStatus::cases() as $status) {
        if (! in_array($status, $retryableStatuses, true)) {
            return $status;
        }
    }

    throw new RuntimeException('No non-retryable event status is available.');
}

test('paginate returns an empty array when no events exist', function () {
    $events = createEventQuery()->paginate();

    expect($events)->toBe([]);
});

test('paginate returns events ordered by newest creation date first', function () {
    $oldest = createEventQueryModel([
        'created_at' => now()->subMinutes(10),
    ]);

    $middle = createEventQueryModel([
        'created_at' => now()->subMinutes(5),
    ]);

    $newest = createEventQueryModel([
        'created_at' => now(),
    ]);

    $events = createEventQuery()->paginate();

    expect($events)->toHaveCount(3)
        ->and($events[0])->toBeInstanceOf(WebhookEvent::class)
        ->and($events[0]->id)->toBe($newest->getKey())
        ->and($events[1]->id)->toBe($middle->getKey())
        ->and($events[2]->id)->toBe($oldest->getKey());
});

test('paginate returns the requested page', function () {
    createEventQueryModel([
        'created_at' => now()->subMinutes(3),
    ]);

    $middle = createEventQueryModel([
        'created_at' => now()->subMinutes(2),
    ]);

    createEventQueryModel([
        'created_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->paginate(page: 2, perPage: 1);

    expect($events)->toHaveCount(1)
        ->and($events[0]->id)->toBe($middle->getKey());
});

test('paginate clamps page and per page to a minimum of one', function () {
    $newest = createEventQueryModel([
        'created_at' => now(),
    ]);

    createEventQueryModel([
        'created_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->paginate(page: 0, perPage: 0);

    expect($events)->toHaveCount(1)
        ->and($events[0]->id)->toBe($newest->getKey());
});

test('by status returns an empty array when no events match', function () {
    createEventQueryModel([
        'status' => EventStatus::Pending->value,
    ]);

    $events = createEventQuery()->byStatus(EventStatus::Failed->value);

    expect($events)->toBe([]);
});

test('by status returns only matching events', function () {
    createEventQueryModel([
        'status' => EventStatus::Pending->value,
    ]);

    $failed = createEventQueryModel([
        'status' => EventStatus::Failed->value,
    ]);

    createEventQueryModel([
        'status' => EventStatus::Delivered->value,
    ]);

    $events = createEventQuery()->byStatus(EventStatus::Failed->value);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(WebhookEvent::class)
        ->and($events[0]->id)->toBe($failed->getKey())
        ->and($events[0]->status)->toBe(EventStatus::Failed);
});

test('by status orders matching events by newest creation date first', function () {
    $oldest = createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now()->subMinutes(10),
    ]);

    $newest = createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now(),
    ]);

    $events = createEventQuery()->byStatus(EventStatus::Failed->value);

    expect($events)->toHaveCount(2)
        ->and($events[0]->id)->toBe($newest->getKey())
        ->and($events[1]->id)->toBe($oldest->getKey());
});

test('by status supports pagination', function () {
    createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now()->subMinutes(3),
    ]);

    $middle = createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now()->subMinutes(2),
    ]);

    createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->byStatus(
        EventStatus::Failed->value,
        page: 2,
        perPage: 1,
    );

    expect($events)->toHaveCount(1)
        ->and($events[0]->id)->toBe($middle->getKey());
});

test('by status clamps page and per page to a minimum of one', function () {
    $newest = createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now(),
    ]);

    createEventQueryModel([
        'status' => EventStatus::Failed->value,
        'created_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->byStatus(
        EventStatus::Failed->value,
        page: 0,
        perPage: 0,
    );

    expect($events)->toHaveCount(1)
        ->and($events[0]->id)->toBe($newest->getKey());
});

test('due for retry returns an empty array when no events are eligible', function () {
    $events = createEventQuery()->dueForRetry();

    expect($events)->toBe([]);
});

test('due for retry returns retryable events whose retry time has arrived', function () {
    $retryableStatus = EventStatus::retryableStatuses()[0];

    $dueEvent = createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinute(),
    ]);

    $futureEvent = createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->addMinute(),
    ]);

    $nullRetryEvent = createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => null,
    ]);

    $nonRetryableEvent = createEventQueryModel([
        'status' => nonRetryableEventStatus()->value,
        'next_retry_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->dueForRetry();

    expect($events)->toHaveCount(1)
        ->and($events[0])->toBeInstanceOf(WebhookEvent::class)
        ->and($events[0]->id)->toBe($dueEvent->getKey())
        ->and($events[0]->id)->not->toBe($futureEvent->getKey())
        ->and($events[0]->id)->not->toBe($nullRetryEvent->getKey())
        ->and($events[0]->id)->not->toBe($nonRetryableEvent->getKey());
});

test('due for retry returns all eligible events when no limit is supplied', function () {
    $retryableStatus = EventStatus::retryableStatuses()[0];

    $first = createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinutes(2),
    ]);

    $second = createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->dueForRetry();

    expect($events)->toHaveCount(2)
        ->and(collect($events)->pluck('id')->all())
        ->toContain($first->getKey(), $second->getKey());
});

test('due for retry respects the supplied limit', function () {
    $retryableStatus = EventStatus::retryableStatuses()[0];

    createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinutes(2),
    ]);

    createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->dueForRetry(limit: 1);

    expect($events)->toHaveCount(1);
});

test('due for retry clamps a zero limit to one', function () {
    $retryableStatus = EventStatus::retryableStatuses()[0];

    createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinutes(2),
    ]);

    createEventQueryModel([
        'status' => $retryableStatus->value,
        'next_retry_at' => now()->subMinute(),
    ]);

    $events = createEventQuery()->dueForRetry(limit: 0);

    expect($events)->toHaveCount(1);
});
