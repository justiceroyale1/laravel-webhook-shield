<?php

use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\ValueObjects\WebhookSource;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;
use WebhookShield\Infrastructure\Buffer\RedisStreamIngestBuffer;

test('recreates the consumer group and retries reading when xreadgroup returns false', function () {
    $source = 'stripe';

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        $source,
        'webhook-shield-test',
    );

    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $redis = mock();

    $redis->shouldReceive('xautoclaim')
        ->once()
        ->with($streamKey, $group, $consumer, 60000, '0-0', 100)
        ->andReturn(['0-0', []]);

    $redis->shouldReceive('xreadgroup')
        ->twice()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andReturn(false, []);

    $redis->shouldReceive('xgroup')
        ->twice()
        ->with('CREATE', $streamKey, $group, '0', true)
        ->andReturn(true);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: 'webhook-shield-test-consumers',
    );

    expect($drainer->drain($source))->toBe(0);
});

test('reclaims stale messages using the Predis command API', function () {
    $source = 'stripe';

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        $source,
        'webhook-shield-test',
    );

    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $redis = mock(PredisConnection::class);

    // Create the consumer group.
    $redis->shouldReceive('command')
        ->once()
        ->with('XGROUP', [
            'CREATE',
            $streamKey,
            $group,
            '0',
            'MKSTREAM',
        ])
        ->andReturn(true);

    // Reclaim stale messages using Predis.
    $redis->shouldReceive('command')
        ->once()
        ->with('XAUTOCLAIM', [
            $streamKey,
            $group,
            $consumer,
            60000,
            '0-0',
            'COUNT',
            100,
        ])
        ->andReturn(['0-0', []]);

    // No new messages are available.
    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andReturn([]);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect($drainer->drain($source))->toBe(0);
});

test('logs a warning and returns zero when stale message reclamation fails', function () {
    $source = 'stripe';

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        $source,
        'webhook-shield-test',
    );

    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $exception = new RuntimeException('Redis connection failed.');

    $redis = mock(PredisConnection::class);

    // Create the consumer group.
    $redis->shouldReceive('command')
        ->once()
        ->with('XGROUP', [
            'CREATE',
            $streamKey,
            $group,
            '0',
            'MKSTREAM',
        ])
        ->andReturn(true);

    // Simulate a failure during stale-message reclamation.
    $redis->shouldReceive('command')
        ->once()
        ->with('XAUTOCLAIM', [
            $streamKey,
            $group,
            $consumer,
            60000,
            '0-0',
            'COUNT',
            100,
        ])
        ->andThrow($exception);

    // The drainer should continue reading new messages.
    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andReturn([]);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    Log::shouldReceive('warning')
        ->once()
        ->with(
            'Failed to reclaim stale webhook stream messages.',
            [
                'stream' => $streamKey,
                'consumer_group' => $group,
                'consumer' => $consumer,
                'exception' => RuntimeException::class,
                'message' => 'Redis connection failed.',
            ],
        );

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect($drainer->drain($source))->toBe(0);
});

test('skips stream messages whose fields are not arrays', function () {
    $source = 'stripe';

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        $source,
        'webhook-shield-test',
    );

    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $redis = mock(PredisConnection::class);

    $redis->shouldReceive('command')
        ->once()
        ->with('XGROUP', [
            'CREATE',
            $streamKey,
            $group,
            '0',
            'MKSTREAM',
        ])
        ->andReturn(true);

    $redis->shouldReceive('command')
        ->once()
        ->with('XAUTOCLAIM', [
            $streamKey,
            $group,
            $consumer,
            60000,
            '0-0',
            'COUNT',
            100,
        ])
        ->andReturn([
            '0-0',
            [
                '1796946870844-0' => 'invalid-fields',
            ],
        ]);

    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andReturn([]);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect($drainer->drain($source))->toBe(0);
});

