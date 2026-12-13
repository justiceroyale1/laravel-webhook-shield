<?php

declare(strict_types=1);

namespace WebhookShield\Tests\Support;

use Closure;
use WebhookShield\Application\Contracts\WebhookStreamDrainerContract;

final class FakeWebhookStreamDrainer implements WebhookStreamDrainerContract
{
    /**
     * @var list<array{
     *     source: string,
     *     batchSize: int,
     *     maxBatches: int,
     *     blockMs: int
     * }>
     */
    public array $calls = [];

    /** @var list<int> */
    public array $results = [];

    /** @var Closure(string, int): void|null */
    public ?Closure $afterDrain = null;

    public function drain(
        string $source,
        int $batchSize = 100,
        int $maxBatches = 10,
        int $blockMs = 0,
    ): int {
        $this->calls[] = [
            'source' => $source,
            'batchSize' => $batchSize,
            'maxBatches' => $maxBatches,
            'blockMs' => $blockMs,
        ];

        if ($this->afterDrain !== null) {
            ($this->afterDrain)($source, count($this->calls));
        }

        return array_shift($this->results) ?? 0;
    }
}
