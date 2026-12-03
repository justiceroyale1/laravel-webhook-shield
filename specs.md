# Laravel Webhook Shield — Complete Technical Specification

## 1. Project Overview

### 1.1 Product Name

**Laravel Webhook Shield**

### 1.2 Composer Package

`justiceroyale1/laravel-webhook-shield`

### 1.3 GitHub Repository

`https://github.com/justiceroyale1/laravel-webhook-shield`

### 1.4 Description

Laravel Webhook Shield is a self-hosted webhook ingestion, buffering, processing, and delivery reliability package for Laravel applications.

It provides a reliable infrastructure layer for receiving webhooks from external services, verifying their authenticity, preventing duplicate processing, smoothing traffic spikes, retrying failed deliveries, and managing events that cannot be processed successfully.

The package includes an integrated Inertia.js and Vue 3 dashboard for inspecting webhook events, reviewing delivery attempts, comparing payloads, and replaying failed events.

### 1.5 Core Value Proposition

Developers should be able to install Laravel Webhook Shield into an existing Laravel application and gain a complete webhook reliability layer without deploying external infrastructure or building their own monitoring dashboard.

The package should use Laravel's existing database, cache, queue, service container, events, and rate-limiting capabilities.

No external infrastructure such as Redis, RabbitMQ, Kafka, or a third-party webhook management service should be mandatory. Optional infrastructure integrations may be supported where useful, but the default installation must work with supported Laravel database and queue configurations.

---

# 2. Repository Architecture

## 2.1 Repository Strategy

The repository will be a standalone Composer package from the beginning.

**GitHub repository:**

`justiceroyale1/laravel-webhook-shield`

**Composer package:**

`justiceroyale1/laravel-webhook-shield`

All package source code, tests, configuration, documentation, and frontend assets will live at the repository root.

There will be no nested package directory, separate distribution repository, or subtree-splitting workflow.

The repository itself will be submitted to Packagist.

## 2.2 Repository Structure

Use the following structure as the target architecture:

```text
laravel-webhook-shield/
├── .github/
│   └── workflows/
│       ├── ci.yml
│       └── docs.yml
│
├── config/
│   └── webhook-shield.php
│
├── database/
│   └── migrations/
│
├── docs/
│   ├── .vitepress/
│   ├── guide/
│   └── index.md
│
├── resources/
│   ├── js/
│   │   ├── components/
│   │   ├── layouts/
│   │   ├── pages/
│   │   ├── types/
│   │   └── app.ts
│   └── views/
│       └── app.blade.php
│
├── routes/
│   └── web.php
│
├── src/
│   ├── Domain/
│   │   ├── Entities/
│   │   ├── Events/
│   │   ├── Exceptions/
│   │   ├── ValueObjects/
│   │   └── Contracts/
│   │
│   ├── Application/
│   │   ├── Actions/
│   │   ├── Contracts/
│   │   ├── DTOs/
│   │   ├── Exceptions/
│   │   ├── Queries/
│   │   └── Services/
│   │
│   ├── Infrastructure/
│   │   ├── Database/
│   │   │   ├── Models/
│   │   │   └── Repositories/
│   │   ├── Queue/
│   │   ├── Cache/
│   │   └── Verifiers/
│   │
│   ├── Presentation/
│   │   ├── Console/
│   │   ├── Http/
│   │   │   ├── Controllers/
│   │   │   ├── Middleware/
│   │   │   └── Requests/
│   │   └── Inertia/
│   │
│   └── WebhookShieldServiceProvider.php
│
├── tests/
│   ├── Unit/
│   ├── Feature/
│   ├── Architecture/
│   └── UseCases/
│
├── dist/
│   └── compiled frontend assets
│
├── .gitignore
├── CHANGELOG.md
├── composer.json
├── composer.lock
├── LICENSE
├── package.json
├── phpstan.neon
├── phpunit.xml
├── pint.json
├── README.md
├── tsconfig.json
├── vite.config.ts
└── vitest.config.ts
```

The exact frontend and tooling files may vary as implementation progresses, but the package must remain self-contained and Composer-installable from its repository root.

## 2.3 Remove the Full Laravel Host Application

Do not maintain a complete Laravel application inside this repository merely to test the package.

Use `orchestra/testbench` to bootstrap a Laravel application environment for package testing.

This keeps the repository focused on the package while still supporting realistic integration tests.

The existing repository:

`justiceroyale1/laravel-vue-docker-starter`

should remain separate and can be used for manual integration testing, example applications, and end-to-end verification against a real Laravel installation.

## 2.4 Orchestra Testbench

Use Orchestra Testbench to provide:

- Laravel application bootstrapping.
- Service provider registration and testing.
- Configuration publishing and loading.
- Database and migration testing.
- HTTP route and middleware testing.
- Artisan command testing.
- Queue and event testing.
- Service container dependency injection testing.
- Integration testing with Laravel's framework services.

Use the Testbench version compatible with the Laravel version being tested. Verify its compatibility with the chosen PHP and Laravel versions before setting dependency constraints.

Testbench is a development dependency only. It must never be required by applications installing the package.

---

# 3. Technical Stack

## 3.1 Backend

- PHP 8.4+ (target PHP 8.5 compatibility where supported).
- Laravel 12+ as the initial framework compatibility target.
- Laravel Service Container.
- Laravel Database/Eloquent.
- Laravel Cache and Atomic Locks.
- Laravel Queues.
- Laravel Rate Limiter.
- Laravel Events.
- Laravel HTTP and Console components where appropriate.
- Orchestra Testbench for package testing.
- Pest for automated testing.
- PHPStan for static analysis.
- Laravel Pint for code formatting.

Laravel 13 compatibility should only be advertised after the package has been tested against a compatible Testbench release and the framework's supported PHP versions.

