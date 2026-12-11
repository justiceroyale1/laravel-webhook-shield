<?php

use Carbon\CarbonImmutable;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;

test('casts model attributes to their expected types', function () {
    $model = new DeliveryAttemptModel;

    $model->setRawAttributes([
        'attempt_number' => '3',
        'started_at' => '2026-12-11 10:00:00',
        'completed_at' => '2026-12-11 10:01:00',
        'duration_ms' => '1500',
        'response_metadata' => json_encode([
            'status_code' => 200,
            'response' => 'OK',
        ], JSON_THROW_ON_ERROR),
        'created_at' => '2026-12-11 10:00:00',
        'updated_at' => '2026-12-11 10:01:00',
    ]);

    expect($model->attempt_number)->toBe(3)
        ->and($model->started_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->completed_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->duration_ms)->toBe(1500)
        ->and($model->response_metadata)->toBe([
            'status_code' => 200,
            'response' => 'OK',
        ])
        ->and($model->created_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($model->updated_at)->toBeInstanceOf(CarbonImmutable::class);
});
