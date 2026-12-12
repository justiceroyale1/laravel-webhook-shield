
<?php

use Illuminate\Support\Carbon;
use WebhookShield\Application\DTOs\DashboardAttemptDto;
use WebhookShield\Application\DTOs\DashboardEventDto;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\PayloadRedactor;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Infrastructure\Database\Repositories\EloquentDashboardQuery;

beforeEach(function () {
    Carbon::setTestNow('2026-12-11 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function createDashboardEvent(array $overrides = []): WebhookEventModel
{
    static $sequence = 0;

    $sequence++;

    return WebhookEventModel::query()->create(array_merge([
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_dashboard_'.$sequence,
        'payload' => json_encode([
            'id' => 'evt_dashboard_'.$sequence,
            'type' => 'invoice.paid',
        ], JSON_THROW_ON_ERROR),
        'original_payload' => null,
        'headers' => [
            'content-type' => 'application/json',
        ],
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

/**
 * @param  array<string, mixed>  $overrides
 */
function createDashboardAttempt(
    WebhookEventModel $event,
    array $overrides = [],
): DeliveryAttemptModel {
    static $sequence = 0;

    $sequence++;

    return DeliveryAttemptModel::query()->create(array_merge([
        'webhook_event_id' => $event->getKey(),
        'attempt_number' => $sequence,
        'status' => EventStatus::Failed->value,
        'started_at' => now()->subMinutes(2),
        'completed_at' => now()->subMinute(),
        'duration_ms' => 1250,
        'exception_class' => RuntimeException::class,
        'error_message' => 'Delivery failed.',
        'response_metadata' => [
            'status_code' => 500,
        ],
    ], $overrides));
}

test('overview returns zero counts and a zero success rate when there are no events', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $overview = $query->overview();

    expect($overview->total)->toBe(0)
        ->and($overview->delivered)->toBe(0)
        ->and($overview->failed)->toBe(0)
        ->and($overview->pending)->toBe(0)
        ->and($overview->processing)->toBe(0)
        ->and($overview->deadLettered)->toBe(0)
        ->and($overview->successRate)->toBe(0.0)
        ->and($overview->throughput)->toBe(0)
        ->and($overview->recent)->toBe([])
        ->and($overview->sources)->toBe([])
        ->and($overview->dlqAlerts)->toBe([]);
});

test('overview aggregates event statuses sources throughput and recent events', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent([
        'source' => 'stripe',
        'status' => EventStatus::Delivered->value,
        'processed_at' => now()->subMinutes(10),
    ]);

    createDashboardEvent([
        'source' => 'stripe',
        'status' => EventStatus::Delivered->value,
        'processed_at' => now()->subMinutes(20),
    ]);

    createDashboardEvent([
        'source' => 'github',
        'status' => EventStatus::Failed->value,
        'last_error' => 'Request failed.',
    ]);

    createDashboardEvent([
        'source' => 'shopify',
        'status' => EventStatus::Pending->value,
    ]);

    createDashboardEvent([
        'source' => 'twilio',
        'status' => EventStatus::Processing->value,
    ]);

    createDashboardEvent([
        'source' => 'stripe',
        'status' => EventStatus::DeadLettered->value,
        'last_error' => 'Maximum attempts exceeded.',
    ]);

    createDashboardEvent([
        'source' => 'stripe',
        'status' => EventStatus::Delivered->value,
        'processed_at' => now()->subHours(2),
    ]);

    $overview = $query->overview();

    expect($overview->total)->toBe(7)
        ->and($overview->delivered)->toBe(3)
        ->and($overview->failed)->toBe(1)
        ->and($overview->pending)->toBe(1)
        ->and($overview->processing)->toBe(1)
        ->and($overview->deadLettered)->toBe(1)
        ->and($overview->successRate)->toBe(42.86)
        ->and($overview->throughput)->toBe(2)
        ->and($overview->recent)->toHaveCount(7)
        ->and($overview->sources)->toHaveCount(4)
        ->and($overview->dlqAlerts)->toHaveCount(1);
});

test('events returns paginated results with default filters and sorting', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $oldest = createDashboardEvent([
        'idempotency_key' => 'evt_oldest',
        'created_at' => now()->subMinutes(10),
    ]);

    $newest = createDashboardEvent([
        'idempotency_key' => 'evt_newest',
        'created_at' => now(),
    ]);

    $page = $query->events();

    expect($page->events)->toHaveCount(2)
        ->and($page->events[0]->id)->toBe($newest->getKey())
        ->and($page->events[1]->id)->toBe($oldest->getKey())
        ->and($page->pagination->currentPage)->toBe(1)
        ->and($page->pagination->perPage)->toBe(25)
        ->and($page->pagination->total)->toBe(2)
        ->and($page->pagination->lastPage)->toBe(1);
});

test('events filters by source', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent(['source' => 'stripe']);
    createDashboardEvent(['source' => 'github']);

    $page = $query->events(['source' => ' stripe ']);

    expect($page->events)->toHaveCount(1)
        ->and($page->events[0]->source)->toBe('stripe');
});

test('events filters by status', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent(['status' => EventStatus::Delivered->value]);
    createDashboardEvent(['status' => EventStatus::Failed->value]);

    $page = $query->events(['status' => EventStatus::Failed->value]);

    expect($page->events)->toHaveCount(1)
        ->and($page->events[0]->status)->toBe(EventStatus::Failed);
});

test('events filters by event type', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent(['event_type' => 'invoice.paid']);
    createDashboardEvent(['event_type' => 'customer.created']);

    $page = $query->events(['event_type' => ' invoice.paid ']);

    expect($page->events)->toHaveCount(1)
        ->and($page->events[0]->eventType)->toBe('invoice.paid');
});

test('events searches across idempotency key event type and source', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent([
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_search_key',
    ]);

    createDashboardEvent([
        'source' => 'github',
        'event_type' => 'push',
        'idempotency_key' => 'evt_other',
    ]);

    $byIdempotencyKey = $query->events(['search' => 'evt_search_key']);
    $byEventType = $query->events(['search' => 'invoice.paid']);
    $bySource = $query->events(['search' => 'stripe']);

    expect($byIdempotencyKey->events)->toHaveCount(1)
        ->and($byEventType->events)->toHaveCount(1)
        ->and($bySource->events)->toHaveCount(1);
});

