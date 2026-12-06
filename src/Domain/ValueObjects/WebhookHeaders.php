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

    /**
     * Fast-path constructor when keys are already guaranteed lowercase (e.g., Symfony HeaderBag).
     *
     * @param  array<string,string|list<string>|null>  $headers
     */
    public static function fromLowercasedArray(array $headers): self
    {
        return new self($headers);
    }

    /** @return array<string,string|list<string>|null> */
    public function all(): array
    {
        return $this->headers;
    }

    /** @return string|list<string>|null */
    public function get(string $name): string|array|null
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function first(string $name): ?string
    {
        $value = $this->headers[strtolower($name)] ?? null;

        return is_string($value) ? $value : ($value[0] ?? null);
    }

    public function has(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headers);
    }

    /** @param list<string> $names */
    public function only(array $names): self
    {
        $filtered = [];

        foreach ($names as $name) {
            $lower = strtolower($name);
            if (array_key_exists($lower, $this->headers)) {
                $filtered[$lower] = $this->headers[$lower];
            }
        }

        return new self($filtered);
    }
}
