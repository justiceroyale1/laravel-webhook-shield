<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console;

use Closure;
use RuntimeException;
use WebhookShield\Presentation\Console\Contracts\SignalRegistrarContract;

final class NativeSignalRegistrar implements SignalRegistrarContract
{
    private readonly Closure $functionExists;

    public function __construct(?Closure $functionExists = null)
    {
        $this->functionExists = $functionExists ?? function_exists(...);
    }

    public function register(array $signals, Closure $callback): void
    {
        if (! ($this->functionExists)('pcntl_signal')) {
            throw new RuntimeException(
                'The PCNTL extension is required for daemon signal handling.'
            );
        }

        foreach ($signals as $signal) {
            pcntl_signal($signal, $callback);
        }
    }
}
