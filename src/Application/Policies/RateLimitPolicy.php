<?php

declare(strict_types=1);

namespace WebhookShield\Application\Policies;

use InvalidArgumentException;

final readonly class RateLimitPolicy
{
    public function __construct(public int $limit, public int $decaySeconds) {}

    public static function parse(string $expression): self
    {
        if (! preg_match('/^(\d+)\/((?:second|minute|hour)s?)$/', strtolower(trim($expression)), $matches)) {
            throw new InvalidArgumentException("Invalid webhook rate limit expression: [$expression].");
        }

        $limit = (int) $matches[1];
        if ($limit < 1) {
            throw new InvalidArgumentException('Webhook rate limit must be at least 1.');
        }

        $unit = rtrim($matches[2], 's');
        $decay = match ($unit) {
            'second' => 1,
            'minute' => 60,
            'hour' => 3600,
            default => throw new InvalidArgumentException("Unsupported webhook rate limit unit: [$matches[2]]."),
        };

        return new self($limit, $decay);
    }
}
