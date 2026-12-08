<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers;

use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\Concerns\ResolvesHeader;

final readonly class ShopifySignatureVerifier implements SignatureVerifierContract
{
    use ResolvesHeader;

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
}
