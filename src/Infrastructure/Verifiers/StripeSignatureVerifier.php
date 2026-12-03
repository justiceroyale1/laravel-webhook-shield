<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers;

use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;

final readonly class StripeSignatureVerifier implements SignatureVerifierContract
{
    public function __construct(private int $timestampTolerance = 300) {}

    public function verify(string $payload, array $headers, string $secret): bool
    {
        $header = $this->header($headers, strtolower(WebhookHeader::StripeSignature->value));
        if ($header === null) {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            [$name, $value] = array_pad(explode('=', $part, 2), 2, null);
            if ($name === 't' && ctype_digit((string) $value)) {
                $timestamp = (int) $value;
            } elseif ($name === 'v1' && is_string($value) && preg_match('/\A[a-fA-F0-9]{64}\z/', $value) === 1) {
                $signatures[] = strtolower($value);
            }
        }

        if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > $this->timestampTolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,string|list<string>|null> $headers */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return is_string($value) ? $value : (is_array($value) ? ($value[0] ?? null) : null);
            }
        }

        return null;
    }
}