## 3.2 Frontend

- Vue 3.
- TypeScript.
- Inertia.js.
- Tailwind CSS.
- shadcn-vue.
- Vite.

## 3.3 Documentation

- VitePress.
- Markdown.
- GitHub Pages.

## 3.4 Development Environment

The package repository must not depend on a full Laravel application or Docker environment to run its core test suite.

Docker may be used optionally for database integration tests involving MySQL and PostgreSQL.

---

# 4. Frontend Asset Distribution Strategy

## 4.1 Objective

The dashboard must work immediately after Composer installation and package configuration.

Consumers must not need Node.js, npm, Vite, or a frontend build process to use the dashboard.

## 4.2 Source and Compiled Assets

Keep frontend source code in:

```text
resources/js/
```

Compile the frontend into:

```text
dist/
```

Commit the compiled assets to Git.

The package should include all required JavaScript, CSS, fonts, and other generated assets necessary to render the dashboard.

## 4.3 Isolated Vite Configuration

Create a package-specific Vite configuration at the repository root.

The build must:

- Compile the package's Vue and TypeScript source.
- Generate assets inside `dist/`.
- Avoid depending on the consuming application's Vite manifest.
- Avoid modifying or replacing the host application's frontend assets.
- Avoid conflicting with the host application's Vite configuration.
- Use predictable asset filenames or a package-owned manifest.
- Include all required runtime assets.

Example build command:

```json
{
    "scripts": {
        "build:package": "vite build"
    }
}
```

The actual Vite configuration must explicitly define the package's entry points and output directory.

## 4.4 Runtime Asset Loading

Implement a package-owned asset-loading mechanism.

It must:

- Resolve assets from the package's published files.
- Publish or serve the assets using a predictable package-owned path.
- Avoid requiring the host application's Vite manifest.
- Avoid collisions with other Laravel packages.
- Work in production environments.
- Support cache-busting through generated asset filenames or a manifest.

The dashboard must remain functional when the host application has an entirely different frontend stack.

## 4.5 Build Verification

CI must build the frontend and verify that the committed `dist/` assets are up to date.

A successful build must not silently leave stale compiled assets in the repository.

The package distribution must include the compiled assets.

---

# 5. Architecture and Engineering Principles

## 5.1 Domain-Driven Design

Use clear architectural boundaries.

### Domain Layer

Location:

`src/Domain/`

Contains business concepts and rules.

Expected components include:

- WebhookEvent.
- DeliveryAttempt.
- EventStatus.
- IdempotencyKey.
- HmacSignature.
- WebhookHeaders.
- Payload.
- Domain exceptions.
- Domain events.

The Domain layer must:

- Use pure PHP wherever practical.
- Use `declare(strict_types=1);`.
- Prefer immutable value objects.
- Avoid Laravel framework dependencies.
- Avoid Eloquent models.
- Avoid Infrastructure dependencies.

### Application Layer

Location:

`src/Application/`

Contains use cases and application orchestration.

Expected actions:

- IngestWebhookAction.
- ProcessWebhookAction.
- ReplayWebhookAction.

Expected components:

- Application contracts.
- DTOs.
- Queries.
- Application services.
- Retry and replay policies.
- Application exceptions.

The Application layer should depend on abstractions rather than concrete infrastructure implementations.

### Infrastructure Layer

Location:

`src/Infrastructure/`

Contains implementations of application and domain contracts.

Expected components:

- Eloquent models.
- Database repositories.
- Cache adapters.
- Queue adapters.
- Signature verifiers.
- Persistence implementations.

### Presentation Layer

Location:

`src/Presentation/`

Contains Laravel-facing interfaces.

Expected components:

- HTTP controllers.
- Middleware.
- Form requests.
- Artisan commands.
- Inertia responses.
- Dashboard presentation logic.

Controllers must remain thin and delegate business operations to application actions.

## 5.2 Engineering Standards

Follow:

- SOLID principles.
- Explicit dependency injection.
- Immutable value objects where appropriate.
- Readonly classes and properties where practical.
- Strict types.
- Explicit exception hierarchies.
- Atomic database operations.
- Safe handling of secrets and sensitive payloads.
- Consistent naming conventions.
- Small, focused classes.
- Testable application services.

Use Laravel conventions where they improve maintainability. Do not introduce unnecessary abstractions simply to enforce architectural purity.

## 5.3 Dependency Injection

Webhook handlers and custom verifiers must be resolved through Laravel's service container.

Support constructor dependency injection so consumers can inject their own application services.

## 5.4 Security

Security-sensitive comparisons must use `hash_equals()`.

Never expose:

- Webhook secrets.
- Internal exception traces to unauthenticated webhook senders.
- Database credentials.
- Internal server details.
- Sensitive request headers in unprotected dashboard responses.

Apply appropriate payload access controls and consider configurable redaction of sensitive headers and payload fields.

---

# 6. Core Features

## 6.1 Webhook Sources

Provide built-in support for:

- Stripe.
- GitHub.
- Shopify.
- Custom webhook sources.

The system must support adding custom signature verifiers and source configurations without modifying the package's core code.

## 6.2 Signature Verification

Implement a common signature verifier contract.

Expected interface:

```php
interface SignatureVerifierContract
{
    public function verify(
        string $payload,
        array $headers,
        string $secret
    ): bool;
}
```

The exact method signature may be adjusted to support typed header and request objects.

### Stripe

Support:

- `Stripe-Signature`.
- Timestamp extraction.
- `t=` timestamp.
- One or more `v1=` signatures.
- HMAC-SHA256.
- Configurable timestamp tolerance.
- Constant-time comparison.

### GitHub

Support:

