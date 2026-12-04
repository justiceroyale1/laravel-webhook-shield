<?php

declare(strict_types=1);

namespace WebhookShield\Application\Policies;

use Throwable;
use WebhookShield\Domain\Exceptions\NonRetryableWebhookException;
use WebhookShield\Domain\Exceptions\RetryableWebhookException;

final class ExceptionClassifier
{
    public function retryable(Throwable $exception): bool
    {
        return match (true) {
            $exception instanceof NonRetryableWebhookException => false,
            $exception instanceof RetryableWebhookException => true,
            default => true,
        };
    }
}
