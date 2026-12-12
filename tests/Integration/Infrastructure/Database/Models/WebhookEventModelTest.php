
<?php

use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

test('delivery attempts retrieves records belonging to the event', function () {
    $event = WebhookEventModel::query()->create([
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => 'evt_relationship_test',
        'payload' => '{"id":"evt_relationship_test"}',
        'headers' => [],
        'status' => EventStatus::Failed->value,
        'attempts' => 2,
        'received_at' => now(),
    ]);

    $attempt = DeliveryAttemptModel::query()->create([
        'webhook_event_id' => $event->getKey(),
        'attempt_number' => 1,
        'status' => EventStatus::Failed->value,
        'started_at' => now()->subMinute(),
        'completed_at' => now(),
        'duration_ms' => 1000,
    ]);

    $attempts = $event->deliveryAttempts;

    assert($attempts->first() !== null);

    expect($attempts)->toHaveCount(1)
        ->and($attempts->first()->getKey())->toBe($attempt->getKey());
});
