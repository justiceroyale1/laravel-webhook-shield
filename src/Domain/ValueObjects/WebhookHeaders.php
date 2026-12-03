<?php

declare(strict_types=1);

namespace WebhookShield\Domain\ValueObjects;

final readonly class WebhookHeaders
{
    /** @param array<string,string|list<string>|null> $headers */
    private function __construct(private array $headers) {}

    /** @param array<string,string|list<string>|null> $headers */
    public static function fromArray(array $headers): self
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = $value;
        }

        return new self($normalized);
    }

    /** @return array<string,string|list<string>|null> */
    public function all(): array
    {
        return $this->headers;
    }

    /** @return string|list<string>|null */
    public function get(string $name): string|array|null
    {
        $value = $this->headers[strtolower($name)] ?? null;

        return $value;
    }

    public function has(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }
}
