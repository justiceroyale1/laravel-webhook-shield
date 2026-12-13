<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Console\Contracts;

use Closure;

interface SignalRegistrarContract
{
    /**
     * @param  list<int>  $signals
     */
    public function register(array $signals, Closure $callback): void;
}