- `X-Hub-Signature-256`.
- HMAC-SHA256.
- `sha256=` signature prefix.
- Constant-time comparison.

### Shopify

Support:

- `X-Shopify-Hmac-Sha256`.
- HMAC-SHA256.
- Base64-encoded signature.
- Constant-time comparison.

### Generic HMAC

Provide a configurable generic HMAC-SHA256 verifier.

Configuration should allow specifying:

- Header name.
- Hash algorithm.
- Signature encoding.
- Optional signature prefix.

### Custom Verifiers

Consumers must be able to implement their own verifier and register it through configuration or the service container.

## 6.3 Idempotency

Webhook events must not be processed more than once for the same source and idempotency key.

Implement an `IdempotencyKeyExtractorContract` that supports source-specific key extraction.

Use a unique database constraint as the final authority against duplicates.

Recommended unique index:

```text
[source, idempotency_key]
```

Use atomic cache locks to reduce concurrent duplicate work.

The database constraint must still protect against races, even if the cache lock is unavailable or expires.

Duplicate requests must not dispatch another processing job.

Return:

```http
HTTP/1.1 200 OK
X-Webhook-Shield-Duplicate: true
```

## 6.4 Webhook Ingestion

Endpoint:

```http
POST /webhook-shield/ingest/{source}
```

Example:

```text
https://example.com/webhook-shield/ingest/stripe
```

Ingestion sequence:

1. Identify the configured source.
2. Validate the request and payload.
3. Resolve the configured signature verifier.
4. Verify the request signature.
5. Check timestamp tolerance where applicable.
6. Extract the idempotency key.
7. Acquire an atomic lock where supported.
8. Check for existing events.
9. Persist the event and relevant request metadata.
10. Dispatch the processing job using a safe persistence/dispatch strategy.
11. Return an acknowledgement.

### Response Codes

| Condition | Response |
|---|---:|
| Accepted | 202 |
| Duplicate | 200 |
| Invalid signature | 401 |
| Unknown source | 404 |
| Malformed request | 400 |
| Temporary internal failure | 503 |

Never acknowledge an event as accepted if it can be lost before durable persistence or reliable dispatch.

Evaluate the transactional outbox pattern or another durable dispatch strategy to prevent the event from being persisted but never queued.

The exact approach must be documented with its operational trade-offs.

## 6.5 Event Persistence

Persist:

- Source.
- Event type.
- Idempotency key.
- Raw payload.
- Relevant request headers.
- Current processing status.
- Received timestamp.
- Processing timestamps.
- Attempt count.
- Last error.
- Next retry time where applicable.

Preserve the original payload for inspection and replay.

Apply configurable retention and redaction policies.

---

# 7. Database Design

## 7.1 Webhook Events Table

Table:

`webhook_shield_events`

Suggested columns:

| Column | Type | Description |
|---|---|---|
| id | UUID or ULID | Primary identifier |
| source | string | Webhook source |
| event_type | string | External event type |
| idempotency_key | string | Duplicate protection key |
| payload | JSON/long text | Original payload |
| headers | JSON | Relevant request headers |
| status | string | Current event status |
| attempts | unsigned integer | Processing attempts |
| last_error | text nullable | Last processing error |
| received_at | timestamp | Initial receipt |
| processed_at | timestamp nullable | Successful processing time |
| next_retry_at | timestamp nullable | Scheduled retry |
| created_at | timestamp | Creation time |
| updated_at | timestamp | Last update |

Use database-compatible column types and indexes for supported database engines.

Required indexes:

- Unique `[source, idempotency_key]`.
- `[source, status, created_at]`.
- `[event_type, created_at]`.
- `[status, next_retry_at]`.

## 7.2 Delivery Attempts Table

Table:

`webhook_shield_attempts`

Suggested columns:

- id.
- webhook_event_id.
- attempt_number.
- status.
- started_at.
- completed_at.
- duration_ms.
- exception_class.
- error_message.
- response_metadata where applicable.
- created_at.
- updated_at.

Add a foreign key to `webhook_shield_events`.

Preserve attempt history even when an event is replayed.

## 7.3 Database Compatibility

Test migrations and repository behavior against:

- SQLite.
- MySQL.
- PostgreSQL.

Use SQLite for fast default tests and separate CI jobs or services for MySQL and PostgreSQL integration tests.

Do not rely on SQLite-only behavior for correctness.

---

# 8. Event Lifecycle

## 8.1 Event Statuses

Implement an `EventStatus` enum.

Required states:

- Pending.
- Processing.
- Delivered.
- Failed.
- DeadLettered.

Document allowed transitions and enforce them in the application/domain layer.

Suggested lifecycle:

```text
Pending
   |
   v
Processing
   |
   +----> Delivered
   |
   +----> Failed
              |
              +----> Processing (retry)
              |
              +----> DeadLettered
```

A replayed event must preserve its historical attempts and record the new processing attempt.

## 8.2 Domain Events

Implement:

- WebhookIngested.
- WebhookDelivered.
- WebhookAttemptFailed.
- WebhookDeadLettered.

Dispatch these through Laravel's event system where appropriate.

Document the distinction between internal domain events and external Laravel events exposed to package consumers.

---

# 9. Processing, Queues, Retries, and Dead-Letter Queue

## 9.1 Webhook Handlers

Define:

`WebhookHandlerContract`

Handlers must be resolved through Laravel's service container.

Example:

```php
<?php

namespace App\Webhooks;

use App\Services\OrderFulfillmentService;
use Justiceroyale1\WebhookShield\Application\Contracts\WebhookHandlerContract;
use Justiceroyale1\WebhookShield\Domain\Entities\WebhookEvent;

final readonly class HandleStripeWebhook implements WebhookHandlerContract
{
    public function __construct(
        private OrderFulfillmentService $orders,
    ) {}

    public function handle(WebhookEvent $event): void
    {
        match ($event->type()) {
            'checkout.session.completed' =>
                $this->orders->fulfill($event->payload()->toArray()),

            'invoice.payment_failed' =>
                $this->orders->markPastDue($event->payload()->toArray()),

            default => null,
        };
    }
}
```

