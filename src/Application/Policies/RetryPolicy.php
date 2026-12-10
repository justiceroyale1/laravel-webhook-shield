<?php

declare(strict_types=1);

namespace WebhookShield\Application\Policies;

use InvalidArgumentException;

final readonly class RetryPolicy
{
    /** @param list<int> $backoffSeconds */
    public function __construct(
        private array $backoffSeconds,
        private float $jitterPercent = 0.2,
    ) {}

    public function delayForAttempt(int $attemptNumber): int
    {
        $index = max(0, $attemptNumber - 1);
        $lastIndex = array_key_last($this->backoffSeconds);

        $baseDelay = $this->backoffSeconds[$index]
            ?? ($lastIndex === null ? 10 : $this->backoffSeconds[$lastIndex]);

        if ($baseDelay <= 0) {
            return 0;
        }

        if ($this->jitterPercent <= 0.0) {
            return $baseDelay;
        }

        $spread = (int) round($baseDelay * $this->jitterPercent);
        if ($spread <= 0) {
            return $baseDelay;
        }

        return max(1, $baseDelay + random_int(-$spread, $spread));
    }

    public static function fromConfig(mixed $configured, float $jitterPercent = 0.2): self
    {
        if (! is_array($configured) || $configured === []) {
            throw new InvalidArgumentException('webhook-shield.backoff_seconds must be a non-empty array.');
        }

        if ($jitterPercent < 0.0 || $jitterPercent > 1.0) {
            throw new InvalidArgumentException('Jitter percent must be between 0.0 and 1.0.');
        }

        $backoff = [];
        foreach ($configured as $delay) {
            if (! is_int($delay) && (! is_string($delay) || ! ctype_digit($delay))) {
                throw new InvalidArgumentException('Backoff values must be non-negative integers.');
            }

            $value = filter_var($delay, FILTER_VALIDATE_INT);

            if ($value === false) {
                throw new InvalidArgumentException('Backoff value exceeds the maximum supported integer.');
            }

            if ($value < 0) {
                throw new InvalidArgumentException('Backoff values must be non-negative integers.');
            }

            $backoff[] = $value;
        }

        return new self($backoff, $jitterPercent);
    }
}
