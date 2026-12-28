<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use WebhookShield\Application\Actions\ReplayWebhookAction;
use WebhookShield\Application\Contracts\DeliveryAttemptRepositoryContract;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\WebhookHandlerContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\Events\WebhookAttemptFailed;
use WebhookShield\Domain\Events\WebhookDeadLettered;
use WebhookShield\Domain\Events\WebhookDelivered;
use WebhookShield\Domain\Exceptions\NonRetryableWebhookException;
use WebhookShield\Domain\Exceptions\RetryableWebhookException;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Domain\ValueObjects\WebhookSource;
use WebhookShield\Infrastructure\Cache\CacheKey;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

use function Pest\Laravel\artisan;

beforeEach(function () {
    artisan('migrate', ['--database' => 'sqlite']);
    Cache::flush();
    RateLimiter::clear(CacheKey::ProcessingRate->forSource(WebhookSource::Stripe->value));
    RateLimiter::clear(CacheKey::BulkReplay->value);
});

final class SuccessfulWebhookHandler implements WebhookHandlerContract
{
    public function handle(WebhookEvent $event): void {}
}

final class RetryableWebhookHandler implements WebhookHandlerContract
{
    public function handle(WebhookEvent $event): void
    {
        throw new RetryableWebhookException('Temporary outage');
    }
}

final class NonRetryableWebhookHandler implements WebhookHandlerContract
{
    public function handle(WebhookEvent $event): void
    {
        throw new NonRetryableWebhookException('Poison payload');
    }
}

final class ReentrantWebhookHandler implements WebhookHandlerContract
{
    public static int $calls = 0;

    public static ?ProcessWebhookJob $secondCopy = null;

    public function handle(WebhookEvent $event): void
    {
        self::$calls++;

        if (self::$calls === 1) {
            // A second worker picks up another copy of the job while this one is still running.
            self::$secondCopy = (new ProcessWebhookJob($event->id, $event->source))->withFakeQueueInteractions();
            app()->call([self::$secondCopy, 'handle']);
        }
    }
}

function createProcessingEvent(string $idempotencyKey = 'event-1', EventStatus $status = EventStatus::Pending, int $attempts = 0): WebhookEvent
{
    $event = WebhookEvent::pending(
        id: (string) Str::uuid7(),
        source: WebhookSource::Stripe->value,
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString($idempotencyKey),
        payload: Payload::fromRaw('{"id":"'.$idempotencyKey.'"}'),
        headers: WebhookHeaders::fromArray([]),
    );

    for ($index = 0; $index < $attempts; $index++) {
        $event->startProcessing();
    }

    if ($status === EventStatus::Failed && $attempts > 0) {
        $event->markFailed('Previous failure');
    }

    if ($status === EventStatus::DeadLettered && $attempts > 0) {
        $event->markFailed('Previous failure');
        $event->markDeadLettered('Previous failure');
    }

    return $event;
}

function processEvent(WebhookEvent $event): ProcessWebhookJob
{
    $job = new ProcessWebhookJob($event->id, $event->source);
    app()->call([$job, 'handle']);

    return $job;
}

test('successful processing delivers an event, sets dispatchedAt, and records a completed attempt', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', SuccessfulWebhookHandler::class);
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.rate_limit', '120/minute');

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent();
    expect($events->insertIfNotExists($event))->toBeTrue();
    expect($events->find($event->id)?->dispatchedAt)->toBeNull();

    Event::fake([WebhookDelivered::class]);
    processEvent($event);

    $persisted = $events->find($event->id);

    expect($persisted?->status)->toBe(EventStatus::Delivered)
        ->and($persisted?->attempts)->toBe(1)
        ->and($persisted?->dispatchedAt)->not->toBeNull();

    Event::assertDispatched(WebhookDelivered::class);
    expect(app(DeliveryAttemptRepositoryContract::class)->forEvent($event->id))->toHaveCount(1);
});

test('repository atomically ignores duplicate idempotency keys on single and bulk inserts', function () {
    $events = app(WebhookRepositoryContract::class);

    $first = createProcessingEvent('dup-key-1');
    $duplicate = createProcessingEvent('dup-key-1');
    $second = createProcessingEvent('dup-key-2');

    expect($events->insertIfNotExists($first))->toBeTrue()
        ->and($events->insertIfNotExists($duplicate))->toBeFalse();

    // Bulk insert containing one duplicate and one brand-new event should insert only 1 row
    $insertedCount = $events->insertManyIfNotExists([$duplicate, $second]);

    expect($insertedCount)->toBe(1)
        ->and($events->find($first->id))->not->toBeNull()
        ->and($events->find($duplicate->id))->toBeNull()
        ->and($events->find($second->id))->not->toBeNull();
});

