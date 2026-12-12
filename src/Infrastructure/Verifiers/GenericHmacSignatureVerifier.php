<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Verifiers;

use InvalidArgumentException;
use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;

final readonly class GenericHmacSignatureVerifier implements SignatureVerifierContract
{
    public function __construct(
        private string $headerName = WebhookHeader::GenericSignature->value,
        private string $algorithm = 'sha256',
        private string $encoding = 'hex',
        private ?string $prefix = null,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     */
    public function verify(string $payload, array $headers, string $secret): bool
    {
        $header = null;
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, $this->headerName) === 0) {
                $header = is_string($value) ? $value : (is_array($value) ? ($value[0] ?? null) : null);
                break;
            }
        }

        if (! is_string($header) || $header === '' || ! in_array($this->algorithm, hash_hmac_algos(), true)) {
            return false;
        }

        if ($this->prefix !== null) {
            if (! str_starts_with($header, $this->prefix)) {
                return false;
            }
            $header = substr($header, strlen($this->prefix));
        }

        $binary = hash_hmac($this->algorithm, $payload, $secret, true);
        $expected = match ($this->encoding) {
            'hex' => bin2hex($binary),
            'base64' => base64_encode($binary),
            default => throw new InvalidArgumentException('Unsupported HMAC signature encoding.'),
        };

        return hash_equals($expected, $header);
    }
}
