<?php

declare(strict_types=1);

namespace WebhookShield\Domain\ValueObjects;

use JsonException;

final readonly class PayloadRedactor
{
    private const SENSITIVE_KEYS = [
        'secret',
        'token',
        'password',
        'authorization',
        'cookie',
    ];

    public function redact(Payload $payload): Payload
    {
        try {
            $decoded = $payload->decoded();
        } catch (JsonException) {
            return Payload::fromRaw('[INVALID JSON]');
        }

        return Payload::fromDecoded($this->redactValue($decoded));
    }

    private function redactValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];

        foreach ($value as $key => $child) {
            $keyText = strtolower((string) $key);

            $sensitive = collect(self::SENSITIVE_KEYS)
                ->contains(fn (string $sensitiveKey) => str_contains($keyText, $sensitiveKey));

            $redacted[$key] = $sensitive
                ? '[REDACTED]'
                : $this->redactValue($child);
        }

        return $redacted;
    }
}