test('retryable failures schedule backoff and preserve attempt history', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', RetryableWebhookHandler::class);
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.max_attempts', 5);
    config()->set('webhook-shield.backoff_seconds', [10, 60, 300]);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent();
    $events->insertIfNotExists($event);

    Event::fake([WebhookAttemptFailed::class]);
    processEvent($event);

    $persisted = $events->find($event->id);

    expect($persisted?->status)->toBe(EventStatus::Failed)
        ->and($persisted?->attempts)->toBe(1)
        ->and($persisted?->nextRetryAt)->not->toBeNull();

    Event::assertDispatched(WebhookAttemptFailed::class);
    expect(app(DeliveryAttemptRepositoryContract::class)->forEvent($event->id))->toHaveCount(1);
});

test('non retryable failures enter the dlq immediately', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', NonRetryableWebhookHandler::class);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent();
    $events->insertIfNotExists($event);

    Event::fake([WebhookDeadLettered::class]);
    processEvent($event);

    expect($events->find($event->id)?->status)->toBe(EventStatus::DeadLettered);
    Event::assertDispatched(WebhookDeadLettered::class);
});

test('maximum attempts move the event to the dlq', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', RetryableWebhookHandler::class);
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.max_attempts', 1);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent(attempts: 0);
    $events->insertIfNotExists($event);

    processEvent($event);

    expect($events->find($event->id)?->status)->toBe(EventStatus::DeadLettered);
});

test('replay prevents simultaneous replay and dispatches through the normal queue', function () {
    config()->set('webhook-shield.queue.name', 'webhooks-test');
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', SuccessfulWebhookHandler::class);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent(status: EventStatus::DeadLettered, attempts: 1);
    $events->save($event);

    $lock = Cache::lock(CacheKey::Replay->forId($event->id), 30);
    expect($lock->get())->toBeTrue();

    expect(fn () => app(ReplayWebhookAction::class)->replay($event->id))
        ->toThrow(InvalidArgumentException::class);

    $lock->release();
    app(ReplayWebhookAction::class)->replay($event->id);

    $persisted = $events->find($event->id);
    expect($persisted?->status)->toBe(EventStatus::Delivered)
        ->and(app(DeliveryAttemptRepositoryContract::class)->forEvent($event->id))->not->toBeEmpty();
});

test('bulk replay is limited by the configured replay rate', function () {
    config()->set('webhook-shield.replay_rate_limit', '1/minute');

    $events = app(WebhookRepositoryContract::class);
    $eventOne = createProcessingEvent('bulk-one', EventStatus::DeadLettered, 1);
    $eventTwo = createProcessingEvent('bulk-two', EventStatus::DeadLettered, 1);
    $events->save($eventOne);
    $events->save($eventTwo);

    $action = app(ReplayWebhookAction::class);

    expect($action->replayMany([$eventOne->id, $eventTwo->id]))->toBe(1);
});

test('relay command recovers stuck undispatched events past the grace period', function () {
    Queue::fake();
    config()->set('webhook-shield.queue.name', 'webhooks-relay');

    $events = app(WebhookRepositoryContract::class);

    // 1. Stuck event older than grace period (should be relayed)
    $stuckEvent = createProcessingEvent('stuck-event');
    $events->insertIfNotExists($stuckEvent);
    DB::table(config('webhook-shield.table_names.events', 'webhook_shield_events'))
        ->where('id', $stuckEvent->id)
        ->update(['created_at' => now()->subSeconds(60)]);

    // 2. Fresh event within grace period (should NOT be relayed yet)
    $freshEvent = createProcessingEvent('fresh-event');
    $events->insertIfNotExists($freshEvent);

    Artisan::call('webhook-shield:relay', ['--grace' => 15]);

    Queue::assertPushedOn('webhooks-relay', ProcessWebhookJob::class, function (ProcessWebhookJob $job) use ($stuckEvent) {
        return $job->eventId === $stuckEvent->id;
    });

    Queue::assertNotPushed(ProcessWebhookJob::class, function (ProcessWebhookJob $job) use ($freshEvent) {
        return $job->eventId === $freshEvent->id;
    });
});

