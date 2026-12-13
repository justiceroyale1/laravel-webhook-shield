<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-01-20 12:00:00'));
});

/**
 * Create a webhook event with a specific status and creation date.
 */
function createPruneCommandEvent(
    EventStatus $status,
    Carbon $createdAt,
    string $idempotencyKey,
): WebhookEventModel {
    return WebhookEventModel::query()->create([
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
        'idempotency_key' => $idempotencyKey,
        'payload' => '{"id":"'.$idempotencyKey.'"}',
        'headers' => [],
        'status' => $status->value,
        'attempts' => 0,
        'received_at' => $createdAt,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

test('uses the configured retention period when days is omitted', function (): void {
    config()->set('webhook-shield.retention_days', 10);

    $oldDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(11),
        'prune_config_old_delivered',
    );

    $oldDeadLettered = createPruneCommandEvent(
        EventStatus::DeadLettered,
        now()->subDays(12),
        'prune_config_old_dead_lettered',
    );

    $recentDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(9),
        'prune_config_recent_delivered',
    );

    artisan('webhook-shield:prune', [
        '--dry-run' => true,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('2 terminal webhook event(s) would be pruned.')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($oldDelivered->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($oldDeadLettered->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($recentDelivered->getKey()))->not->toBeNull();
});

test('uses the supplied numeric retention period', function (): void {
    $oldDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(8),
        'prune_numeric_old_delivered',
    );

    $oldDeadLettered = createPruneCommandEvent(
        EventStatus::DeadLettered,
        now()->subDays(9),
        'prune_numeric_old_dead_lettered',
    );

    $boundaryDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(7),
        'prune_numeric_boundary',
    );

    $recentDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(6),
        'prune_numeric_recent',
    );

    artisan('webhook-shield:prune', [
        '--days' => 7,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsConfirmation(
            'Delete 2 terminal webhook event(s) older than 7 day(s)?',
            'yes',
        )
        ->expectsOutput('Deleting 2 terminal webhook event(s)...')
        ->expectsOutput('Pruned 2 terminal webhook event(s).')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($oldDelivered->getKey()))->toBeNull()
        ->and(WebhookEventModel::query()->find($oldDeadLettered->getKey()))->toBeNull()
        ->and(WebhookEventModel::query()->find($boundaryDelivered->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($recentDelivered->getKey()))->not->toBeNull();
});

test('clamps a zero retention period to one day', function (): void {
    $oldDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(2),
        'prune_zero_old',
    );

    $recentDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subHours(12),
        'prune_zero_recent',
    );

    artisan('webhook-shield:prune', [
        '--days' => 0,
        '--dry-run' => true,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('1 terminal webhook event(s) would be pruned.')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($oldDelivered->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($recentDelivered->getKey()))->not->toBeNull();
});

test('falls back to configured retention days for a non-numeric value', function (): void {
    config()->set('webhook-shield.retention_days', 5);

    $oldDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(6),
        'prune_non_numeric_old',
    );

    $recentDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(4),
        'prune_non_numeric_recent',
    );

    artisan('webhook-shield:prune', [
        '--days' => 'invalid',
        '--dry-run' => true,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('1 terminal webhook event(s) would be pruned.')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($oldDelivered->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($recentDelivered->getKey()))->not->toBeNull();
});

test('does not delete events during dry-run', function (): void {
    $delivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(40),
        'prune_dry_run_delivered',
    );

    $deadLettered = createPruneCommandEvent(
        EventStatus::DeadLettered,
        now()->subDays(45),
        'prune_dry_run_dead_lettered',
    );

    artisan('webhook-shield:prune', [
        '--days' => 30,
        '--dry-run' => true,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('2 terminal webhook event(s) would be pruned.')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($delivered->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($deadLettered->getKey()))->not->toBeNull();
});

test('cancels pruning when confirmation is declined', function (): void {
    $event = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(40),
        'prune_cancelled',
    );

    artisan('webhook-shield:prune', [
        '--days' => 30,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsConfirmation(
            'Delete 1 terminal webhook event(s) older than 30 day(s)?',
            'no',
        )
        ->expectsOutput('Pruning cancelled.')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($event->getKey()))->not->toBeNull();
});

test('deletes only old delivered and dead-lettered events', function (): void {
    $oldDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(40),
        'prune_delete_old_delivered',
    );

    $oldDeadLettered = createPruneCommandEvent(
        EventStatus::DeadLettered,
        now()->subDays(45),
        'prune_delete_old_dead_lettered',
    );

    $oldPending = createPruneCommandEvent(
        EventStatus::Pending,
        now()->subDays(40),
        'prune_delete_old_pending',
    );

    $oldProcessing = createPruneCommandEvent(
        EventStatus::Processing,
        now()->subDays(40),
        'prune_delete_old_processing',
    );

    $oldFailed = createPruneCommandEvent(
        EventStatus::Failed,
        now()->subDays(40),
        'prune_delete_old_failed',
    );

    $recentDelivered = createPruneCommandEvent(
        EventStatus::Delivered,
        now()->subDays(10),
        'prune_delete_recent_delivered',
    );

    artisan('webhook-shield:prune', [
        '--days' => 30,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsConfirmation(
            'Delete 2 terminal webhook event(s) older than 30 day(s)?',
            'yes',
        )
        ->expectsOutput('Deleting 2 terminal webhook event(s)...')
        ->expectsOutput('Pruned 2 terminal webhook event(s).')
        ->assertExitCode(0);

    expect(WebhookEventModel::query()->find($oldDelivered->getKey()))->toBeNull()
        ->and(WebhookEventModel::query()->find($oldDeadLettered->getKey()))->toBeNull()
        ->and(WebhookEventModel::query()->find($oldPending->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($oldProcessing->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($oldFailed->getKey()))->not->toBeNull()
        ->and(WebhookEventModel::query()->find($recentDelivered->getKey()))->not->toBeNull();
});

test('handles pruning when no events match the criteria', function (): void {
    artisan('webhook-shield:prune', [
        '--days' => 30,
    ])
    // @phpstan-ignore method.nonObject
        ->expectsConfirmation(
            'Delete 0 terminal webhook event(s) older than 30 day(s)?',
            'yes',
        )
        ->expectsOutput('Deleting 0 terminal webhook event(s)...')
        ->expectsOutput('Pruned 0 terminal webhook event(s).')
        ->assertExitCode(0);
});
