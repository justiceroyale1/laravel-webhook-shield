<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use WebhookShield\WebhookShieldServiceProvider;

/**
 * Registers the package's schedules again, with the given buffer settings.
 *
 * @param  array<string, mixed>  $buffer
 * @return array<string, Event> Scheduled events, keyed by name
 */
function scheduledWith(array $buffer): array
{
    foreach ($buffer as $key => $value) {
        config()->set("webhook-shield.buffer.{$key}", $value);
    }

    /** @var Application $app */
    $app = app();
    $app->instance(Schedule::class, new Schedule);
    (new WebhookShieldServiceProvider($app))->boot();

    $events = [];

    foreach ($app->make(Schedule::class)->events() as $event) {
        $events[(string) $event->description] = $event;
    }

    return $events;
}

test('daemon mode schedules a consumer that overlaps the next one', function (): void {
    $events = scheduledWith(['driver' => 'redis', 'consumer' => 'daemon']);

    expect(array_keys($events))->toBe(['webhook-shield:consumer', 'webhook-shield:outbox-relay']);

    $consumer = $events['webhook-shield:consumer'];

    expect($consumer->expression)->toBe('* * * * *')
        ->and($consumer->command)->toContain('webhook-shield:consume')
        ->and($consumer->command)->not->toContain('--once')
        ->and($consumer->runInBackground)->toBeTrue()
        ->and($consumer->withoutOverlapping)->toBeFalse()
        ->and(preg_match('/--max-time=\D?(\d+)/', (string) $consumer->command, $maxTime))->toBe(1)
        ->and((int) ($maxTime[1] ?? 0))->toBeGreaterThan(60);
});

test('queue mode keeps the one-minute sweep and schedules no continuous consumer', function (): void {
    expect(array_keys(scheduledWith(['driver' => 'redis', 'consumer' => 'queue'])))
        ->toBe(['webhook-shield:buffer-safety-net', 'webhook-shield:outbox-relay']);
});

test('no stream consumer is scheduled when it is turned off or not needed', function (array $buffer): void {
    expect(array_keys(scheduledWith($buffer)))->toBe(['webhook-shield:outbox-relay']);
})->with([
    'daemon, managed by the operator' => [['driver' => 'redis', 'consumer' => 'daemon', 'schedule_fallback' => false]],
    'queue, managed by the operator' => [['driver' => 'redis', 'consumer' => 'queue', 'schedule_fallback' => false]],
    'database driver' => [['driver' => 'database', 'consumer' => 'daemon']],
]);
