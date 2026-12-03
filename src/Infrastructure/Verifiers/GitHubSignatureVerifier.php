<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers;

use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;

final readonly class GitHubSignatureVerifier implements SignatureVerifierContract
{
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
