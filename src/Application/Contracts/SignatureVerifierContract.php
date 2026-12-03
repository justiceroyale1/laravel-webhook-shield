<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

interface SignatureVerifierContract
{
    /** @param array<string,string|list<string>|null> $headers */
    public function verify(string $payload, array $headers, string $secret): bool;
}
