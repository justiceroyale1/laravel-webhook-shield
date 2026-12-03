<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers;

use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;

final readonly class ShopifySignatureVerifier implements SignatureVerifierContract
{
    public function verify(string $payload, array $headers, string $secret): bool
    {
        $header = $this->header($headers, strtolower(WebhookHeader::ShopifySignature->value));
        if ($header === null || $header === '') {
            return false;
        }

        $signature = base64_decode($header, true);
        if ($signature === false) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $payload, $secret, true), $signature);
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
