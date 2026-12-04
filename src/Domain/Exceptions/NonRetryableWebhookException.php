<?php

declare(strict_types=1);

namespace WebhookShield\Domain\Exceptions;

use RuntimeException;

final class NonRetryableWebhookException extends RuntimeException {}