The actual `WebhookEvent` API should be defined consistently during implementation.

## 9.2 Processing Job

Implement:

`ProcessWebhookJob`

Responsibilities:

- Load the persisted event.
- Verify that processing is still permitted.
- Acquire appropriate concurrency protection.
- Resolve the configured handler.
- Invoke the handler.
- Record successful delivery.
- Record failed attempts.
- Determine retry eligibility.
- Move exhausted events to the DLQ.

Use Laravel queue middleware where appropriate:

- `RateLimited`.
- `WithoutOverlapping`.

Middleware must not accidentally create an infinite release loop or cause the recorded attempt count to diverge from actual processing attempts.

## 9.3 Rate Limiting

Use Laravel's `RateLimiter` facade.

Support per-source limits.

Example conceptual configuration:

```php
'rate_limit' => '120/minute',
```

The implementation must parse and validate supported rate-limit expressions.

Use a source-specific limiter key, for example:

```text
webhook-shield:{source}
```

Rate limiting must smooth processing traffic without rejecting already accepted and persisted events.

## 9.4 Retry Strategy

Default backoff:

```php
[
    10,
    60,
    300,
    1800,
    7200,
]
```

These values represent seconds.

Support per-source configuration and maximum attempts.

Retry transient failures.

Examples:

- Temporary network failures.
- Database connectivity issues.
- Temporary third-party API errors.
- Explicitly retryable application exceptions.

Do not retry permanent failures indefinitely.

## 9.5 Exception Classification

Implement an explicit exception hierarchy.

At minimum:

- `RetryableWebhookException`.
- `NonRetryableWebhookException`.

A non-retryable failure should move directly to the DLQ.

A retryable failure should follow the configured backoff policy.

Unknown exceptions should follow a documented default classification policy. Avoid silently treating every failure as permanently retryable or permanently non-retryable.

## 9.6 Dead-Letter Queue

Move events to `DeadLettered` when:

- Maximum attempts are exhausted.
- A non-retryable exception occurs.
- An explicitly configured permanent failure condition occurs.

Record the reason and preserve all previous attempt history.

Dispatch `WebhookDeadLettered` when an event enters the DLQ.

The dashboard must make DLQ events easy to inspect and replay.

## 9.7 Replay

Implement `ReplayWebhookAction`.

Requirements:

- Only eligible events may be replayed.
- Prevent simultaneous replay of the same event.
- Preserve historical attempts.
- Record replay metadata.
- Support optional edited payloads.
- Preserve the original payload.
- Record payload modifications in an audit trail.
- Dispatch processing through the normal queue pipeline.
- Apply rate limits to bulk replay.

---

# 10. Artisan Commands

Provide the following commands.

## 10.1 Replay

```bash
php artisan webhook-shield:replay 123
```

Replay events by source:

```bash
php artisan webhook-shield:replay --source=stripe
```

Replay dead-lettered events:

```bash
php artisan webhook-shield:replay --status=dead_letter
```

## 10.2 Prune

```bash
php artisan webhook-shield:prune --days=30
```

Requirements:

- Respect configured retention policies.
- Avoid deleting active or processing events.
- Preserve records needed for auditability where configured.
- Delete related attempts consistently.
- Provide safe confirmation or dry-run behavior for destructive operations where appropriate.

## 10.3 Stats

```bash
php artisan webhook-shield:stats
```

Display:

- Total events.
- Pending events.
- Processing events.
- Delivered events.
- Failed events.
- Dead-lettered events.
- Success rate.
- Source breakdown.

---

# 11. Dashboard

## 11.1 Technology

Build the dashboard with:

- Inertia.js.
- Vue 3.
- TypeScript.
- Tailwind CSS.
- shadcn-vue.

## 11.2 Access Control

Default dashboard path:

`/webhook-shield`

Protect dashboard access with a Laravel Gate:

```php
Gate::define('viewWebhookShield', function ($user) {
    return $user->isAdmin();
});
```

The example is illustrative. The package must not assume that every consuming application has an `isAdmin()` method.

Consumers should be able to define or customize the authorization policy.

Test unauthorized access thoroughly.

## 11.3 Dashboard Overview

Display:

- Total received events.
- Successful deliveries.
- Failed deliveries.
- Pending events.
- Dead-lettered events.
- Processing throughput.
- Success rate.
- Recent event activity.
- Source distribution.
- DLQ alerts.

Metrics must be calculated efficiently without loading every event record.

## 11.4 Events Explorer

Provide:

- Source filtering.
- Status filtering.
- Event type filtering.
- Date-range filtering.
- Search.
- Sorting.
- Pagination.

Use database-level filtering and pagination.

Do not retrieve all records and filter them in application memory.

## 11.5 Event Inspector

Display:

- Event metadata.
- Original payload.
- Relevant request headers.
- Current status.
- Attempt history.
- Processing timeline.
- Exception details.
- Delivery duration.
- Payload comparison.

Protect sensitive data and avoid exposing secrets in the UI.

## 11.6 Payload Diff

Allow users to compare:

- Original payload.
- Edited replay payload.
- Previous payload versions where available.

Provide a readable JSON diff.

## 11.7 Replay Interface

Provide:

- One-click replay.
- Confirmation before replay.
- Optional payload editor.
- Payload validation.
- Original payload preservation.
- Audit trail for modifications.
- Clear processing feedback.

## 11.8 Bulk Operations

Support:

