<?php

declare(strict_types=1);

namespace WebhookShield\Domain\Exceptions;

use DomainException;
use WebhookShield\Domain\Events\EventStatus;

final class InvalidEventStatusTransition extends DomainException
{
    public static function between(EventStatus $from, EventStatus $to): self
    {
        return new self("Invalid webhook event status transition from {$from->value} to {$to->value}.");
    }
}
