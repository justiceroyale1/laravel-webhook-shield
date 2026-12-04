<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Domain\Entities\WebhookEvent;

interface WebhookHandlerContract
{
    public function handle(WebhookEvent $event): void;
}
