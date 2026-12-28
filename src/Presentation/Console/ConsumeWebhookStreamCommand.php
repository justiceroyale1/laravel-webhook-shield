<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use WebhookShield\Application\Actions\ConsumeWebhookStreamAction;
use WebhookShield\Domain\Exceptions\StreamConnectionLostException;
use WebhookShield\Presentation\Console\Contracts\SignalRegistrarContract;

#[AsCommand(name: 'webhook-shield:consume')]
final class ConsumeWebhookStreamCommand extends Command
{
    protected $signature = 'webhook-shield:consume
                            {--source=* : Specific provider(s) to consume (defaults to all configured sources)}
                            {--batch=100 : Max messages to read per batch}
                            {--block=2000 : Milliseconds to block waiting for new messages in daemon mode}
                            {--max-time=0 : Seconds to run before stopping in daemon mode (0 = no limit)}
                            {--once : Drain currently available messages and exit (ideal for scheduler fallback)}';

    protected $description = 'Flushes buffered webhooks from Redis Streams into the database and dispatches processing jobs';

    private bool $shouldQuit = false;

    public function handle(
        ConsumeWebhookStreamAction $action,
        SignalRegistrarContract $signalRegistrar,
    ): int {
        $sources = $this->resolveSources();

        if ($sources === []) {
            $this->warn('No webhook sources configured to consume.');

            return self::SUCCESS;
        }

        $batchSize = max(1, (int) $this->option('batch'));
        $blockMs = max(0, (int) $this->option('block'));
        $maxTime = max(0, (int) $this->option('max-time'));
        $runOnce = (bool) $this->option('once');
        $startedAt = hrtime(true);

        if (! $runOnce) {
            $signalRegistrar->register(
                [SIGTERM, SIGINT],
                function (int $signal): void {
                    $this->shouldQuit = true;
                },
            );

            $this->info(
                'Listening for buffered webhooks on sources: '.implode(', ', $sources)
            );
        }

        $total = $action->execute(
            sources: $sources,
            batchSize: $batchSize,
            blockMs: $blockMs,
            once: $runOnce,
            shouldQuit: fn (): bool => $this->shouldQuit
                || ($maxTime > 0 && hrtime(true) - $startedAt >= $maxTime * 1_000_000_000),
            onConnectionLost: function (StreamConnectionLostException $exception, int $delaySeconds): void {
                $this->warn("Redis is unavailable ({$exception->getMessage()}). Trying again in {$delaySeconds}s.");
            },
        );

        if ($runOnce) {
            $this->info("Drained {$total} webhook(s) from Redis Streams.");

            return self::SUCCESS;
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