- Multi-select DLQ events.
- Bulk replay.
- Rate-limited bulk processing.
- Purge confirmation.
- Clear success and failure feedback.

Bulk operations must be authorized and protected against accidental destructive actions.

## 11.9 Dashboard Tests

Test:

- Unauthorized users receive 403.
- Authorized users receive 200.
- Inertia responses contain expected props.
- Filters return correct results.
- Pagination works.
- Replay authorization is enforced.
- Bulk replay authorization and rate limits work.
- Sensitive payload fields are appropriately protected.

---

# 12. Configuration

Publish:

`config/webhook-shield.php`

Example configuration:

```php
<?php

return [
    'enabled' => env('WEBHOOK_SHIELD_ENABLED', true),

    'sources' => [
        'stripe' => [
            'enabled' => true,

            'verifier' => \Justiceroyale1\WebhookShield\Infrastructure\Verifiers\StripeSignatureVerifier::class,

            'secret' => env('STRIPE_WEBHOOK_SECRET'),

            'rate_limit' => '120/minute',

            'max_attempts' => 5,

            'handler' => \App\Webhooks\HandleStripeWebhook::class,
        ],

        'github' => [
            'enabled' => true,

            'verifier' => \Justiceroyale1\WebhookShield\Infrastructure\Verifiers\GitHubSignatureVerifier::class,

            'secret' => env('GITHUB_WEBHOOK_SECRET'),

            'rate_limit' => '60/minute',

            'max_attempts' => 5,

            'handler' => null,
        ],

        'shopify' => [
            'enabled' => true,

            'verifier' => \Justiceroyale1\WebhookShield\Infrastructure\Verifiers\ShopifySignatureVerifier::class,

            'secret' => env('SHOPIFY_WEBHOOK_SECRET'),

            'rate_limit' => '120/minute',

            'max_attempts' => 5,

            'handler' => null,
        ],
    ],

    'queue' => [
        'connection' => env('WEBHOOK_SHIELD_QUEUE_CONNECTION'),

        'queue' => env('WEBHOOK_SHIELD_QUEUE', 'webhooks'),
    ],

    'backoff_seconds' => [
        10,
        60,
        300,
        1800,
        7200,
    ],

    'timestamp_tolerance' => 300,

    'retention_days' => 30,

    'dashboard' => [
        'enabled' => true,

        'path' => 'webhook-shield',

        'middleware' => ['web', 'auth'],
    ],
];
```

This is an illustrative baseline, not a final validated configuration schema.

The implementation must validate configuration, document defaults, and ensure that secrets are never exposed through published configuration output or dashboard responses.

Support custom sources and custom verifiers without requiring modifications to the package.

---

# 13. Service Provider

Implement:

`WebhookShieldServiceProvider`

Responsibilities:

- Register package configuration.
- Register service bindings.
- Register database migrations.
- Register routes.
- Register Artisan commands.
- Register dashboard assets and views.
- Register package event listeners where necessary.
- Support Laravel package auto-discovery.
- Support configuration publishing.

The package must work through Laravel's normal Composer auto-discovery mechanism.

Expected provider:

```php
Justiceroyale1\WebhookShield\WebhookShieldServiceProvider
```

---

# 14. Testing Strategy

## 14.1 Test-Driven Development

Use strict Red → Green → Refactor TDD.

For every implementation batch:

1. Write the failing test first.
2. Run the relevant test to confirm it fails for the expected reason.
3. Implement the minimum required functionality.
4. Run the test suite.
5. Refactor without breaking behavior.
6. Run static analysis and formatting checks.

Do not implement large features before defining their expected behavior through tests.

## 14.2 Pest

Use Pest for all automated tests.

Prefer:

```php
test('it rejects an invalid webhook signature', function () {
    // ...
});
```

Use `test()` rather than `it()`.

## 14.3 Testbench Setup

Configure Testbench to:

- Register the package service provider.
- Load package configuration.
- Run package migrations.
- Use SQLite in-memory for fast tests.
- Provide fake queue, cache, and event services where appropriate.
- Support HTTP request testing.
- Support Artisan command testing.

Use dedicated integration test configurations for MySQL and PostgreSQL.

## 14.4 Architecture Tests

Use Pest architecture testing capabilities to enforce:

- Domain must not depend on Infrastructure.
- Domain must not depend on Presentation.
- Domain must not import Illuminate classes.
- Application must not depend on concrete Infrastructure implementations.
- Controllers must not contain core business logic.
- Classes must follow strict typing conventions.
- Namespace boundaries must remain consistent.

Architecture tests should enforce actual dependency boundaries rather than superficial naming conventions.

## 14.5 Required Test Coverage

Test:

- Valid signatures.
- Invalid signatures.
- Expired timestamps.
- Unknown sources.
- Duplicate requests.
- Concurrent duplicate requests.
- Malformed payloads.
- Persistence failures.
- Queue dispatch failures.
- Handler resolution.
- Successful processing.
- Retryable failures.
- Non-retryable failures.
- Backoff behavior.
- Attempt history.
- DLQ transitions.
- Replay.
- Concurrent replay prevention.
- Payload modifications.
- Dashboard authorization.
- Dashboard filtering and pagination.
- Artisan commands.
- Retention and pruning.

---

# 15. End-to-End Use Cases

Implement the following high-value use-case tests.

## 15.1 StripeFlashSaleSpikeTest

Simulate a high-volume Stripe webhook spike.

Scenario:

- 500 concurrent `checkout.session.completed` events.
- 15% duplicate requests.
- Valid signatures.
- Traffic arriving faster than the application can process it.

Verify:

- Duplicate events are not processed twice.
- Every accepted unique event is durably persisted.
- No accepted event is silently lost.
- Processing is throttled according to configuration.
- Successful fulfillment happens exactly once.
- Event statuses and attempt counts remain consistent.

