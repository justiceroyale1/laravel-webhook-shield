
<?php

use Illuminate\Support\Facades\Queue;
use WebhookShield\Infrastructure\Queue\DurableWebhookDispatcher;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

beforeEach(function (): void {
    Queue::fake();

    config([
        'webhook-shield.queue.connection' => null,
        'webhook-shield.queue.name' => null,
    ]);
});

test('dispatches a webhook job', function () {
    $eventId = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    $source = 'stripe';

    (new DurableWebhookDispatcher)->dispatch($eventId, $source);

    Queue::assertPushed(ProcessWebhookJob::class, function (ProcessWebhookJob $job) use ($eventId, $source): bool {
        return $job->eventId === $eventId
            && $job->source === $source;
    });
});

test('dispatches job using configured connection and queue', function () {
    config([
        'webhook-shield.queue.connection' => 'redis',
        'webhook-shield.queue.name' => 'webhooks',
    ]);

    (new DurableWebhookDispatcher)->dispatch(
        'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'stripe',
    );

    Queue::assertPushedOn(
        'webhooks',
        ProcessWebhookJob::class,
        function (ProcessWebhookJob $job): bool {
            return $job->connection === 'redis';
        },
    );
});

test('dispatches job using configured connection without queue', function () {
    config([
        'webhook-shield.queue.connection' => 'redis',
        'webhook-shield.queue.name' => null,
    ]);

    (new DurableWebhookDispatcher)->dispatch(
        'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'stripe',
    );

    Queue::assertPushed(ProcessWebhookJob::class, function (ProcessWebhookJob $job): bool {
        return $job->connection === 'redis'
            && $job->queue === null;
    });
});

test('dispatches job using configured queue without connection', function () {
    config([
        'webhook-shield.queue.connection' => null,
        'webhook-shield.queue.name' => 'webhooks',
    ]);

    (new DurableWebhookDispatcher)->dispatch(
        'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'stripe',
    );

    Queue::assertPushedOn('webhooks', ProcessWebhookJob::class);
});

test('dispatches job without connection or queue configuration', function () {
    (new DurableWebhookDispatcher)->dispatch(
        'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'stripe',
    );

    Queue::assertPushed(ProcessWebhookJob::class, function (ProcessWebhookJob $job): bool {
        return $job->connection === null
            && $job->queue === null;
    });
});

test('ignores empty connection and queue configuration', function () {
    config([
        'webhook-shield.queue.connection' => '',
        'webhook-shield.queue.name' => '',
    ]);

    (new DurableWebhookDispatcher)->dispatch(
        'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        'stripe',
    );

    Queue::assertPushed(ProcessWebhookJob::class, function (ProcessWebhookJob $job): bool {
        return $job->connection === null
            && $job->queue === null;
    });
});
