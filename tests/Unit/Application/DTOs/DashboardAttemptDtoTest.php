<?php

use WebhookShield\Application\DTOs\DashboardAttemptDto;
use WebhookShield\Domain\Events\EventStatus;

test('it serializes dashboard attempt data to an array', function () {
    $responseMetadata = [
        'status_code' => 200,
        'response_body' => ['message' => 'Webhook delivered'],
    ];

    $dto = new DashboardAttemptDto(
        id: 'attempt-123',
        attemptNumber: 2,
        status: EventStatus::Delivered,
        startedAt: '2026-12-10T10:00:00+00:00',
        completedAt: '2026-12-10T10:00:02+00:00',
        durationMs: 2000,
        exceptionClass: null,
        errorMessage: null,
        responseMetadata: $responseMetadata,
    );

    expect($dto->toArray())->toBe([
        'id' => 'attempt-123',
        'attempt_number' => 2,
        'status' => EventStatus::Delivered->value,
        'started_at' => '2026-12-10T10:00:00+00:00',
        'completed_at' => '2026-12-10T10:00:02+00:00',
        'duration_ms' => 2000,
        'exception_class' => null,
        'error_message' => null,
        'response_metadata' => $responseMetadata,
    ]);
});

test('it preserves nullable dashboard attempt fields', function () {
    $dto = new DashboardAttemptDto(
        id: 'attempt-456',
        attemptNumber: 1,
        status: EventStatus::Failed,
        startedAt: null,
        completedAt: null,
        durationMs: null,
        exceptionClass: null,
        errorMessage: null,
        responseMetadata: null,
    );

    expect($dto->toArray())->toBe([
        'id' => 'attempt-456',
        'attempt_number' => 1,
        'status' => EventStatus::Failed->value,
        'started_at' => null,
        'completed_at' => null,
        'duration_ms' => null,
        'exception_class' => null,
        'error_message' => null,
        'response_metadata' => null,
    ]);
});
