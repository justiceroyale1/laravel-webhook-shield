<?php

declare(strict_types=1);

namespace WebhookShield\Domain\Events;

use WebhookShield\Domain\Entities\WebhookEvent;

final readonly class WebhookDeadLettered
{
    public function __construct(public WebhookEvent $event) {}
}
