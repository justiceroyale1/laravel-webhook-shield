
<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

test('uses the default events table name when no configuration exists', function () {
    config()->set('webhook-shield.table_names', []);

    expect((new WebhookEventModel)->getTable())
        ->toBe('webhook_shield_events');
});

test('casts model attributes to their expected types', function () {
    $model = new WebhookEventModel;

    $model->setRawAttributes([
        'headers' => json_encode([
            'content-type' => 'application/json',
        ], JSON_THROW_ON_ERROR),
        'attempts' => '3',
        'received_at' => '2026-12-11 10:00:00',
        'dispatched_at' => '2026-12-11 10:01:00',
        'processed_at' => '2026-12-11 10:02:00',
        'next_retry_at' => '2026-12-11 10:03:00',
        'created_at' => '2026-12-11 10:00:00',
        'updated_at' => '2026-12-11 10:04:00',
    ]);

    expect($model->headers)->toBe([
        'content-type' => 'application/json',
    ])
        ->and($model->attempts)->toBe(3)
        ->and($model->received_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->dispatched_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->processed_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->next_retry_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->created_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->updated_at)->toBeInstanceOf(CarbonImmutable::class);
});

test('defines delivery attempts as a has many relationship', function () {
    $model = new WebhookEventModel;

    $relationship = $model->deliveryAttempts();

    expect($relationship)->toBeInstanceOf(HasMany::class)
        ->and($relationship->getRelated())->toBeInstanceOf(DeliveryAttemptModel::class)
        ->and($relationship->getForeignKeyName())->toBe('webhook_event_id');
});
