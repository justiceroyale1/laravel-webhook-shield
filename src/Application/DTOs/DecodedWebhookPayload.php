<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

use JsonException;

final class DecodedWebhookPayload
{
    private bool $attempted = false;

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    public function __construct(public readonly string $raw) {}

    /**
     * Decodes the JSON payload once and caches the associative array in memory.
     *
     * @return array<string, mixed>|null
     */
    public function array(): ?array
    {
        if ($this->attempted) {
            return $this->data;
        }

        $this->attempted = true;

        try {
            $decoded = json_decode($this->raw, true, 512, JSON_THROW_ON_ERROR);
            $this->data = is_array($decoded) ? $decoded : null;
        } catch (JsonException) {
            $this->data = null;
        }

        return $this->data;
    }

    /** Fast top-level or dot-notation lookup without re-decoding. */
    public function get(string $key): mixed
    {
        $data = $this->array();
        if ($data === null) {
            return null;
        }

        // Fast path for top-level keys like 'id' or 'type' (avoids explode() on 95% of webhooks)
        if (! str_contains($key, '.')) {
            return $data[$key] ?? null;
        }

        $current = $data;
        foreach (explode('.', $key) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }
}