## 15.2 DeploymentOutageRecoveryTest

Simulate a temporary processing outage.

Verify:

- Ingestion failures are distinguishable from processing failures.
- Persisted events are not lost during processing outages.
- Failed events enter the appropriate retry or DLQ lifecycle.
- Recovery makes eligible events available for replay.
- Bulk replay processes all eligible events.
- Historical attempts remain intact.

## 15.3 SecurityAndPoisonPillTest

Simulate malicious and malformed requests.

Verify:

- Forged signatures are rejected.
- Tampered payloads are rejected.
- Expired signatures are rejected.
- Malformed requests are handled safely.
- Non-retryable poison-pill events do not block healthy traffic.
- Internal errors are not leaked to webhook senders.
- Sensitive headers and secrets are not exposed.

---

# 16. Documentation

Use VitePress for package documentation.

Documentation should cover:

1. Introduction.
2. Installation.
3. Requirements and compatibility.
4. Configuration.
5. Webhook endpoint setup.
6. Stripe integration.
7. GitHub integration.
8. Shopify integration.
9. Custom sources.
10. Custom signature verifiers.
11. Custom webhook handlers.
12. Constructor dependency injection.
13. Idempotency.
14. Queue configuration.
15. Rate limiting.
16. Retry policies.
17. Dead-letter queue.
18. Replay.
19. Dashboard.
20. Artisan commands.
21. Security.
22. Data retention.
23. Architecture.
24. Troubleshooting.
25. Upgrade guide.

Include:

- Architecture diagrams.
- Installation examples.
- Configuration examples.
- Handler examples.
- Dashboard screenshots.
- Operational recommendations.
- Security considerations.

Deploy documentation through GitHub Pages using:

`.github/workflows/docs.yml`

The documentation deployment must be independent of the package's Composer release workflow.

---

# 17. Composer Package Configuration

The root `composer.json` is the package's actual Composer manifest.

It must contain:

- Correct package name.
- Description.
- License.
- PHP constraints.
- Laravel component dependencies.
- PSR-4 autoloading.
- Development dependencies.
- Laravel service provider auto-discovery.
- Appropriate scripts.

Example structure:

```json
{
    "name": "justiceroyale1/laravel-webhook-shield",
    "description": "Self-hosted webhook ingestion, buffering, retries and delivery monitoring for Laravel.",
    "type": "library",
    "license": "MIT",
    "require": {
        "php": "^8.4 || ^8.5",
        "illuminate/contracts": "^12.0",
        "illuminate/support": "^12.0"
    },
    "require-dev": {
        "orchestra/testbench": "^10.0",
        "pestphp/pest": "^3.0",
        "pestphp/pest-plugin-laravel": "^3.0"
    },
    "autoload": {
        "psr-4": {
            "Justiceroyale1\\WebhookShield\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "Justiceroyale1\\WebhookShield\\Tests\\": "tests/"
        }
    },
    "extra": {
        "laravel": {
            "providers": [
                "Justiceroyale1\\WebhookShield\\WebhookShieldServiceProvider"
            ]
        }
    },
    "scripts": {
        "test": "pest",
        "analyse": "phpstan analyse",
        "format": "pint"
    }
}
```

This example illustrates the intended structure. Confirm actual package versions and compatible Laravel constraints before implementation.

Do not unnecessarily require the full `laravel/framework` dependency if the package can work with the appropriate Illuminate components.

Ensure the package's declared dependencies accurately reflect all runtime classes and services it uses.

---

# 18. CI/CD

## 18.1 CI Workflow

Create:

`.github/workflows/ci.yml`

Run checks on pull requests and pushes to the main branch.

The workflow should include:

- Composer dependency installation.
- PHP version matrix for supported versions.
- Pest test suite.
- PHPStan analysis.
- Pint formatting check.
- Frontend dependency installation.
- Frontend production build.
- Committed asset freshness verification.
- Composer validation.

Where practical, include MySQL and PostgreSQL integration jobs.

## 18.2 Required Commands

The following commands must run successfully:

```bash
./vendor/bin/pest
./vendor/bin/phpstan analyse
./vendor/bin/pint --test
composer validate --strict
npm run build:package
```

The frontend build command should match the final package tooling configuration.

Do not claim checks pass unless they have actually been executed.

## 18.3 Release Workflow

Use Git tags to publish package releases.

Example:

```bash
git tag -a v1.0.0 -m "Initial release of Laravel Webhook Shield"

git push origin v1.0.0
```

Packagist should track the GitHub repository and receive release updates through its configured GitHub integration/webhook.

Do not introduce a subtree-splitting workflow or a second distribution repository.

---

# 19. Packagist Publishing Guide

Create a temporary file:

`PACKAGIST_PUBLISHING.md`

This file will contain the manual publishing checklist and can be removed after the first successful publication and verification.

## 19.1 Validate the Package

From the repository root:

```bash
composer validate --strict
```

Resolve all validation errors before submission.

## 19.2 Submit to Packagist

1. Visit https://packagist.org/.
2. Sign in using GitHub.
3. Open the Submit Package page.
4. Enter:

   `https://github.com/justiceroyale1/laravel-webhook-shield`

5. Submit the repository.
6. Confirm that Packagist recognizes:

   `justiceroyale1/laravel-webhook-shield`

## 19.3 Configure GitHub Integration

Verify that the Packagist GitHub integration/webhook is installed and active.

Do not assume that signing in with GitHub automatically configures repository update notifications.

Confirm that new tags and commits trigger Packagist updates.

## 19.4 Publish the First Release

After all checks pass:

```bash
git tag -a v1.0.0 -m "Initial release of Laravel Webhook Shield"

git push origin v1.0.0
```

