
<?php

use WebhookShield\Domain\Events\EventStatus;

dataset('event status transitions', [
    'pending can transition to processing' => [
        EventStatus::Pending,
        [EventStatus::Processing],
    ],
    'processing can transition to delivered, failed or dead lettered' => [
        EventStatus::Processing,
        [
            EventStatus::Delivered,
            EventStatus::Failed,
            EventStatus::DeadLettered,
        ],
    ],
    'failed can transition to processing, pending or dead lettered' => [
        EventStatus::Failed,
        [
            EventStatus::Processing,
            EventStatus::Pending,
            EventStatus::DeadLettered,
        ],
    ],
    'delivered can transition to pending' => [
        EventStatus::Delivered,
        [EventStatus::Pending],
    ],
    'dead lettered can transition to pending' => [
        EventStatus::DeadLettered,
        [EventStatus::Pending],
    ],
]);

dataset('event status processing requirements', [
    'pending' => [EventStatus::Pending, true],
    'processing' => [EventStatus::Processing, false],
    'delivered' => [EventStatus::Delivered, false],
    'failed' => [EventStatus::Failed, true],
    'dead lettered' => [EventStatus::DeadLettered, false],
]);

dataset('event status processing eligibility', [
    'pending' => [EventStatus::Pending, true],
    'processing' => [EventStatus::Processing, true],
    'delivered' => [EventStatus::Delivered, false],
    'failed' => [EventStatus::Failed, true],
    'dead lettered' => [EventStatus::DeadLettered, false],
]);

dataset('event status replay eligibility', [
    'pending' => [EventStatus::Pending, false],
    'processing' => [EventStatus::Processing, false],
    'delivered' => [EventStatus::Delivered, true],
    'failed' => [EventStatus::Failed, true],
    'dead lettered' => [EventStatus::DeadLettered, true],
]);

dataset('event status dead lettered state', [
    'pending' => [EventStatus::Pending, false],
    'processing' => [EventStatus::Processing, false],
    'delivered' => [EventStatus::Delivered, false],
    'failed' => [EventStatus::Failed, false],
    'dead lettered' => [EventStatus::DeadLettered, true],
]);

test('defines the expected event status values', function () {
    expect(EventStatus::cases())->toHaveCount(5)
        ->and(array_column(EventStatus::cases(), 'value'))->toBe([
            'pending',
            'processing',
            'delivered',
            'failed',
            'dead_lettered',
        ]);
});

test('returns the allowed transitions for each status', function (
    EventStatus $status,
    array $transitions,
) {
    expect($status->allowedTransitions())->toBe($transitions);
})->with('event status transitions');

test('allows valid status transitions', function (
    EventStatus $status,
    array $transitions,
) {
    foreach ($transitions as $transition) {
        expect($status->canTransitionTo($transition))->toBeTrue();
    }
})->with('event status transitions');

test('rejects invalid status transitions', function (
    EventStatus $status,
    array $transitions,
) {
    foreach (EventStatus::cases() as $target) {
        if (! in_array($target, $transitions, true)) {
            expect($status->canTransitionTo($target))->toBeFalse();
        }
    }
})->with('event status transitions');

test('returns whether a status needs processing to start', function (
    EventStatus $status,
    bool $expected,
) {
    expect($status->needsProcessingStart())->toBe($expected);
})->with('event status processing requirements');

test('returns whether a status is processing eligible', function (
    EventStatus $status,
    bool $expected,
) {
    expect($status->isProcessingEligible())->toBe($expected);
})->with('event status processing eligibility');

test('identifies dead lettered statuses', function (
    EventStatus $status,
    bool $expected,
) {
    expect($status->isDeadLettered())->toBe($expected);
})->with('event status dead lettered state');

test('returns whether a status is replay eligible', function (
    EventStatus $status,
    bool $expected,
) {
    expect($status->isReplayEligible())->toBe($expected);
})->with('event status replay eligibility');

test('returns retryable statuses', function () {
    expect(EventStatus::retryableStatuses())->toBe([
        EventStatus::Failed,
    ]);
});

test('returns pruneable statuses', function () {
    expect(EventStatus::pruneableStatuses())->toBe([
        EventStatus::Delivered,
        EventStatus::DeadLettered,
    ]);
});

test('returns all processing eligible status values for atomic claiming', function () {
    expect(EventStatus::claimableValues())->toBe([
        EventStatus::Pending->value,
        EventStatus::Processing->value,
        EventStatus::Failed->value,
    ]);
});
