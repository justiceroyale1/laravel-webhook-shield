
<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use WebhookShield\Application\Contracts\BulkWebhookReplayContract;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Tests\Support\FakeBulkWebhookReplay;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class);

/**
 * Create a webhook event for replay command tests.
 */
function createReplayCommandTestEvent(
    string $source,
    EventStatus $status,
    string $idempotencyKey,
): WebhookEventModel {
    return WebhookEventModel::query()->create([
        'source' => $source,
        'event_type' => 'invoice.paid',
        'idempotency_key' => $idempotencyKey,
        'payload' => '{"id":"'.$idempotencyKey.'"}',
        'headers' => [],
        'status' => $status->value,
        'attempts' => 0,
        'received_at' => now(),
    ]);
}

/**
 * @param  list<string>  $actual
 * @param  list<string>  $expected
 */
function expectReplayCommandIds(array $actual, array $expected): void
{
    sort($actual);
    sort($expected);

    expect($actual)->toBe($expected);
}

test('replays a single event when an event id is supplied', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 1;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $event = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_single_event',
    );

    artisan('webhook-shield:replay', [
        'id' => $event->getKey(),
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 1 webhook event(s).')
        ->assertExitCode(0);

    expect($replayAction->receivedIds)
        ->toBe([(string) $event->getKey()]);
});

test('uses the event id instead of applying source and status filters', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 1;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $event = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_id_precedence',
    );

    createReplayCommandTestEvent(
        'github',
        EventStatus::Delivered,
        'replay_id_other',
    );

    artisan('webhook-shield:replay', [
        'id' => $event->getKey(),
        '--source' => 'github',
        '--status' => 'delivered',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 1 webhook event(s).')
        ->assertExitCode(0);

    expect($replayAction->receivedIds)
        ->toBe([(string) $event->getKey()]);
});

test('filters events by source', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 1;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $stripeEvent = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_source_stripe',
    );

    createReplayCommandTestEvent(
        'github',
        EventStatus::Failed,
        'replay_source_github',
    );

    artisan('webhook-shield:replay', [
        '--source' => 'stripe',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 1 webhook event(s).')
        ->assertExitCode(0);

    expectReplayCommandIds(
        $replayAction->receivedIds,
        [(string) $stripeEvent->getKey()],
    );
});

test('filters events by status', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 1;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $failedEvent = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_status_failed',
    );

    createReplayCommandTestEvent(
        'stripe',
        EventStatus::Delivered,
        'replay_status_delivered',
    );

    artisan('webhook-shield:replay', [
        '--status' => 'failed',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 1 webhook event(s).')
        ->assertExitCode(0);

    expectReplayCommandIds(
        $replayAction->receivedIds,
        [(string) $failedEvent->getKey()],
    );
});

test('normalizes hyphenated statuses before filtering', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 1;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $deadLetteredEvent = createReplayCommandTestEvent(
        'stripe',
        EventStatus::DeadLettered,
        'replay_status_dead_lettered',
    );

    createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_status_other',
    );

    artisan('webhook-shield:replay', [
        '--status' => 'dead-lettered',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 1 webhook event(s).')
        ->assertExitCode(0);

    expectReplayCommandIds(
        $replayAction->receivedIds,
        [(string) $deadLetteredEvent->getKey()],
    );
});

test('applies source and status filters together', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 1;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $matchingEvent = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_combined_matching',
    );

    createReplayCommandTestEvent(
        'github',
        EventStatus::Failed,
        'replay_combined_wrong_source',
    );

    createReplayCommandTestEvent(
        'stripe',
        EventStatus::Delivered,
        'replay_combined_wrong_status',
    );

    artisan('webhook-shield:replay', [
        '--source' => 'stripe',
        '--status' => 'failed',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 1 webhook event(s).')
        ->assertExitCode(0);

    expectReplayCommandIds(
        $replayAction->receivedIds,
        [(string) $matchingEvent->getKey()],
    );
});

test('returns failure when an invalid status is supplied', function (): void {
    $replayAction = new FakeBulkWebhookReplay;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_invalid_status',
    );

    artisan('webhook-shield:replay', [
        '--status' => 'invalid-status',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Invalid event status.')
        ->assertExitCode(1);

    expect($replayAction->receivedIds)->toBe([]);
});

test('replays all events when no id or filters are supplied', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 3;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $firstEvent = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_all_first',
    );

    $secondEvent = createReplayCommandTestEvent(
        'github',
        EventStatus::Delivered,
        'replay_all_second',
    );

    $thirdEvent = createReplayCommandTestEvent(
        'twilio',
        EventStatus::Pending,
        'replay_all_third',
    );

    artisan('webhook-shield:replay')
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 3 webhook event(s).')
        ->assertExitCode(0);

    expectReplayCommandIds(
        $replayAction->receivedIds,
        [
            (string) $firstEvent->getKey(),
            (string) $secondEvent->getKey(),
            (string) $thirdEvent->getKey(),
        ],
    );
});

test('ignores empty source and status options', function (): void {
    $replayAction = new FakeBulkWebhookReplay;
    $replayAction->result = 2;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    $firstEvent = createReplayCommandTestEvent(
        'stripe',
        EventStatus::Failed,
        'replay_empty_options_first',
    );

    $secondEvent = createReplayCommandTestEvent(
        'github',
        EventStatus::Delivered,
        'replay_empty_options_second',
    );

    artisan('webhook-shield:replay', [
        '--source' => '',
        '--status' => '',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 2 webhook event(s).')
        ->assertExitCode(0);

    expectReplayCommandIds(
        $replayAction->receivedIds,
        [
            (string) $firstEvent->getKey(),
            (string) $secondEvent->getKey(),
        ],
    );
});

test('passes an empty list when no events match the filters', function (): void {
    $replayAction = new FakeBulkWebhookReplay;

    app()->instance(BulkWebhookReplayContract::class, $replayAction);

    artisan('webhook-shield:replay', [
        '--source' => 'nonexistent',
    ])
    // @phpstan-ignore method.nonObject
        ->expectsOutput('Processing webhook event replay(s)...')
        ->expectsOutput('Replayed 0 webhook event(s).')
        ->assertExitCode(0);

    expect($replayAction->receivedIds)->toBe([]);
});
