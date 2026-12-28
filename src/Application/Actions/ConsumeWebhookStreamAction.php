<?php

declare(strict_types=1);

namespace WebhookShield\Application\Actions;

use Closure;
use Illuminate\Support\Facades\Log;
use WebhookShield\Application\Contracts\WebhookStreamDrainerContract;
use WebhookShield\Domain\Exceptions\StreamConnectionLostException;

final readonly class ConsumeWebhookStreamAction
{
    private const int MAX_RECONNECT_DELAY_SECONDS = 10;

    public function __construct(
        private WebhookStreamDrainerContract $drainer,
    ) {}

    /**
     * @param  list<string>  $sources
     * @param  (Closure(): bool)|null  $shouldQuit
     * @param  (Closure(int): void)|null  $sleep
     * @param  (Closure(StreamConnectionLostException, int): void)|null  $onConnectionLost  Receives the failure and the seconds until the next attempt
     */
    public function execute(
        array $sources,
        int $batchSize = 100,
        int $blockMs = 2000,
        bool $once = false,
        ?Closure $shouldQuit = null,
        ?Closure $sleep = null,
        ?Closure $onConnectionLost = null,
    ): int {
        if ($once) {
            return $this->drainOnce($sources, $batchSize);
        }

        $quitCallback = $shouldQuit;
        $sleepCallback = $sleep;

        if ($quitCallback === null) {
            $quitCallback = static function (): bool {
                return false;
            };
        }

        if ($sleepCallback === null) {
            $sleepCallback = static function (int $microseconds): void {
                usleep($microseconds);
            };
        }

        $this->consumeContinuously(
            sources: $sources,
            batchSize: $batchSize,
            blockMs: $blockMs,
            shouldQuit: $quitCallback,
            sleep: $sleepCallback,
            onConnectionLost: $onConnectionLost,
        );

        return 0;
    }

    /**
     * @param  list<string>  $sources
     */
    private function drainOnce(array $sources, int $batchSize): int
    {
        $total = 0;

        foreach ($sources as $source) {
            $total += $this->drainer->drain(
                source: $source,
                batchSize: $batchSize,
                maxBatches: 50,
                blockMs: 0,
            );
        }

        return $total;
    }

    /**
     * @param  list<string>  $sources
     * @param  Closure(): bool  $shouldQuit
     * @param  Closure(int): void  $sleep
     * @param  (Closure(StreamConnectionLostException, int): void)|null  $onConnectionLost
     */
    private function consumeContinuously(
        array $sources,
        int $batchSize,
        int $blockMs,
        Closure $shouldQuit,
        Closure $sleep,
        ?Closure $onConnectionLost,
    ): void {
        $perSourceBlockMs = count($sources) === 1 ? $blockMs : 0;
        $failedAttempts = 0;

        while (! $this->shouldQuit($shouldQuit)) {
            try {
                $drainedInCycle = $this->drainCycle($sources, $batchSize, $perSourceBlockMs, $shouldQuit);
            } catch (StreamConnectionLostException $exception) {
                $failedAttempts++;
                $delaySeconds = $this->reconnectDelay($failedAttempts);

                if ($failedAttempts === 1) {
                    Log::warning('Webhook stream consumer lost its Redis connection and will keep trying to reconnect.', [
                        'message' => $exception->getMessage(),
                    ]);
                }

                if ($onConnectionLost !== null) {
                    $onConnectionLost($exception, $delaySeconds);
                }

                $sleep($delaySeconds * 1_000_000);

                continue;
            }

            if ($failedAttempts > 0) {
                Log::info('Webhook stream consumer reconnected to Redis.', [
                    'failed_attempts' => $failedAttempts,
                ]);
                $failedAttempts = 0;
            }

            if (
                $drainedInCycle === 0
                && $perSourceBlockMs === 0
                && ! $this->shouldQuit($shouldQuit)
            ) {
                $sleep(250_000);
            }
        }
    }

    /**
     * @param  list<string>  $sources
     * @param  Closure(): bool  $shouldQuit
     */
    private function drainCycle(array $sources, int $batchSize, int $blockMs, Closure $shouldQuit): int
    {
        $drained = 0;

        foreach ($sources as $source) {
            if ($this->shouldQuit($shouldQuit)) {
                break;
            }

            $drained += $this->drainer->drain(
                source: $source,
                batchSize: $batchSize,
                maxBatches: 10,
                blockMs: $blockMs,
            );
        }

        return $drained;
    }

    /**
     * Doubles from one second, capped so webhooks do not wait long once Redis is back.
     */
    private function reconnectDelay(int $failedAttempts): int
    {
        return min(2 ** min($failedAttempts - 1, 10), self::MAX_RECONNECT_DELAY_SECONDS);
    }

    /**
     * @phpstan-impure
     *
     * @param  Closure(): bool  $shouldQuit
     */
    private function shouldQuit(Closure $shouldQuit): bool
    {
        return $shouldQuit();
    }
}
