<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers\Concerns;

trait ResolvesHeader
{
    /** @param array<string, string|list<string>|null> $headers */
    private function header(array $headers, string $name): ?string
    {
        $lower = strtolower($name);

        // O(1) fast path for standard lowercase header keys (e.g., Symfony/Laravel Request)
        $value = $headers[$lower]
            ?? $headers[$name]
            ?? array_find(
                $headers,
                static fn (mixed $val, int|string $key): bool => strcasecmp((string) $key, $name) === 0
            );

        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            return $value[0] ?? null;
        }

        return null;
    }
}
