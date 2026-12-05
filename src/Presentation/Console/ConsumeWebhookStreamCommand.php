<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use WebhookShield\Infrastructure\Buffer\RedisStreamDrainer;

#[AsCommand(name: 'webhook-shield:consume')]
final class ConsumeWebhookStreamCommand extends Command
{
    protected $signature = 'webhook-shield:consume
                            {--source=* : Specific provider(s) to consume (defaults to all configured sources)}
                            {--batch=100 : Max messages to read per batch}
                            {--block=2000 : Milliseconds to block waiting for new messages in daemon mode}
                            {--once : Drain currently available messages and exit (ideal for scheduler fallback)}';

    protected $description = 'Flushes buffered webhooks from Redis Streams into the database and dispatches processing jobs';

    private bool $shouldQuit = false;

    public function handle(RedisStreamDrainer $drainer): int
    {
        $sources = $this->resolveSources();

        if ($sources === []) {
            $this->warn('No webhook sources configured to consume.');

            return self::SUCCESS;
        }

        $batchSize = max(1, (int) $this->option('batch'));
        $blockMs = max(0, (int) $this->option('block'));
        $runOnce = (bool) $this->option('once');

        // Single-pass mode (used by Laravel Scheduler safety-net or manual runs)
        if ($runOnce) {
            $total = 0;
            foreach ($sources as $source) {
                $total += $drainer->drain($source, batchSize: $batchSize, maxBatches: 50, blockMs: 0);
            }

            $this->info("Drained {$total} webhook(s) from Redis Streams.");

            return self::SUCCESS;
        }

        // Long-running daemon mode
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->shouldQuit = true;
        });

        $this->info('Listening for buffered webhooks on sources: '.implode(', ', $sources));

        // Only block inside Redis if polling a single source; otherwise cycle non-blocking with a short sleep
        $perSourceBlockMs = count($sources) === 1 ? $blockMs : 0;

        while (! $this->shouldQuit) {
            $drainedInCycle = 0;

            foreach ($sources as $source) {
                // @phpstan-ignore if.alwaysFalse
                if ($this->shouldQuit) {
                    break;
                }

                $drainedInCycle += $drainer->drain(
                    source: $source,
                    batchSize: $batchSize,
                    maxBatches: 10,
                    blockMs: $perSourceBlockMs,
                );
            }

            // Avoid busy-spinning CPU when polling multiple streams non-blockingly
            // @phpstan-ignore booleanNot.alwaysTrue
            if ($drainedInCycle === 0 && $perSourceBlockMs === 0 && ! $this->shouldQuit) {
                usleep(250_000); // 250ms
            }
        }

        $this->info('Webhook stream consumer shut down gracefully.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function resolveSources(): array
    {
        /** @var list<string> $explicit */
        $explicit = $this->option('source');

        if ($explicit !== []) {
            // Handle comma-separate values
            return array_values(array_filter(
                array_merge(...array_map(
                    static fn (string $value): array => array_map('trim', explode(',', $value)),
                    $explicit,
                )),
                static fn (string $value): bool => $value !== '',
            ));
        }

        return array_keys((array) config('webhook-shield.sources', []));
    }
}