Verify:

- The tag exists on GitHub.
- Packagist detects version `v1.0.0`.
- The package can be installed without requiring `@dev`.
- The compiled frontend assets are included in the Composer distribution.
- The package installs and boots successfully in a fresh Laravel application.

## 19.5 Verify Installation

In a separate Laravel application:

```bash
composer require justiceroyale1/laravel-webhook-shield

php artisan vendor:publish --tag="webhook-shield-config"

php artisan migrate
```

Verify package auto-discovery, migrations, routes, configuration, and dashboard assets.

After successful publication and verification, `PACKAGIST_PUBLISHING.md` may be deleted.

Keep permanent installation and release instructions in the README and VitePress documentation.

---

# 20. Target Developer Experience

The package should provide a straightforward installation process.

## 20.1 Installation

```bash
composer require justiceroyale1/laravel-webhook-shield

php artisan vendor:publish --tag="webhook-shield-config"

php artisan migrate
```

## 20.2 Configure a Source

Example:

```php
'stripe' => [
    'verifier' => StripeSignatureVerifier::class,
    'secret' => env('STRIPE_WEBHOOK_SECRET'),
    'rate_limit' => '120/minute',
    'max_attempts' => 5,
    'handler' => HandleStripeWebhook::class,
],
```

## 20.3 Configure the Webhook Provider

Configure the provider's webhook endpoint to point to:

```text
https://example.com/webhook-shield/ingest/stripe
```

## 20.4 Inspect Events

Open:

```text
https://example.com/webhook-shield
```

Authorized users should be able to inspect events, view delivery history, review failures, and replay eligible events.

## 20.5 Run Maintenance Commands

```bash
php artisan webhook-shield:stats

php artisan webhook-shield:replay 123

php artisan webhook-shield:replay --source=stripe

php artisan webhook-shield:replay --status=dead_letter

php artisan webhook-shield:prune --days=30
```

---

# 21. Implementation Plan

Implement the project in six independent batches.

**Important:** Complete one batch, report its results, and stop for human review. Do not proceed to the next batch without explicit approval.

## Batch 1: Package Foundation and CI

Objectives:

- Establish the root-level Composer package structure.
- Configure `composer.json`.
- Configure PSR-4 autoloading.
- Configure Laravel service provider auto-discovery.
- Integrate Orchestra Testbench.
- Set up Pest.
- Set up PHPStan at level 8.
- Set up Pint.
- Configure package configuration publishing.
- Establish initial migrations structure.
- Add architecture tests.
- Set up GitHub CI.
- Set up isolated frontend build tooling.
- Establish committed frontend distribution assets.

Acceptance criteria:

- Composer package validates.
- Testbench boots the package.
- Service provider auto-discovery works.
- Configuration can be published.
- Initial tests pass.
- Architecture boundaries are enforced.
- CI executes all required checks.
- No full Laravel host application is required.

## Batch 2: Domain Model and Persistence

Objectives:

Implement:

- EventStatus.
- IdempotencyKey.
- HmacSignature.
- WebhookHeaders.
- Payload.
- WebhookEvent.
- DeliveryAttempt.
- WebhookIngested.
- WebhookDelivered.
- WebhookAttemptFailed.
- WebhookDeadLettered.

Implement contracts for:

- Webhook repositories.
- Delivery attempts.
- Event queries.
- Idempotency extraction.
- Replay operations.

Implement migrations and Eloquent repositories.

Acceptance criteria:

- Domain tests pass.
- Persistence tests pass.
- Unique source/idempotency constraints work.
- Relationships are correct.
- SQLite, MySQL, and PostgreSQL compatibility is verified.

## Batch 3: Ingestion, Signature Verification, and Idempotency

Objectives:

- Implement the ingestion endpoint.
- Implement signature verifier contracts.
- Implement Stripe verification.
- Implement GitHub verification.
- Implement Shopify verification.
- Implement generic HMAC verification.
- Implement custom verifier registration.
- Implement idempotency key extraction.
- Implement atomic duplicate protection.
- Persist raw payload and relevant headers.
- Dispatch processing jobs safely.

Acceptance criteria:

- Valid signatures are accepted.
- Invalid signatures are rejected.
- Expired signatures are rejected.
- Duplicate requests are not reprocessed.
- Concurrent requests do not create duplicate events.
- Unknown sources are rejected.
- Malformed requests are handled safely.
- Queue or persistence failures cannot silently lose acknowledged events.

## Batch 4: Processing, Rate Limiting, Retries, and DLQ

Objectives:

- Implement WebhookHandlerContract.
- Implement ProcessWebhookJob.
- Implement container-based handler resolution.
- Implement rate limiting.
- Implement concurrency protection.
- Implement retry backoff.
- Implement exception classification.
- Implement attempt history.
- Implement DLQ transitions.
- Implement ReplayWebhookAction.
- Implement Artisan commands.

Acceptance criteria:

- Successful processing marks events Delivered.
- Retryable errors follow the configured retry policy.
- Non-retryable errors enter the DLQ.
- Maximum attempts are respected.
- Attempt history remains consistent.
- Concurrent replay is prevented.
- Bulk replay is rate-limited.
- Maintenance commands work.

## Batch 5: Dashboard

Objectives:

- Build the Inertia/Vue dashboard.
- Implement overview metrics.
- Implement event explorer.
- Implement event inspector.
- Implement payload diff.
- Implement replay interface.
- Implement bulk operations.
- Implement authorization.
- Compile assets into `dist/`.
- Commit compiled assets.

Acceptance criteria:

