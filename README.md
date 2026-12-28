# Laravel Webhook Shield

[![Latest Version](https://img.shields.io/packagist/v/justiceroyale1/laravel-webhook-shield.svg?style=flat-square)](https://packagist.org/packages/justiceroyale1/laravel-webhook-shield)
[![PHP Version](https://img.shields.io/packagist/php-v/justiceroyale1/laravel-webhook-shield.svg?style=flat-square)](https://packagist.org/packages/justiceroyale1/laravel-webhook-shield)
[![Laravel](https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20?logo=laravel&logoColor=white&style=flat-square)](https://laravel.com)
[![License](https://img.shields.io/packagist/l/justiceroyale1/laravel-webhook-shield.svg?style=flat-square)](https://github.com/justiceroyale1/laravel-webhook-shield/blob/main/LICENSE.md)
[![Tests](https://github.com/justiceroyale1/laravel-webhook-shield/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/justiceroyale1/laravel-webhook-shield/actions/workflows/ci.yml)
[![Coverage](https://codecov.io/gh/justiceroyale1/laravel-webhook-shield/branch/main/graph/badge.svg)](https://codecov.io/gh/justiceroyale1/laravel-webhook-shield)

Self-hosted webhook ingestion, Redis Stream buffering, transactional outbox relay, rate-limits, and delivery monitoring for Laravel.

## Key Features

- **Decoupled Ingestion & Processing:** Verifies cryptographic signatures, extracts idempotency keys, acknowledges requests with `202 Accepted` immediately, and buffers payloads for asynchronous processing.
- **Built-in Provider Verifiers:** Ships out-of-the-box with signature verifiers and idempotency extractors for **Stripe**, **GitHub**, and **Shopify** (with configurable timestamp skew protection).
- **Dual Buffer Drivers (`redis` & `database`):**
  - **Redis Driver:** Atomically deduplicates events via Lua scripts and appends payloads to provider-sharded Redis Streams (`webhook-shield:{source}:stream`) with `XREADGROUP` batch draining, `XAUTOCLAIM` crash recovery, and approximate `MAXLEN ~` memory caps.
  - **Database Driver:** Writes directly to a SQL transactional outbox without requiring Redis.
- **Self-Healing Outbox Relay:** Automatically recovers and re-queues undispatched events (`webhook-shield:relay`) if a queue broker experiences a temporary outage during ingestion.
- **One Worker per Webhook:** Locks each webhook while it is processed, so two workers can't run its handler at the same time. A crash can still make a handler run again, so handlers should be safe to repeat.
- **Per-Source Processing Rate Limits:** Throttles downstream handler execution per provider (e.g., `10000/minute`) without ever rejecting or dropping valid incoming webhooks during traffic spikes.
- **Bulk Replay Rate Limiting:** Caps how many stored events a bulk replay sends through per minute.
- **Monitoring Dashboard:** Built-in Inertia.js web UI (at `/webhook-shield` by default) to inspect events, view delivery attempts, trigger single/bulk replays, and purge old events.

## Requirements

- PHP 8.4 or 8.5
- Laravel 12.x or 13.x
- Redis (optional, recommended for high-throughput stream buffering)

## Installation

Install the package via Composer (auto-registers `WebhookShield\WebhookShieldServiceProvider`):

```bash
composer require justiceroyale1/laravel-webhook-shield
```

Publish the configuration, database migrations, and pre-built dashboard assets:

```bash
php artisan vendor:publish --tag="webhook-shield-config"
php artisan vendor:publish --tag="webhook-shield-migrations"
php artisan vendor:publish --tag="webhook-shield-assets"
```

Run the migrations to create the `webhook_shield_events` and `webhook_shield_attempts` tables:

```bash
php artisan migrate
```

## Configuration

Configure your webhook sources, buffer drivers, queue settings, and dashboard access in `config/webhook-shield.php`.

### 1. Registering Sources & Handlers

Add your provider secrets and handler classes under `sources`:

```php
use WebhookShield\Infrastructure\Idempotency\SourceIdempotencyKeyExtractor;
use WebhookShield\Infrastructure\Verifiers\StripeSignatureVerifier;

'sources' => [
    'stripe' => [
        'enabled' => true,
        'verifier' => StripeSignatureVerifier::class,
        'secret' => env('STRIPE_WEBHOOK_SECRET'),
        'idempotency_extractor' => SourceIdempotencyKeyExtractor::class,
        'headers' => ['Stripe-Signature', 'X-Stripe-Event-Type'],
        'event_type_payload_field' => 'type',
        'rate_limit' => '10000/minute',
        'max_attempts' => 5,
        'handler' => \App\Webhooks\HandleStripeWebhook::class,
    ],
],
```

### 2. Buffer & Consumer Modes

Webhook Shield supports two ingestion buffer backends (`redis` and `database`) and two Redis consumer modes (`queue` and `daemon`):

| Option | Default | Description |
| :--- | :--- | :--- |
| `buffer.driver` | `redis` | `redis` deduplicates via Lua and buffers in Redis Streams. `database` writes directly to your SQL outbox. |
| `buffer.consumer` | `queue` | `queue` dispatches debounced `DrainWebhookStreamJob` jobs to existing Laravel workers. `daemon` drains continuously with a `webhook-shield:consume` process that Laravel's scheduler keeps running. |
| `buffer.schedule_fallback` | `true` | Schedules `webhook-shield:consume` for you when using `redis`: a 1-minute `--once` sweep as a self-healing safety net with `queue`, or the continuous consumer with `daemon`. Set it to `false` to run the command yourself. |
| `buffer.consumer_group` | `webhook-shield-consumers` | Shared Redis Stream consumer group for single-worker delivery and `XAUTOCLAIM` crash recovery. |
| `buffer.idempotency_ttl` | `86400` | Seconds processed event IDs remain in Redis to reject duplicate provider retries (24 hours). |
| `buffer.max_stream_length` | `100000` | Approximate `MAXLEN ~` cap per provider stream to prevent unbounded Redis memory growth. |
| `buffer.drain_batch_size` | `100` | Max stream entries read, bulk-inserted, and acknowledged per `XREADGROUP` cycle. |
| `buffer.drain_max_batches` | `10` | Max batches a `DrainWebhookStreamJob` processes before yielding and self-chaining (up to `1,000` events per run). |
| `relay.enabled` | `true` | Automatically registers a 1-minute `webhook-shield:relay` sweep to re-queue stuck SQL outbox events (`dispatched_at IS NULL`) older than `grace_seconds` (`15s`). |
| `relay.requeue_after_seconds` | `300` | Seconds a queued event may wait for a worker before the relay queues it again, in case the queue lost its job. Minimum `60`. |
| `processing_lock_seconds` | `null` | Seconds a webhook stays locked to one worker if that worker dies while processing it. `null` uses the queue connection's `retry_after`. |

#### Draining continuously (`daemon`)

Set these values in `.env`:

```env
WEBHOOK_SHIELD_BUFFER_DRIVER=redis
WEBHOOK_SHIELD_BUFFER_CONSUMER=daemon
```

Then make sure [Laravel's scheduler](https://laravel.com/docs/scheduling#running-the-scheduler) is running. You don't need to start `webhook-shield:consume` yourself. The scheduler starts a consumer every minute, and each one runs for 90 seconds, so the next is already running when it stops. Two consumers often run at once, and Redis gives each webhook to only one of them. If a consumer crashes, or your server restarts, the scheduler starts a new one within a minute.

This mode needs PHP's PCNTL extension. You still need a queue worker, because the consumer saves webhooks to your database and queues them for your handlers. Consumers don't start while your app is in maintenance mode.

If you already run `webhook-shield:consume` with Supervisor, set `WEBHOOK_SHIELD_BUFFER_SCHEDULE_FALLBACK=false` to keep only your own process.

### 3. Environment Variables

```env
WEBHOOK_SHIELD_ENABLED=true
WEBHOOK_SHIELD_STRICT_JSON=true

# Provider Secrets
STRIPE_WEBHOOK_SECRET=whsec_...
GITHUB_WEBHOOK_SECRET=...
SHOPIFY_WEBHOOK_SECRET=...

# Queue & Redis Connections
WEBHOOK_SHIELD_QUEUE_CONNECTION=redis
WEBHOOK_SHIELD_QUEUE=webhooks
WEBHOOK_SHIELD_REDIS_CONNECTION=default

# Stream Buffer Tuning
WEBHOOK_SHIELD_BUFFER_DRIVER=redis
WEBHOOK_SHIELD_BUFFER_CONSUMER=queue
WEBHOOK_SHIELD_BUFFER_SCHEDULE_FALLBACK=true
WEBHOOK_SHIELD_BUFFER_PREFIX=webhook-shield
WEBHOOK_SHIELD_BUFFER_CONSUMER_GROUP=webhook-shield-consumers
WEBHOOK_SHIELD_IDEMPOTENCY_TTL=86400
WEBHOOK_SHIELD_MAX_STREAM_LENGTH=100000
WEBHOOK_SHIELD_DRAIN_BATCH_SIZE=100
WEBHOOK_SHIELD_DRAIN_MAX_BATCHES=10

# Reliability & Outbox Relay
WEBHOOK_SHIELD_RELAY_ENABLED=true
WEBHOOK_SHIELD_RELAY_GRACE_SECONDS=15
WEBHOOK_SHIELD_RELAY_REQUEUE_AFTER_SECONDS=300
WEBHOOK_SHIELD_BACKOFF_JITTER=0.2
WEBHOOK_SHIELD_LOCK_TTL_SECONDS=10
WEBHOOK_SHIELD_CONCURRENCY_RELEASE_SECONDS=5
```

> **Tip:** Point `WEBHOOK_SHIELD_REDIS_CONNECTION` to a dedicated Redis connection in `config/database.php` so running `php artisan cache:clear` never flushes active idempotency locks or unprocessed webhook streams.
> **Running without Redis:** Set `WEBHOOK_SHIELD_BUFFER_DRIVER`, `WEBHOOK_SHIELD_QUEUE_CONNECTION` and `CACHE_STORE` to `database`. If the cache still uses Redis, webhooks are stored but not processed.

### 4. Protecting Webhooks from Data Loss (Redis)

With the Redis driver, a webhook is held in Redis until it is saved to your database. Redis keeps data in memory, so how much survives a crash depends on how often it saves to disk. For the strongest protection on a single server, use these settings in `redis.conf`:

```conf
appendonly yes
appendfsync always
maxmemory-policy noeviction
```

- `appendonly yes` records every write in a file, which Redis reads back when it restarts.
- `appendfsync always` saves that file to disk before Redis replies, so a webhook is on disk before the provider is told it was received. The default, `everysec`, can lose about one second of webhooks if the server loses power.
- `noeviction` stops Redis from deleting stored webhooks to free memory.

Saving on every write makes each write slightly slower, depending on your disk. Use a separate Redis server for webhooks, not just another database number on the same server, so your cache and sessions are not slowed down. Then point `WEBHOOK_SHIELD_REDIS_CONNECTION` to it.

> **Warning:** If your Redis server already holds data, run `redis-cli CONFIG SET appendonly yes` before you edit `redis.conf` and restart. Otherwise Redis can start with an empty file and lose the existing data.

These settings do not protect against losing the disk itself. If you use a managed Redis service, check that it supports `appendfsync always`.

#### Protect the queue as well

`WEBHOOK_SHIELD_REDIS_CONNECTION` covers incoming webhooks and duplicate checks. The jobs that process them go to your Laravel queue, which is a separate setting and may be on a different Redis server. If that server loses its queue, the webhooks are still in your database, but they wait until the relay queues them again (`relay.requeue_after_seconds`, 5 minutes by default).

To keep the jobs on the protected server too, add a queue connection in `config/queue.php`. Here, `webhooks` is the name of your protected Redis connection in `config/database.php`:

```php
'webhooks' => [
    'driver' => 'redis',
    'connection' => 'webhooks',
    'queue' => 'default',
    'retry_after' => 90,
    'block_for' => null,
    'after_commit' => false,
],
```

Set both connections in `.env`:

```env
WEBHOOK_SHIELD_REDIS_CONNECTION=webhooks
WEBHOOK_SHIELD_QUEUE_CONNECTION=webhooks
```

Then run a worker for it. If you set `WEBHOOK_SHIELD_QUEUE`, add `--queue=` with that name:

```bash
php artisan queue:work webhooks
```

## Usage

### Ingestion Endpoints

Point your external providers to Webhook Shield's ingestion path (route name `webhook-shield.ingest`):

```http
POST /webhook-shield/ingest/{source}
```

For example, using the default configured sources on your domain:

```http
POST /webhook-shield/ingest/stripe
POST /webhook-shield/ingest/github
POST /webhook-shield/ingest/shopify
```

### Writing a Webhook Handler

Implement `WebhookShield\Application\Contracts\WebhookHandlerContract` and assign the class to `'handler'` in your source configuration:

```php
<?php

declare(strict_types=1);

namespace App\Webhooks;

use WebhookShield\Application\Contracts\WebhookHandlerContract;
use WebhookShield\Domain\Entities\WebhookEvent;

class HandleStripeWebhook implements WebhookHandlerContract
{
    public function handle(WebhookEvent $event): void
    {
        // Process the verified WebhookEvent...
    }
}
```

### Custom Signature Verifiers

Webhook Shield supports **Stripe**, **GitHub**, and **Shopify** out of the box. To add support for other providers (such as Paystack, Flutterwave, or Paddle), implement `WebhookShield\Application\Contracts\SignatureVerifierContract` and register it under `sources` in `config/webhook-shield.php`.

See the [Custom Signature Verifiers Guide](https://github.com/justiceroyale1/laravel-webhook-shield/blob/main/docs/custom-verifiers.md) for a complete implementation walkthrough.

### Custom Idempotency Extractors

Out of the box, `SourceIdempotencyKeyExtractor` extracts deduplication keys for **Stripe**, **GitHub**, and **Shopify**. To extract event IDs from custom headers or payload fields for other providers, implement `WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract` and register it under `sources.{source}.idempotency_extractor`.

See the [Custom Idempotency Extractors Guide](https://github.com/justiceroyale1/laravel-webhook-shield/blob/main/docs/custom-idempotency-extractors.md) for a complete example.

### Monitoring Dashboard & Authorization

Access the built-in Inertia.js dashboard at `/webhook-shield` (configurable via `dashboard.path` and protected by `['web', 'auth', 'can:viewWebhookShield']` middleware by default). From the UI, you can monitor overview metrics, filter events, inspect delivery attempts, replay individual or bulk events, and purge historical records.

In `local` environments, the `viewWebhookShield` gate allows access automatically. To authorize access in production, define the `viewWebhookShield` gate in your `App\Providers\AppServiceProvider`:

```php
use Illuminate\Support\Facades\Gate;

public function boot(): void
{
    Gate::define('viewWebhookShield', function ($user) {
        return in_array($user->email, [
            'admin@example.com',
        ]);
    });
}
```

### Artisan Commands

Webhook Shield ships with five console commands for stream draining, outbox recovery, replaying, pruning, and stats:

```bash
# Drain buffered Redis Stream entries continuously (started by the scheduler in daemon mode)
php artisan webhook-shield:consume

# The same, but stop after the given number of seconds
php artisan webhook-shield:consume --max-time=90

# Drain buffered Redis Stream entries once (used automatically by the 1-minute scheduler fallback)
php artisan webhook-shield:consume --once

# Recover and re-dispatch undispatched events from the SQL outbox
php artisan webhook-shield:relay

# Replay failed or historical webhook events
php artisan webhook-shield:replay

# Prune retained webhook events older than retention_days (default: 30 days)
php artisan webhook-shield:prune

# Display ingestion and delivery statistics
php artisan webhook-shield:stats
```

## Architecture: Ingestion vs. Processing Rate Limits

- **Ingestion Endpoint:** Verifies signatures, validates JSON (when `strict_json_validation` is enabled), deduplicates via idempotency keys, buffers the payload, and immediately returns `202 Accepted`.
- **Processing Rate Limits:** Values like `10000/minute` apply strictly to downstream handler jobs, never the HTTP ingestion endpoint. Traffic bursts are safely absorbed in Redis Streams or the SQL outbox and smoothed out without losing accepted events.

## Benchmarks & Performance

Webhook Shield has a dedicated benchmark suite for evaluating its performance, resource consumption, and behaviour under constrained infrastructure.

The benchmark project examines how Webhook Shield operates on a modest **2 vCPU / 4 GB RAM** environment, providing a practical reference for teams deploying webhook infrastructure on budget VPS instances.

It documents the benchmark methodology, test scenarios, and performance results to help you assess the package's operational characteristics beyond what unit tests can tell you.

**Explore the benchmark suite:** [justiceroyale1/webhook-shield-benchmark](https://github.com/justiceroyale1/webhook-shield-benchmark)

> Benchmark results are specific to the tested environment. Actual performance will vary depending on hardware, PHP configuration, database, Redis configuration, queue workers, and workload.

## Development & Testing

```bash
composer install
npm install

# Run Pest test suite
composer test

# Run PHPStan static analysis
composer analyse

# Format code with Laravel Pint
composer format

# Run tests, static analysis, and formatting together
composer check

# Build isolated dashboard assets
npm run build:package
```

## Contributing

Contributions are welcome! Please see [CONTRIBUTING.md](CONTRIBUTING.md) for local setup instructions, testing guidelines, and pull request requirements.

## Changelog

Please see [CHANGELOG](https://github.com/justiceroyale1/laravel-webhook-shield/blob/main/CHANGELOG.md) for more information on recent changes.

## Consulting & Support

Need help wiring Webhook Shield into a production Laravel app? I take on focused engagements for:

- Custom signature verifiers and idempotency extractors (Paystack, Flutterwave, Paddle, internal services)
- Redis Streams, SQL outbox, and Horizon/Supervisor tuning for bursty traffic
- Auditing existing webhook handlers for duplicates, timeouts, and replay gaps

Reach out at [hello@rogramatic.com](mailto:hello@rogramatic.com) or tell us what you need at [https://rogramatic.com/contact](https://rogramatic.com/contact).

## License

The MIT License (MIT). Please see [LICENSE](https://github.com/justiceroyale1/laravel-webhook-shield/blob/main/LICENSE.md) for more information.