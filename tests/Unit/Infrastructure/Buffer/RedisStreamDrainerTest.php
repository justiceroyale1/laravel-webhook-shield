<?php

use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Exceptions\StreamConnectionLostException;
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

test('drops the connection and reports it as lost when Redis is unavailable', function (Throwable $failure) {
    Redis::shouldReceive('connection')->once()->with('default')->andThrow($failure);
    Redis::shouldReceive('purge')->once()->with('default');

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
    );

    try {
        $drainer->drain('stripe');
    } catch (StreamConnectionLostException $exception) {
        expect($exception->getMessage())->toBe($failure->getMessage())
            ->and($exception->getPrevious())->toBe($failure);

        return;
    }

    $this->fail('The lost connection was not reported.');
})->with([
    'connection refused' => [new RedisException('Connection refused')],
    'connection dropped' => [new RedisException('Redis server went away')],
    'read timeout' => [new RedisException('read error on connection to 127.0.0.1:6379')],
    'Redis loading its data after a restart' => [new RedisException('LOADING Redis is loading the dataset in memory')],
    'replica during failover' => [new RedisException("READONLY You can't write against a read only replica.")],
    'host name not resolving' => [new ErrorException('Redis::connect(): php_network_getaddresses: getaddrinfo for redis failed: Name or service not known')],
    'broken pipe' => [new ErrorException('Redis::xgroup(): Send of 96 bytes failed with errno=32 Broken pipe')],
]);

test('does not report other failures as a lost connection', function (Throwable $failure) {
    Redis::shouldReceive('connection')->once()->with('default')->andThrow($failure);
    Redis::shouldReceive('purge')->never();

    $drainer = new RedisStreamDrainer(
        events: app(WebhookRepositoryContract::class),
        connectionName: 'default',
    );

    expect(fn () => $drainer->drain('stripe'))
        ->toThrow($failure::class, $failure->getMessage());
})->with([
    'wrong password' => [new RedisException('WRONGPASS invalid username-password pair or user is disabled.')],
    'missing password' => [new RedisException('NOAUTH Authentication required.')],
    'wrong key type' => [new RedisException('WRONGTYPE Operation against a key holding the wrong kind of value')],
    'unrelated warning' => [new ErrorException('Undefined array key 1')],
    'database failure' => [new RuntimeException('SQLSTATE[HY000] [2002] Connection refused')],
]);