- Dashboard authorization works.
- Metrics are calculated efficiently.
- Filters and pagination operate at database level.
- Event details and attempt history are visible.
- Replay works through the normal queue pipeline.
- Payload edits are auditable.
- Host Vite configuration does not interfere.
- Consumers do not need Node.js to use the dashboard.

## Batch 6: Use Cases, Documentation, and Publication

Objectives:

- Implement StripeFlashSaleSpikeTest.
- Implement DeploymentOutageRecoveryTest.
- Implement SecurityAndPoisonPillTest.
- Complete README.
- Complete VitePress documentation.
- Configure GitHub Pages deployment.
- Verify package compatibility.
- Verify production frontend assets.
- Create Packagist publishing checklist.
- Validate release workflow.
- Publish the first stable release.

Acceptance criteria:

- All automated tests pass.
- Static analysis passes.
- Formatting checks pass.
- Frontend assets are current.
- Documentation builds successfully.
- Package installs in a fresh Laravel application.
- Packagist detects the first stable release.
- Dashboard works without requiring a frontend build in the consuming application.

---

# 22. Cross-Cutting Requirements

These requirements apply throughout implementation.

## Reliability

- Never acknowledge an event that has not been durably accepted.
- Prevent duplicate processing.
- Preserve attempt history.
- Make retry behavior predictable.
- Avoid losing accepted events during queue outages.
- Make replay safe and auditable.

## Security

- Verify signatures before accepting events.
- Use constant-time signature comparison.
- Validate timestamp tolerance.
- Protect dashboard access.
- Avoid exposing secrets.
- Apply configurable payload and header redaction.
- Validate replay payload modifications.
- Avoid leaking internal exceptions.

## Performance

- Use database indexes appropriately.
- Avoid loading entire event collections for metrics.
- Use database pagination.
- Use queue-based processing.
- Apply source-specific rate limiting.
- Avoid unnecessary payload transformations.
- Handle concurrent ingestion safely.

## Maintainability

- Enforce architectural boundaries.
- Prefer explicit contracts.
- Keep controllers thin.
- Keep domain logic independent.
- Write tests before implementation.
- Document important design decisions.
- Avoid unnecessary dependencies.

## Developer Experience

- Installation should be straightforward.
- Configuration should be discoverable.
- Defaults should be sensible.
- Custom handlers should be easy to register.
- Custom signature verifiers should be easy to implement.
- Dashboard setup should require minimal configuration.
- Documentation should include practical examples.

---

# 23. Definition of Done

The project is considered complete when:

1. The package is a standalone Composer library at the root of `justiceroyale1/laravel-webhook-shield`.
2. Orchestra Testbench provides the Laravel testing environment.
3. No full Laravel host application is maintained in the package repository.
4. The package supports the documented webhook providers.
5. Signature verification works correctly.
6. Duplicate webhook processing is prevented.
7. Accepted events are durably persisted and reliably dispatched.
8. Queue processing, retries, and DLQ work correctly.
9. Replay is safe and auditable.
10. The dashboard is fully functional and protected.
11. Compiled frontend assets are committed to `dist/`.
12. Consumers do not need Node.js or npm to use the dashboard.
13. Automated tests pass.
14. PHPStan passes.
15. Pint passes.
16. Frontend assets are up to date.
17. Documentation builds successfully.
18. The package installs into a fresh Laravel application.
19. Packagist recognizes the package and its stable release.
20. The repository contains no unnecessary host application or distribution infrastructure.

---

# 24. Instructions for the AI Coding Agent

Act as a senior Laravel package architect and engineer.

Implement the project according to this specification.

Follow these rules:

1. Treat the repository root as the Composer package root.
2. Do not create a nested `webhook-shield/` package directory.
3. Do not create or maintain a separate distribution repository.
4. Do not introduce subtree-splitting workflows.
5. Use Orchestra Testbench instead of a full Laravel host application for package testing.
6. Keep the package compatible with the explicitly supported Laravel and PHP versions.
7. Use strict TDD: Red → Green → Refactor.
8. Write tests before implementation.
9. Enforce the Domain, Application, Infrastructure, and Presentation boundaries.
10. Use Laravel conventions where appropriate.
11. Keep compiled frontend assets in the repository's root `dist/` directory.
12. Ensure the dashboard does not depend on the consuming application's Vite build.
13. Do not claim tests or checks pass unless they have actually been executed.
14. Do not introduce unnecessary dependencies.
15. Do not silently change the public API or configuration contract.
16. Document architectural decisions and important trade-offs.
17. Stop after each implementation batch and wait for human review.

At the end of each batch, provide:

### Implementation Summary
Explain what was implemented.

### Architectural Decisions & Trade-offs
Explain important decisions, alternatives considered, and any compromises.

### Tests and Verification
Report the actual results of:

```bash
./vendor/bin/pest

./vendor/bin/phpstan analyse

./vendor/bin/pint --test

composer validate --strict

npm run build:package
```

Only report commands relevant to the completed batch, and clearly identify any command that was not run.

### Known Issues and Technical Debt
List incomplete work, known limitations, and risks.

### Files Changed
List the important files created, modified, or removed.

Then stop and wait for explicit approval before starting the next batch.

---

# Final Architectural Decision

The project will use a **single-repository, root-level Composer package architecture**.

```text
GitHub:
justiceroyale1/laravel-webhook-shield
                 |
                 v
        Composer package root
                 |
                 v
              Packagist
                 |
                 v
       Laravel applications
```

The repository contains:

- Package source code.
- Package configuration.
- Database migrations.
- Automated tests.
- Orchestra Testbench.
- Frontend source.
- Committed compiled frontend assets.
- Documentation.
- CI and release workflows.

The separate Laravel starter repository remains available for real-world integration testing, but is not part of the package distribution.

**There is one source of truth, one Composer package, one GitHub repository, and one Packagist listing.**