test('relay queues a waiting event once, not on every run', function () {
    Queue::fake();

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('waiting-event');
    $events->insertIfNotExists($event);
    DB::table(config('webhook-shield.table_names.events'))
        ->where('id', $event->id)
        ->update(['created_at' => now()->subSeconds(60)]);

    Artisan::call('webhook-shield:relay');
    Artisan::call('webhook-shield:relay');

    Queue::assertPushed(ProcessWebhookJob::class, 1);
    expect($events->find($event->id)?->dispatchedAt)->not->toBeNull()
        ->and($events->find($event->id)?->status)->toBe(EventStatus::Pending);
});

test('relay does not queue an event that is already marked as queued', function () {
    Queue::fake();

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('queued-event');
    $events->insertIfNotExists($event);
    $events->markDispatched([$event->id]);
    DB::table(config('webhook-shield.table_names.events'))
        ->where('id', $event->id)
        ->update(['created_at' => now()->subSeconds(60)]);

    Artisan::call('webhook-shield:relay');

    Queue::assertNothingPushed();
});

test('relay queues an event again when its job has not started within the requeue period', function () {
    Queue::fake();
    config()->set('webhook-shield.relay.requeue_after_seconds', 300);

    $events = app(WebhookRepositoryContract::class);
    $lost = createProcessingEvent('lost-job');
    $recent = createProcessingEvent('recent-job');
    $delivered = createProcessingEvent('delivered-job');

    foreach ([[$lost, 301, EventStatus::Pending], [$recent, 200, EventStatus::Pending], [$delivered, 301, EventStatus::Delivered]] as [$event, $age, $status]) {
        $events->insertIfNotExists($event);
        DB::table(config('webhook-shield.table_names.events'))
            ->where('id', $event->id)
            ->update([
                'created_at' => now('UTC')->subSeconds($age),
                'dispatched_at' => now('UTC')->subSeconds($age),
                'status' => $status->value,
            ]);
    }

    Artisan::call('webhook-shield:relay');

    Queue::assertPushed(ProcessWebhookJob::class, 1);
    Queue::assertPushed(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->eventId === $lost->id);
});

test('relay visits every waiting event when there are more than one page of them', function () {
    Queue::fake();

    $events = app(WebhookRepositoryContract::class);
    $waiting = array_map(fn (int $i): WebhookEvent => createProcessingEvent("page-{$i}"), range(1, 450));
    foreach (array_chunk($waiting, 50) as $chunk) {
        $events->insertManyIfNotExists($chunk);
    }
    DB::table(config('webhook-shield.table_names.events'))->update(['created_at' => now()->subSeconds(60)]);

    Artisan::call('webhook-shield:relay');

    Queue::assertPushed(ProcessWebhookJob::class, 450);
});

test('relay leaves an event unmarked when it cannot be queued', function () {
    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('queue-down');
    $events->insertIfNotExists($event);

    $dispatcher = Mockery::mock(DurableWebhookDispatcherContract::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Queue is down'));
    app()->instance(DurableWebhookDispatcherContract::class, $dispatcher);

    expect(fn () => Artisan::call('webhook-shield:relay', ['--grace' => 0]))->toThrow(RuntimeException::class)
        ->and($events->find($event->id)?->dispatchedAt)->toBeNull();
});

test('a second copy of a job does not run the handler while the first copy is running', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', ReentrantWebhookHandler::class);
    config()->set('webhook-shield.concurrency_release_seconds', 7);
    ReentrantWebhookHandler::$calls = 0;

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('two-copies');
    $events->insertIfNotExists($event);

    processEvent($event);

    expect(ReentrantWebhookHandler::$calls)->toBe(1)
        ->and($events->find($event->id)?->status)->toBe(EventStatus::Delivered)
        ->and($events->find($event->id)?->attempts)->toBe(1)
        ->and(app(DeliveryAttemptRepositoryContract::class)->forEvent($event->id))->toHaveCount(1);

    ReentrantWebhookHandler::$secondCopy?->assertReleased(7);

    // Once the first copy has finished, the second finds nothing left to do.
    processEvent($event);
    expect(ReentrantWebhookHandler::$calls)->toBe(1);
});

test('the processing lock is released after the handler fails', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', RetryableWebhookHandler::class);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('fails-then-unlocks');
    $events->insertIfNotExists($event);

    processEvent($event);

    expect(Cache::lock(CacheKey::Processing->forId($event->id), 10)->get())->toBeTrue();
});

