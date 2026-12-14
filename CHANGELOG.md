# Changelog

All notable changes to `laravel-webhook-shield` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com),
and this project adheres to [Semantic Versioning](https://semver.org).

## [Unreleased]

## [v0.1.0](https://github.com/justiceroyale1/laravel-webhook-shield/releases/tag/v0.1.0) - 2026-12-08

### Added
- **Webhook Ingestion Endpoint:** Fast `POST /webhook-shield/ingest/{source}` endpoint with cryptographic signature verification, optional `json_validate()` payload checking, and immediate `202 Accepted` acknowledgment.
- **Built-in Provider Support:** Out-of-the-box signature verifiers and idempotency key extractors for **Stripe**, **GitHub**, and **Shopify** with timestamp skew protection.
- **Dual Ingestion Buffers:** Support for atomic Lua-deduplicated **Redis Streams** (`XREADGROUP` batch draining and `XAUTOCLAIM` crash recovery) and a direct **SQL transactional outbox** driver.
- **Self-Healing Outbox Relay:** Automated `webhook-shield:relay` sweep to recover and re-queue undispatched events after queue or Redis outages.
- **Resilient Queue Processing:** Per-source downstream rate limiting, concurrency locks, exponential retry backoff with jitter, and bulk replay throttling.
- **Monitoring Dashboard:** Inertia.js web UI at `/webhook-shield` (protected by the `viewWebhookShield` gate) for inspecting events, viewing delivery attempts, replaying events, and purging records.
- **Artisan Console Suite:** Added `webhook-shield:consume`, `webhook-shield:relay`, `webhook-shield:replay`, `webhook-shield:prune`, and `webhook-shield:stats` commands.
