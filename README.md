# Laravel Webhook Shield

Self-hosted webhook ingestion, buffering, retries, and delivery monitoring for Laravel applications.

## Status

Package foundation is under implementation. Batch 1 establishes the Composer package, Testbench/Pest test environment, quality tooling, CI, and isolated frontend build.

## Ingestion and Processing Rate Limits

Webhook Shield deliberately separates webhook acceptance from downstream processing:

- Ingestion verifies a request, extracts its idempotency key, durably persists it, and acknowledges it.
- Source `rate_limit` values such as `120/minute` apply to processing jobs and handler execution, not the ingestion endpoint.
- Valid webhook spikes are buffered in the database/outbox and remain eligible for processing instead of being rejected or lost.
- Processing limiters smooth traffic to application handlers and may delay or retry jobs, but they must not reject or delete already accepted events.
- Limits differ by source because providers and downstream handlers have different burst, concurrency, and throughput characteristics. Each source's configured handler and rate limit can be tuned independently.

Configure a source's processing limit with `sources.{source}.rate_limit`:

```php
'sources' => [
    'stripe' => [
        // Processing limit; accepted Stripe webhooks are never rejected by this limit.
        'rate_limit' => '120/minute',
    ],
],
```

## Development

```bash
composer install
npm install
composer test
composer analyse
composer format
npm run build:package
```
