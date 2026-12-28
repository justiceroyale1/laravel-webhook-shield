# Changelog

All notable changes to `laravel-webhook-shield` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com),
and this project adheres to [Semantic Versioning](https://semver.org).

## [Unreleased]

## [v0.3.0](https://github.com/justiceroyale1/laravel-webhook-shield/releases/tag/v0.3.0) - 2026-12-28

### Added
- `--max-time` option for `webhook-shield:consume`: how many seconds to run before stopping. Defaults to 0, which means no limit.

### Changed
- **Scheduled Consumer:** With the `daemon` consumer, Laravel's scheduler now keeps `webhook-shield:consume` running, so Supervisor is no longer needed for it. If you already run the command yourself, set `WEBHOOK_SHIELD_BUFFER_SCHEDULE_FALLBACK=false` to keep only your own process.

## [v0.2.0](https://github.com/justiceroyale1/laravel-webhook-shield/releases/tag/v0.2.0) - 2026-12-28

### Added
- `processing_lock_seconds` (`WEBHOOK_SHIELD_PROCESSING_LOCK_SECONDS`): how long a webhook stays locked if its worker dies. Defaults to the queue connection's `retry_after`.
- `relay.requeue_after_seconds` (`WEBHOOK_SHIELD_RELAY_REQUEUE_AFTER_SECONDS`): how long a queued webhook may wait for a worker before the relay queues it again. Defaults to 300 seconds.
- `--requeue-after` option for `webhook-shield:relay`.
- README instructions for keeping the queue on a protected Redis server.

### Fixed
- **Consumer Reconnect:** `webhook-shield:consume` no longer exits when Redis stops or restarts. It keeps trying to reconnect, waiting from 1 to 10 seconds between attempts, and continues draining once Redis is back.
- **Duplicate Processing:** Two workers can no longer run the handler for the same webhook at the same time. Each webhook is locked while it is processed (`processing_lock_seconds`).
- **Repeated Queueing:** `webhook-shield:relay` no longer queues another copy of a waiting webhook every minute. The relay and the Redis drain now record in `dispatched_at` that a webhook is queued, and the relay queues it again only if no worker starts it within `relay.requeue_after_seconds` (5 minutes by default).
- **Slow Pickup:** With the `queue` consumer, a webhook that arrives within a second of the previous one no longer waits up to a minute for the scheduled sweep. One follow-up drain, queued a second later, now picks it up.

### Changed
- **Breaking for custom repositories:** `WebhookRepositoryContract` has a new `markDispatched()` method. Add it if you use your own implementation.
- If Redis loses the queue, webhooks already marked as queued are recovered after about 5 to 6 minutes by default, instead of 1 to 2.

## [v0.1.0](https://github.com/justiceroyale1/laravel-webhook-shield/releases/tag/v0.1.0) - 2026-12-08

### Added
- **Webhook Ingestion Endpoint:** Fast `POST /webhook-shield/ingest/{source}` endpoint with cryptographic signature verification, optional `json_validate()` payload checking, and immediate `202 Accepted` acknowledgment.
- **Built-in Provider Support:** Out-of-the-box signature verifiers and idempotency key extractors for **Stripe**, **GitHub**, and **Shopify** with timestamp skew protection.
- **Dual Ingestion Buffers:** Support for atomic Lua-deduplicated **Redis Streams** (`XREADGROUP` batch draining and `XAUTOCLAIM` crash recovery) and a direct **SQL transactional outbox** driver.
- **Self-Healing Outbox Relay:** Automated `webhook-shield:relay` sweep to recover and re-queue undispatched events after queue or Redis outages.
- **Queue Processing:** Per-source downstream rate limiting and bulk replay throttling.
- **Monitoring Dashboard:** Inertia.js web UI at `/webhook-shield` (protected by the `viewWebhookShield` gate) for inspecting events, viewing delivery attempts, replaying events, and purging records.
- **Artisan Console Suite:** Added `webhook-shield:consume`, `webhook-shield:relay`, `webhook-shield:replay`, `webhook-shield:prune`, and `webhook-shield:stats` commands.
