# Custom Idempotency Key Extractors

Webhook Shield prevents duplicate webhook processing by extracting a unique idempotency key from each incoming request. Out of the box, `WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor` supports **Stripe** (`id` payload field), **GitHub** (`X-GitHub-Delivery` header), and **Shopify** (`X-Shopify-Webhook-Id` header).

When integrating a custom provider (such as Paystack, Flutterwave, or Paddle), implement `WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract` to tell Webhook Shield how to identify unique events.

## The `IdempotencyKeyExtractorContract` Interface

Every extractor must implement a single `extract` method that inspects the source name, normalized headers, and decoded payload, returning an `IdempotencyKey` value object or `null`:

```php
<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

interface IdempotencyKeyExtractorContract
{
    public function extract(string $source, WebhookHeaders $headers, DecodedWebhookPayload $payload): ?IdempotencyKey;
}
```

### Parameters & Return Value

- **`$source`**: The configured source key (e.g., `'paystack'`).
- **`$headers`**: A `WebhookHeaders` value object providing case-insensitive header helpers such as `$headers->first('X-Custom-Delivery-Id')`.
- **`$payload`**: A `DecodedWebhookPayload` DTO providing dot-notation access to the decoded JSON body via `$payload->get('data')`.
- **Return Value**: Return `IdempotencyKey::fromString($value)` when a valid identifier is found, or `null` if none is present.

---

## Example: Paystack Idempotency Key Extractor

Paystack does not send a dedicated delivery UUID header, and its `data` payload structure varies across event types—for example, `charge.success` includes `data.id`, `invoice.create` uses `data.invoice_code`, and `customeridentification.failed` uses `data.customer_id`.

To handle every Paystack event type reliably without brittle field fallbacks, combine the top-level `event` name with a **SHA-256 hash of the canonicalized `data` object**. Recursively sorting array keys before encoding guarantees that identical webhook retries always produce the exact same idempotency key.

Create `app/Webhooks/Idempotency/PaystackIdempotencyKeyExtractor.php`:

```php
<?php

declare(strict_types=1);

namespace App\Webhooks\Idempotency;

use InvalidArgumentException;
use JsonException;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

final readonly class PaystackIdempotencyKeyExtractor implements IdempotencyKeyExtractorContract
{
    public function extract(string $source, WebhookHeaders $headers, DecodedWebhookPayload $payload): ?IdempotencyKey
    {
        $event = $payload->get('event');
        $data = $payload->get('data');

        if (! is_string($event) || trim($event) === '' || ! is_array($data) || $data === []) {
            return null;
        }

        $canonicalData = $this->canonicalize($data);

        try {
            $encoded = json_encode($canonicalData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return null;
        }

        $key = sprintf('%s:%s', trim($event), hash('sha256', $encoded));

        try {
            return IdempotencyKey::fromString($key);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = $this->canonicalize($v);
            }
        }

        return $value;
    }
}
```

---

## Registering Your Custom Extractor

Assign your extractor class to `'idempotency_extractor'` under your provider entry in `config/webhook-shield.php`:

```php
use App\Webhooks\HandlePaystackWebhook;
use App\Webhooks\Idempotency\PaystackIdempotencyKeyExtractor;
use App\Webhooks\Verifiers\PaystackSignatureVerifier;

'sources' => [
    // ...

    'paystack' => [
        'enabled' => true,
        'verifier' => PaystackSignatureVerifier::class,
        'secret' => env('PAYSTACK_WEBHOOK_SECRET'),
        'idempotency_extractor' => PaystackIdempotencyKeyExtractor::class,
        'headers' => ['Paystack-Signature', 'X-Paystack-Signature'],
        'event_type_payload_field' => 'event',
        'rate_limit' => '5000/minute',
        'max_attempts' => 5,
        'handler' => HandlePaystackWebhook::class,
    ],
],
```

---

## Best Practices

1. **Prefer provider delivery IDs when available:** If a provider sends a dedicated delivery UUID header (like `X-GitHub-Delivery`), use `\$headers->first(...)` directly—it remains identical across provider retries.
2. **Canonicalize payloads before hashing:** When a provider omits a uniform event ID across event types, recursively sort associative keys (`ksort`) before `json_encode()` so key-order changes on retries do not alter the SHA-256 digest.
3. **Scope keys by event type:** Always prefix payload hashes or resource IDs with the event name (e.g., `charge.success:<hash>`) so distinct lifecycle events never collide.
4. **Guard `IdempotencyKey::fromString()`:** Always validate non-empty strings and catch `InvalidArgumentException` so malformed values safely fall back to `null` rather than failing ingestion.
5. **Tune retention via `buffer.idempotency_ttl`:** By default, extracted keys are cached in Redis for `86400` seconds (24 hours). Adjust `WEBHOOK_SHIELD_IDEMPOTENCY_TTL` if your provider retries failed deliveries over a longer window (for example, Paystack retries live events for up to 72 hours).