test('events filters by received date range', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent([
        'idempotency_key' => 'evt_before_range',
        'received_at' => now()->subDays(2),
    ]);

    createDashboardEvent([
        'idempotency_key' => 'evt_inside_range',
        'received_at' => now()->subDay(),
    ]);

    createDashboardEvent([
        'idempotency_key' => 'evt_after_range',
        'received_at' => now(),
    ]);

    $page = $query->events([
        'from' => now()->subDay()->startOfDay()->toDateTimeString(),
        'to' => now()->endOfDay()->toDateTimeString(),
    ]);

    expect($page->events)->toHaveCount(2);
});

test('events supports valid sort columns and ascending direction', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $older = createDashboardEvent([
        'source' => 'github',
        'created_at' => now()->subMinutes(5),
    ]);

    $newer = createDashboardEvent([
        'source' => 'stripe',
        'created_at' => now(),
    ]);

    $page = $query->events([
        'sort' => 'source',
        'direction' => 'asc',
    ]);

    expect($page->events[0]->id)->toBe($older->getKey())
        ->and($page->events[1]->id)->toBe($newer->getKey());
});

test('events falls back to created at for an invalid sort column', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $older = createDashboardEvent([
        'created_at' => now()->subMinutes(5),
    ]);

    $newer = createDashboardEvent([
        'created_at' => now(),
    ]);

    $page = $query->events([
        'sort' => 'invalid_column',
        'direction' => 'asc',
    ]);

    expect($page->events[0]->id)->toBe($older->getKey())
        ->and($page->events[1]->id)->toBe($newer->getKey());
});

test('events defaults to descending direction for an invalid direction', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $older = createDashboardEvent([
        'created_at' => now()->subMinutes(5),
    ]);

    $newer = createDashboardEvent([
        'created_at' => now(),
    ]);

    $page = $query->events([
        'sort' => 'created_at',
        'direction' => 'invalid',
    ]);

    expect($page->events[0]->id)->toBe($newer->getKey())
        ->and($page->events[1]->id)->toBe($older->getKey());
});

test('events clamps per page to the supported range', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $tooSmall = $query->events(['per_page' => 0]);
    $tooLarge = $query->events(['per_page' => 500]);

    expect($tooSmall->pagination->perPage)->toBe(1)
        ->and($tooLarge->pagination->perPage)->toBe(100);
});

