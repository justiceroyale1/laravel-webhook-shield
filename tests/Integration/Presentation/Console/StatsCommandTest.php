<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

function createStatsCommandEvent(
    string $source,
    EventStatus $status,
    string $idempotencyKey,
): WebhookEventModel {
    return WebhookEventModel::query()->create([
        'source' => $source,
        'event_type' => 'invoice.paid',
        'idempotency_key' => $idempotencyKey,
        'payload' => json_encode([
            'id' => $idempotencyKey,
        ], JSON_THROW_ON_ERROR),
        'headers' => [],
        'status' => $status->value,
        'attempts' => 0,
        'received_at' => now(),
    ]);
}

test('displays zero statistics when no webhook events exist', function (): void {
    artisan('webhook-shield:stats')
    // @phpstan-ignore method.nonObject
        ->expectsOutputToContain('Total')
        ->expectsOutputToContain('0')
        ->expectsOutputToContain('Success rate')
        ->expectsOutputToContain('0.00%')
        ->expectsOutputToContain('Source')
        ->assertExitCode(0);
});

test('displays webhook statistics grouped by status and source', function (): void {
    createStatsCommandEvent(
        'stripe',
        EventStatus::Delivered,
        'stats_stripe_delivered_1',
    );

    createStatsCommandEvent(
        'stripe',
        EventStatus::Delivered,
        'stats_stripe_delivered_2',
    );

    createStatsCommandEvent(
        'stripe',
        EventStatus::Pending,
        'stats_stripe_pending',
    );

    createStatsCommandEvent(
        'github',
        EventStatus::Processing,
        'stats_github_processing',
    );

    createStatsCommandEvent(
        'github',
        EventStatus::Failed,
        'stats_github_failed',
    );

    createStatsCommandEvent(
        'github',
        EventStatus::DeadLettered,
        'stats_github_dead_lettered',
    );

    artisan('webhook-shield:stats')
        // @phpstan-ignore method.nonObject
        ->expectsOutputToContain('Total')
        ->expectsOutputToContain('6')
        ->expectsOutputToContain('Pending')
        ->expectsOutputToContain('Processing')
        ->expectsOutputToContain('Delivered')
        ->expectsOutputToContain('Failed')
        ->expectsOutputToContain('Dead-lettered')
        ->expectsOutputToContain('33.33%')
        ->expectsOutputToContain('stripe')
        ->expectsOutputToContain('github')
        ->assertExitCode(0);
});