test('recreates the consumer group and retries reading when Predis throws NOGROUP', function () {
    $source = 'stripe';

    $streamKey = RedisStreamIngestBuffer::streamKeyFor(
        $source,
        'webhook-shield-test',
    );

    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $redis = mock(PredisConnection::class);

    // Initial consumer group creation.
    $redis->shouldReceive('command')
        ->twice()
        ->with('XGROUP', [
            'CREATE',
            $streamKey,
            $group,
            '0',
            'MKSTREAM',
        ])
        ->andReturn(true);

    // No stale messages to reclaim.
    $redis->shouldReceive('command')
        ->once()
        ->with('XAUTOCLAIM', [
            $streamKey,
            $group,
            $consumer,
            60000,
            '0-0',
            'COUNT',
            100,
        ])
        ->andReturn(['0-0', []]);

    // First read throws NOGROUP.
    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andThrow(new RuntimeException('NOGROUP No such consumer group'));

    // Second read succeeds after the consumer group is recreated.
    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andReturn([]);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect($drainer->drain($source))->toBe(0);
});

test('rethrows Redis exceptions that are not NOGROUP errors', function () {
    $streamKey = 'webhook-shield-test:{stripe}:stream';
    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $exception = new RuntimeException('Redis connection failed.');

    $redis = mock(PhpRedisConnection::class);

    // Initial consumer group creation.
    $redis->shouldReceive('xgroup')
        ->once()
        ->with('CREATE', $streamKey, $group, '0', true)
        ->andReturn(true);

    // No stale messages to reclaim.
    $redis->shouldReceive('xautoclaim')
        ->once()
        ->with($streamKey, $group, $consumer, 60000, '0-0', 100)
        ->andReturn(['0-0', []]);

    // A non-NOGROUP exception should be rethrown.
    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andThrow($exception);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect(fn () => $drainer->drain(
        source: WebhookSource::Stripe->value,
    ))->toThrow(RuntimeException::class, 'Redis connection failed.');
});

test('ignores BUSYGROUP when creating an existing consumer group', function () {
    $streamKey = 'webhook-shield-test:{stripe}:stream';
    $group = 'webhook-shield-test-consumers';
    $consumer = gethostname().'-'.getmypid();

    $redis = mock(PredisConnection::class);

    $redis->shouldReceive('command')
        ->twice()
        ->andReturnUsing(function (string $command, array $arguments) use (
            $streamKey,
            $group,
            $consumer,
        ) {
            if ($command === 'XGROUP') {
                expect($arguments)->toBe([
                    'CREATE',
                    $streamKey,
                    $group,
                    '0',
                    'MKSTREAM',
                ]);

                throw new RuntimeException(
                    'BUSYGROUP Consumer Group name already exists'
                );
            }

            if ($command === 'XAUTOCLAIM') {
                expect($arguments)->toBe([
                    $streamKey,
                    $group,
                    $consumer,
                    60000,
                    '0-0',
                    100,
                ]);

                return ['0-0', []];
            }

            throw new RuntimeException("Unexpected Redis command: {$command}");
        });

    $redis->shouldReceive('xreadgroup')
        ->once()
        ->with($group, $consumer, [$streamKey => '>'], 100)
        ->andReturn([]);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect($drainer->drain(source: WebhookSource::Stripe->value))
        ->toBe(0);
});

test('rethrows Redis exceptions other than BUSYGROUP when creating consumer group', function () {
    $streamKey = 'webhook-shield-test:{stripe}:stream';
    $group = 'webhook-shield-test-consumers';

    $exception = new RuntimeException('Redis connection failed.');

    $redis = mock(PredisConnection::class);

    $redis->shouldReceive('command')
        ->once()
        ->with('XGROUP', [
            'CREATE',
            $streamKey,
            $group,
            '0',
            'MKSTREAM',
        ])
        ->andThrow($exception);

    Redis::shouldReceive('connection')
        ->once()
        ->with('default')
        ->andReturn($redis);

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
        prefix: 'webhook-shield-test',
        consumerGroup: $group,
    );

    expect(fn () => $drainer->drain(source: WebhookSource::Stripe->value))
        ->toThrow(RuntimeException::class, 'Redis connection failed.');
});
