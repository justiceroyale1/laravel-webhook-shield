<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Buffer;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Queue;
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
        -- KEYS[4]: follow-up drain key (e.g., webhook-shield:{stripe}:drain_follow_up)
        -- ARGV[1]: idempotency TTL in seconds (e.g., 86400)
        -- ARGV[2]: event UUID
        -- ARGV[3]: source
        -- ARGV[4]: event type
        -- ARGV[5]: idempotency key value
        -- ARGV[6]: JSON-encoded relevant headers
        -- ARGV[7]: raw payload string
        -- ARGV[8]: approximate max stream length (e.g., 100000)
        -- ARGV[9]: "1" if queue consumer should be kicked, "0" if dedicated daemon is used

        local existing = redis.call('SET', KEYS[1], ARGV[2], 'EX', ARGV[1], 'NX', 'GET')
        if existing then
            return {0, existing, nil, 0}
        end

        local streamId = redis.call('XADD', KEYS[2], 'MAXLEN', '~', tonumber(ARGV[8]), '*',
            'event_id', ARGV[2],
            'source', ARGV[3],
            'event_type', ARGV[4],
            'idempotency_key', ARGV[5],
            'headers', ARGV[6],
            'payload', ARGV[7]
        )

        local shouldDispatch = 0
        if ARGV[9] == '1' then
            if redis.call('SET', KEYS[3], '1', 'EX', 1, 'NX') then
                shouldDispatch = 1
            elseif redis.call('SET', KEYS[4], '1', 'EX', 10, 'NX') then
                -- A drain started less than a second ago and may have missed this webhook.
                shouldDispatch = 2
            end
        end

        return {1, ARGV[2], streamId, shouldDispatch}
    LUA;

    private const DISPATCH_DRAIN = 1;

    private const DISPATCH_FOLLOW_UP = 2;

    private string $connectionName;

    private string $prefix;

    private int $defaultTtl;

    private int $maxStreamLength;

    private bool $useQueueDrainer;

    private ?string $queueConnection;

    private string $queueName;

    public function __construct(
        ?string $connectionName = null,
        ?string $prefix = null,
        ?int $defaultTtl = null,
        ?int $maxStreamLength = null,
        ?bool $useQueueDrainer = null,
        ?string $queueConnection = null,
        ?string $queueName = null,
    ) {
        $this->connectionName = $connectionName ?? (string) config('webhook-shield.redis.connection', 'default');
        $this->prefix = $prefix ?? (string) config('webhook-shield.buffer.prefix', 'webhook-shield');
        $this->defaultTtl = $defaultTtl ?? (int) config('webhook-shield.buffer.idempotency_ttl', 86400);
        $this->maxStreamLength = $maxStreamLength ?? (int) config('webhook-shield.buffer.max_stream_length', 100000);
        $this->useQueueDrainer = $useQueueDrainer ?? (config('webhook-shield.buffer.consumer', 'queue') === 'queue');
        $this->queueConnection = $queueConnection ?? config('webhook-shield.queue.connection');
        $this->queueName = $queueName ?? (string) config('webhook-shield.queue.name', 'default');
    }

    /**
     * Atomically deduplicates and buffers a verified webhook into Redis Streams.
     */
    public function push(
        WebhookEnvelope $envelope,
        ?int $ttlSeconds = null,
    ): BufferIngestionResult {
        $cleanSource = self::sanitizeHashTag($envelope->source);

        $idemKey = "{$this->prefix}:{{$cleanSource}}:idem:{$envelope->idempotencyKey}";
        $streamKey = "{$this->prefix}:{{$cleanSource}}:stream";
        $drainLockKey = "{$this->prefix}:{{$cleanSource}}:drain_lock";

        /** @var array{0: int, 1: string, 2: string|null, 3: int} $result */
        // @phpstan-ignore arguments.count
        $result = $this->connection()->eval(
            self::LUA_INGEST,
            // @phpstan-ignore argument.type
            4,
            // @phpstan-ignore argument.type
            $idemKey,
            $streamKey,
            $drainLockKey,
            self::followUpKeyFor($envelope->source, $this->prefix),
            $ttlSeconds ?? $this->defaultTtl,
            $envelope->eventId,
            $envelope->source,
            $envelope->eventType,
            $envelope->idempotencyKey,
            json_encode($envelope->headers, JSON_THROW_ON_ERROR),
            $envelope->payload,
            $this->maxStreamLength,
            $this->useQueueDrainer ? '1' : '0',
        );

        if ((int) $result[0] !== 1) {
            return BufferIngestionResult::duplicate((string) $result[1]);
        }

        match ((int) $result[3]) {
            self::DISPATCH_DRAIN => DrainWebhookStreamJob::dispatch($envelope->source)
                ->onConnection($this->queueConnection)
                ->onQueue($this->queueName)
                ->afterResponse(),
            self::DISPATCH_FOLLOW_UP => $this->scheduleFollowUpDrain($envelope->source),
            default => null,
        };

        return BufferIngestionResult::accepted(
            eventId: (string) $result[1],
            streamId: (string) $result[2],
        );
    }

    /**
     * Generates the provider-sharded stream key for producers and consumers.
     */
    public static function streamKeyFor(string $source, ?string $prefix = null): string
    {
        $resolvedPrefix = $prefix ?? (string) config('webhook-shield.buffer.prefix', 'webhook-shield');
        $cleanSource = self::sanitizeHashTag($source);

        return "{$resolvedPrefix}:{{$cleanSource}}:stream";
    }

    /**
     * Generates the provider-sharded debounce lock key for queue-triggered draining.
     */
    public static function drainLockKeyFor(string $source, ?string $prefix = null): string
    {
        $resolvedPrefix = $prefix ?? (string) config('webhook-shield.buffer.prefix', 'webhook-shield');
        $cleanSource = self::sanitizeHashTag($source);

        return "{$resolvedPrefix}:{{$cleanSource}}:drain_lock";
    }

    /**
     * Generates the provider-sharded key that marks a follow-up drain as scheduled.
     */
    public static function followUpKeyFor(string $source, ?string $prefix = null): string
    {
        $resolvedPrefix = $prefix ?? (string) config('webhook-shield.buffer.prefix', 'webhook-shield');
        $cleanSource = self::sanitizeHashTag($source);

        return "{$resolvedPrefix}:{{$cleanSource}}:drain_follow_up";
    }

    /**
     * Queues one more drain, a second from now, for webhooks that arrived during the debounce.
     *
     * Runs after the response, and is pushed directly because the job's unique lock may
     * belong to the drain that is running now. The follow-up key already limits it to one.
     */
    private function scheduleFollowUpDrain(string $source): void
    {
        app()->terminating(fn () => rescue(
            fn () => Queue::connection($this->queueConnection)
                ->later(1, new DrainWebhookStreamJob($source), '', $this->queueName),
        ));
    }

    private function connection(): Connection
    {
        return Redis::connection($this->connectionName);
    }

    private static function sanitizeHashTag(string $source): string
    {
        return str_replace(['{', '}'], '', $source);
    }
}
