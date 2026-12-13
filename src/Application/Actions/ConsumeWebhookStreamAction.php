<?php

declare(strict_types=1);

namespace WebhookShield\Application\Actions;

use Closure;
use WebhookShield\Application\Contracts\WebhookStreamDrainerContract;

final readonly class ConsumeWebhookStreamAction
{
    public function __construct(
        private WebhookStreamDrainerContract $drainer,
    ) {}

    /**
     * @param  list<string>  $sources
     * @param  (Closure(): bool)|null  $shouldQuit
     * @param  (Closure(int): void)|null  $sleep
     */
    public function execute(
        array $sources,
        int $batchSize = 100,
        int $blockMs = 2000,
        bool $once = false,
        ?Closure $shouldQuit = null,
        ?Closure $sleep = null,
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
     */
    private function consumeContinuously(
        array $sources,
        int $batchSize,
        int $blockMs,
        Closure $shouldQuit,
        Closure $sleep,
    ): void {
        $perSourceBlockMs = count($sources) === 1 ? $blockMs : 0;

        while (! $this->shouldQuit($shouldQuit)) {
            $drainedInCycle = 0;

            foreach ($sources as $source) {
                if ($this->shouldQuit($shouldQuit)) {
                    break;
                }

                $drainedInCycle += $this->drainer->drain(
                    source: $source,
                    batchSize: $batchSize,
                    maxBatches: 10,
                    blockMs: $perSourceBlockMs,
                );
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
     * @phpstan-impure
     *
     * @param  Closure(): bool  $shouldQuit
     */
    private function shouldQuit(Closure $shouldQuit): bool
    {
        return $shouldQuit();
    }
}
