<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Buffer;

use Illuminate\Support\Facades\Redis;
use WebhookShield\Application\Contracts\IngestBufferContract;
use WebhookShield\Application\DTOs\BufferIngestionResult;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Infrastructure\Queue\DrainWebhookStreamJob;

final readonly class RedisStreamIngestBuffer implements IngestBufferContract
{
    private const LUA_INGEST = <<<'LUA'
        -- KEYS[1]: idempotency key (e.g., webhook-shield:{stripe}:idem:evt_123)
        -- KEYS[2]: stream key (e.g., webhook-shield:{stripe}:stream)
        -- KEYS[3]: drain debounce lock key (e.g., webhook-shield:{stripe}:drain_lock)
        -- ARGV[1]: idempotency TTL in seconds (e.g., 86400)
        -- ARGV[2]: event UUID
        -- ARGV[3]: serialized JSON envelope
        -- ARGV[4]: approximate max stream length (e.g., 100000)
        -- ARGV[5]: "1" if queue consumer should be kicked, "0" if dedicated daemon is used

        if redis.call('EXISTS', KEYS[1]) == 1 then
            return {0, redis.call('GET', KEYS[1]), nil, 0}
        end

        redis.call('SET', KEYS[1], ARGV[2], 'EX', ARGV[1])
        local streamId = redis.call('XADD', KEYS[2], 'MAXLEN', '~', tonumber(ARGV[4]), '*',
            'event_id', ARGV[2],
            'envelope', ARGV[3]
        )

        local shouldDispatch = 0
        if ARGV[5] == '1' then
            if redis.call('SET', KEYS[3], '1', 'EX', 1, 'NX') then
                shouldDispatch = 1
            end
        end

        return {1, ARGV[2], streamId, shouldDispatch}
    LUA;

    /**
     * Atomically deduplicates and buffers a verified webhook into Redis Streams.
     */
    public function push(
        WebhookEnvelope $envelope,
        ?int $ttlSeconds = null,
    ): BufferIngestionResult {
        $connection = Redis::connection(config('webhook-shield.redis.connection', 'default'));

        $idemKey = $this->buildIdempotencyKey($envelope->source, $envelope->idempotencyKey);
        $streamKey = self::streamKeyFor($envelope->source);
        $drainLockKey = self::drainLockKeyFor($envelope->source);

        $resolvedTtl = $ttlSeconds ?? (int) config('webhook-shield.buffer.idempotency_ttl', 86400);
        $maxStreamLength = (int) config('webhook-shield.buffer.max_stream_length', 100000);
        $useQueueDrainer = config('webhook-shield.buffer.consumer', 'queue') === 'queue';

        /** @var array{0: int, 1: string, 2: string|null, 3: int} $result */
        // @phpstan-ignore arguments.count
        $result = $connection->eval(
            self::LUA_INGEST,
            // @phpstan-ignore argument.type
            3,
            // @phpstan-ignore argument.type
            $idemKey,
            $streamKey,
            $drainLockKey,
            $resolvedTtl,
            $envelope->eventId,
            json_encode($envelope, JSON_THROW_ON_ERROR),
            $maxStreamLength,
            $useQueueDrainer ? '1' : '0',
        );

        if ((int) $result[0] !== 1) {
            return BufferIngestionResult::duplicate((string) $result[1]);
        }

        if ((int) $result[3] === 1) {
            DrainWebhookStreamJob::dispatch($envelope->source)
                ->onConnection(config('webhook-shield.queue.connection'))
                ->onQueue(config('webhook-shield.queue.name', 'default'));
        }

        return BufferIngestionResult::accepted(
            eventId: (string) $result[1],
            streamId: (string) $result[2],
        );
    }

    /**
     * Generates the provider-sharded idempotency key.
     */
    private function buildIdempotencyKey(string $source, string $idempotencyKey): string
    {
        $prefix = config('webhook-shield.buffer.prefix', 'webhook-shield');
        $cleanSource = self::sanitizeHashTag($source);

        return "{$prefix}:{{$cleanSource}}:idem:{$idempotencyKey}";
    }

    /**
     * Generates the provider-sharded stream key for producers and consumers.
     */
    public static function streamKeyFor(string $source): string
    {
        $prefix = config('webhook-shield.buffer.prefix', 'webhook-shield');
        $cleanSource = self::sanitizeHashTag($source);

        return "{$prefix}:{{$cleanSource}}:stream";
    }

    /**
     * Generates the provider-sharded debounce lock key for queue-triggered draining.
     */
    public static function drainLockKeyFor(string $source): string
    {
        $prefix = config('webhook-shield.buffer.prefix', 'webhook-shield');
        $cleanSource = self::sanitizeHashTag($source);

        return "{$prefix}:{{$cleanSource}}:drain_lock";
    }

    private static function sanitizeHashTag(string $source): string
    {
        return str_replace(['{', '}'], '', $source);
    }
}