test('events clamps the requested page to at least one', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    createDashboardEvent();

    $page = $query->events([
        'page' => 0,
    ]);

    expect($page->pagination->currentPage)->toBe(1);
});

test('event detail returns null when the event does not exist', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    expect($query->eventDetail('00000000-0000-0000-0000-000000000000'))
        ->toBeNull();
});

test('event detail returns the event payload headers and delivery attempts', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $event = createDashboardEvent([
        'payload' => json_encode([
            'id' => 'evt_detail',
            'authorization' => 'secret-value',
            'customer' => [
                'email' => 'customer@example.com',
                'api_token' => 'nested-secret',
            ],
        ], JSON_THROW_ON_ERROR),
        'original_payload' => json_encode([
            'id' => 'evt_original',
            'password' => 'original-secret',
        ], JSON_THROW_ON_ERROR),
        'headers' => [
            'content-type' => 'application/json',
            'Authorization' => 'Bearer sensitive',
            'x-signature' => 'signature-value',
            'x-request-id' => 'request-123',
        ],
        'status' => EventStatus::Failed->value,
        'attempts' => 1,
        'last_error' => 'Delivery failed.',
        'processed_at' => now(),
        'next_retry_at' => now()->addMinutes(5),
    ]);

    createDashboardAttempt($event, [
        'attempt_number' => 1,
        'status' => EventStatus::Failed->value,
    ]);

    $detail = $query->eventDetail($event->getKey());

    assert($detail !== null);

    expect($detail)
        ->and($detail->event)->toBeInstanceOf(DashboardEventDto::class)
        ->and($detail->event->id)->toBe($event->getKey())
        ->and($detail->event->status)->toBe(EventStatus::Failed)
        ->and($detail->payload->decoded())->toMatchArray([
            'id' => 'evt_detail',
            'authorization' => '[REDACTED]',
            'customer' => [
                'email' => 'customer@example.com',
                'api_token' => '[REDACTED]',
            ],
        ])
        ->and($detail->originalPayload->decoded())->toMatchArray([
            'id' => 'evt_original',
            'password' => '[REDACTED]',
        ])
        ->and($detail->headers)->toMatchArray([
            'content-type' => 'application/json',
            'Authorization' => '[REDACTED]',
            'x-signature' => '[REDACTED]',
            'x-request-id' => 'request-123',
        ])
        ->and($detail->attempts)->toHaveCount(1)
        ->and($detail->attempts[0])->toBeInstanceOf(DashboardAttemptDto::class)
        ->and($detail->attempts[0]->attemptNumber)->toBe(1)
        ->and($detail->attempts[0]->status)->toBe(EventStatus::Failed);
});

test('event detail uses the current payload when original payload is null', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $event = createDashboardEvent([
        'payload' => '{"id":"evt_fallback","token":"sensitive"}',
        'original_payload' => null,
    ]);

    $detail = $query->eventDetail($event->getKey());

    assert($detail !== null);

    expect($detail)->not->toBeNull()
        ->and($detail->originalPayload->decoded())->toBe([
            'id' => 'evt_fallback',
            'token' => '[REDACTED]',
        ]);
});

test('event detail handles events without delivery attempts', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $event = createDashboardEvent();

    $detail = $query->eventDetail($event->getKey());

    assert($detail !== null);

    expect($detail)->not->toBeNull()
        ->and($detail->attempts)->toBe([]);
});

test('event detail replaces invalid JSON payloads with the invalid JSON marker', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $event = createDashboardEvent([
        'payload' => '{invalid-json',
        'original_payload' => '{also-invalid',
    ]);

    $detail = $query->eventDetail($event->getKey());

    assert($detail !== null);

    expect($detail)->not->toBeNull()
        ->and($detail->payload->raw())->toBe('[INVALID JSON]')
        ->and($detail->originalPayload->raw())->toBe('[INVALID JSON]');
});

test('event summary maps nullable dates and error fields', function () {
    $query = new EloquentDashboardQuery(new PayloadRedactor);

    $event = createDashboardEvent([
        'last_error' => null,
        'processed_at' => null,
        'next_retry_at' => null,
    ]);

    $page = $query->events();

    expect($page->events[0]->id)->toBe($event->getKey())
        ->and($page->events[0]->lastError)->toBeNull()
        ->and($page->events[0]->processedAt)->toBeNull()
        ->and($page->events[0]->nextRetryAt)->toBeNull()
        ->and($page->events[0]->receivedAt)->not->toBeNull();
});
