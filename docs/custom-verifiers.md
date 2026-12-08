# Custom Signature Verifiers

Webhook Shield ships with built-in signature verifiers for **Stripe**, **GitHub**, and **Shopify**. To receive webhooks from any other provider (such as Paystack, Flutterwave, or Paddle), implement `WebhookShield\Application\Contracts\SignatureVerifierContract`.

## The `SignatureVerifierContract` Interface

Every verifier must implement a single `verify` method that validates the raw HTTP request payload against the incoming headers and configured secret:

```php
<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

interface SignatureVerifierContract
{
    /** @param array<string,string|list<string>|null> $headers */
    public function verify(string $payload, array $headers, string $secret): bool;
}
```

### Parameters

- **`$payload`**: The raw, unparsed HTTP request body (`string`). Always verify signatures against this raw string—never re-encode a decoded JSON array.
- **`$headers`**: Associative array of request headers where values may be a `string`, a `list<string>`, or `null`. Header names should be matched case-insensitively.
- **`$secret`**: The signing secret configured under `sources.{source}.secret`.

---

## Example: Paystack Signature Verifier

Paystack signs webhooks using **HMAC-SHA512** and sends a `Paystack-Signature` header formatted as:

```text
Paystack-Signature: t=1760270400,v1=whk_3f9a1c2e:9d1b...e47a
```

- `t` is the Unix timestamp (in seconds) when Paystack signed the event, with a `300`-second replay tolerance.
- Each `v1` entry is formatted as `<key_id>:<signature>`, where `<signature>` is a 128-character lowercase hex HMAC-SHA512 digest of `"{$timestamp}.{$payload}"` signed with your webhook signing secret (`whsec_...`). Multiple `v1` entries may be present during secret rotation.
- During migration from legacy secret-key signing, Paystack also sends `X-Paystack-Signature` (a 128-character hex HMAC-SHA512 digest of `$payload` without a timestamp).

Create `app/Webhooks/Verifiers/PaystackSignatureVerifier.php` using Webhook Shield's built-in `ResolvesHeader` trait for fast, case-insensitive header lookups:

```php
<?php

declare(strict_types=1);

namespace App\Webhooks\Verifiers;

use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Infrastructure\Verifiers\Concerns\ResolvesHeader;

final readonly class PaystackSignatureVerifier implements SignatureVerifierContract
{
    use ResolvesHeader;

    public function __construct(private int $timestampTolerance = 300) {}

    public function verify(string $payload, array $headers, string $secret): bool
    {
        if ($secret === '') {
            return false;
        }

        // 1. Primary: verify timestamped Paystack-Signature (signed with whsec_...)
        $signatureHeader = $this->header($headers, 'paystack-signature');

        if ($signatureHeader !== null && $this->verifyTimestampedSignature($payload, $signatureHeader, $secret)) {
            return true;
        }

        // 2. Fallback: verify legacy X-Paystack-Signature (signed with sk_...)
        $legacyHeader = $this->header($headers, 'x-paystack-signature');

        if ($legacyHeader !== null && preg_match('/\A[a-fA-F0-9]{128}\z/', $legacyHeader) === 1) {
            $expected = hash_hmac('sha512', $payload, $secret);

            return hash_equals($expected, strtolower($legacyHeader));
        }

        return false;
    }


    private function verifyTimestampedSignature(string $payload, string $header, string $secret): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);

            if ($key === 't' && ctype_digit((string) $value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && is_string($value) && str_contains($value, ':')) {
                [, $hex] = explode(':', $value, 2);

                if (preg_match('/\A[a-fA-F0-9]{128}\z/', $hex) === 1) {
                    $signatures[] = strtolower($hex);
                }
            }
        }

        if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > $this->timestampTolerance) {
            return false;
        }

        $expected = hash_hmac('sha512', $timestamp.'.'.$payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
```

---

## Registering Your Custom Verifier

Add your new provider under `sources` in `config/webhook-shield.php`:

```php
use App\Webhooks\HandlePaystackWebhook;
use App\Webhooks\Verifiers\PaystackSignatureVerifier;
use WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor;

'sources' => [
    // ...

    'paystack' => [
        'enabled' => true,
        'verifier' => PaystackSignatureVerifier::class,
        'secret' => env('PAYSTACK_WEBHOOK_SECRET'), // whsec_...
        'idempotency_extractor' => SourceIdempotencyKeyExtractor::class,
        'headers' => ['Paystack-Signature', 'X-Paystack-Signature'],
        'event_type_payload_field' => 'event',
        'rate_limit' => '5000/minute',
        'max_attempts' => 5,
        'handler' => HandlePaystackWebhook::class,
    ],
],
```

Once registered, configure your Paystack webhook URL via the Webhook Endpoints API to send events to:

    POST /webhook-shield/ingest/paystack

---

## Security Best Practices

1. **Use constant-time comparison:** Always compare computed hashes with `hash_equals(expected, signature)` instead of `===` to prevent timing attacks.
2. **Match headers case-insensitively:** HTTP proxies and CDNs frequently normalize header casing (e.g., `paystack-signature` vs `Paystack-Signature`). Use the `ResolvesHeader` trait or `strcasecmp()` when looking up header keys.
3. **Support multiple signatures during key rotation:** When rotating webhook secrets, providers like Paystack include multiple `v1` entries in the header; check every valid signature entry before rejecting.
4. **Never throw exceptions on invalid signatures:** Return `false` when verification fails so Webhook Shield can cleanly reject the request and log the failure without triggering unhandled error alerts.
