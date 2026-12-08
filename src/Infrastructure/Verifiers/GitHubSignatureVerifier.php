<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers;

use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Infrastructure\Verifiers\Concerns\ResolvesHeader;

final readonly class GitHubSignatureVerifier implements SignatureVerifierContract
{
    use ResolvesHeader;

    public function verify(string $payload, array $headers, string $secret): bool
    {
        $header = $this->header($headers, strtolower(WebhookHeader::GitHubSignature->value));
        if ($header === null || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        $signature = substr($header, 7);
        if (preg_match('/\A[a-fA-F0-9]{64}\z/', $signature) !== 1) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $payload, $secret), strtolower($signature));
    }
}
