<?php

declare(strict_types=1);

namespace WebhookShield\Application\Policies;

use InvalidArgumentException;

final readonly class RetryPolicy
{
    /** @param list<int> $backoffSeconds */
    public function __construct(private array $backoffSeconds) {}

    public function delayForAttempt(int $attemptNumber): int
    {
        $index = max(0, $attemptNumber - 1);
        if (isset($this->backoffSeconds[$index])) {
            return $this->backoffSeconds[$index];
        }

        $lastIndex = array_key_last($this->backoffSeconds);

        return $lastIndex === null ? 10 : $this->backoffSeconds[$lastIndex];
    }

    public static function fromConfig(mixed $configured): self
    {
        if (! is_array($configured) || $configured === []) {
            throw new InvalidArgumentException('webhook-shield.backoff_seconds must be a non-empty array.');
        }

        $backoff = [];
        foreach ($configured as $delay) {
            if (! is_int($delay) && ! ctype_digit((string) $delay)) {
                throw new InvalidArgumentException('Backoff values must be non-negative integers.');
            }

            $value = (int) $delay;
            if ($value < 0) {
                throw new InvalidArgumentException('Backoff values must be non-negative integers.');
            }

            $backoff[] = $value;
        }

        return new self($backoff);
    }
}