test('an event left in processing by a crashed worker runs again once its lock has expired', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', SuccessfulWebhookHandler::class);
    config()->set('webhook-shield.processing_lock_seconds', 30);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('crashed-worker');
    $events->insertIfNotExists($event);

    // A worker claimed the event, then died without releasing its lock.
    $events->claimForProcessing($event->id);
    Cache::lock(CacheKey::Processing->forId($event->id), 30)->get();

    processEvent($event);
    expect($events->find($event->id)?->status)->toBe(EventStatus::Processing);

    $this->travel(31)->seconds();
    processEvent($event);

    expect($events->find($event->id)?->status)->toBe(EventStatus::Delivered)
        ->and($events->find($event->id)?->attempts)->toBe(2);
});

test('the processing lock lasts as long as the queue waits before retrying a job', function (mixed $configured, mixed $retryAfter, int $expected) {
    config()->set('webhook-shield.processing_lock_seconds', $configured);
    config()->set('queue.default', 'lock-test');
    config()->set('queue.connections.lock-test', ['driver' => 'sync', 'retry_after' => $retryAfter]);

    expect((new ProcessWebhookJob('event-1', WebhookSource::Stripe->value))->lockSeconds())->toBe($expected);
})->with([
    'from the queue connection' => [null, 120, 120],
    'default when the connection has none' => [null, null, 90],
    'explicit setting wins' => [600, 120, 600],
    'numeric string from the environment' => ['45', 120, 45],
]);

test('maintenance relay consume prune and stats commands are registered', function () {
    Artisan::call('list');
    $output = Artisan::output();

    expect($output)
        ->toContain('webhook-shield:replay')
        ->toContain('webhook-shield:relay')
        ->toContain('webhook-shield:consume')
        ->toContain('webhook-shield:prune')
        ->toContain('webhook-shield:stats');
});

test('does not process an event when the source rate limit is exceeded', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', SuccessfulWebhookHandler::class);
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.rate_limit', '1/minute');

    $events = app(WebhookRepositoryContract::class);

    $first = createProcessingEvent('rate-limit-first');
    $second = createProcessingEvent('rate-limit-second');

    $events->insertIfNotExists($first);
    $events->insertIfNotExists($second);

    processEvent($first);
    processEvent($second);

    $persisted = $events->find($second->id);

    expect($persisted?->status)->toBe(EventStatus::Pending)
        ->and($persisted?->attempts)->toBe(0)
        ->and(app(DeliveryAttemptRepositoryContract::class)->forEvent($second->id))
        ->toBeEmpty();
});

test('does not process an event that cannot be claimed', function () {
    $event = createProcessingEvent('unclaimed-event');

    $job = processEvent($event);

    expect($job)->toBeInstanceOf(ProcessWebhookJob::class)
        ->and(app(WebhookRepositoryContract::class)->find($event->id))->toBeNull()
        ->and(app(DeliveryAttemptRepositoryContract::class)->forEvent($event->id))
        ->toBeEmpty();
});

test('uses the default maximum number of attempts when none is configured', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value, []);

    expect((new ProcessWebhookJob('event-1', WebhookSource::Stripe->value)->tries()))
        ->toBe(5);
});

test('uses the configured maximum number of attempts', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.max_attempts', 3);

    expect((new ProcessWebhookJob('event-1', WebhookSource::Stripe->value)->tries()))
        ->toBe(3);
});

test('enforces at least one maximum attempt', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.max_attempts', 0);

    expect((new ProcessWebhookJob('event-1', WebhookSource::Stripe->value)->tries()))
        ->toBe(1);
});

test('dead letters an event when handler configuration is not a string', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', []);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('invalid-handler-type');

    $events->insertIfNotExists($event);

    processEvent($event);

    expect($events->find($event->id)?->status)
        ->toBe(EventStatus::DeadLettered);
});

test('dead letters an event when handler configuration is empty', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', '');

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('empty-handler');

    $events->insertIfNotExists($event);

    processEvent($event);

    expect($events->find($event->id)?->status)
        ->toBe(EventStatus::DeadLettered);
});

test('dead letters an event when handler does not implement the webhook handler contract', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.handler', stdClass::class);

    $events = app(WebhookRepositoryContract::class);
    $event = createProcessingEvent('wrong-handler-contract');

    $events->insertIfNotExists($event);

    processEvent($event);

    expect($events->find($event->id)?->status)
        ->toBe(EventStatus::DeadLettered);
});
