<?php

declare(strict_types=1);

namespace WebhookShield\Tests\Support;

use Closure;
use WebhookShield\Presentation\Console\Contracts\SignalRegistrarContract;

final class FakeSignalRegistrar implements SignalRegistrarContract
{
    /** @var list<int> */
    public array $signals = [];

    public ?Closure $callback = null;

    public function register(array $signals, Closure $callback): void
    {
        $this->signals = $signals;
        $this->callback = $callback;
    }

    public function trigger(int $signal): void
    {
        if ($this->callback === null) {
            throw new \LogicException('No signal callback has been registered.');
        }

        ($this->callback)($signal);
    }
}
