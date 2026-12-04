<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Domain\ValueObjects\WebhookSource;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\withExceptionHandling;
use function Pest\Laravel\withMiddleware;

$originalEnv = null;

beforeEach(function () use (&$originalEnv): void {
    // @phpstan-ignore method.notFound
    $this->artisan('migrate', ['--database' => 'sqlite'])->run();

    // Laravel disables CSRF middleware during tests by default.
    // Re-enable it explicitly so we get real 419 responses when tokens are missing.
    $csrfMiddleware = class_exists(PreventRequestForgery::class)
        ? PreventRequestForgery::class
        : 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken';

    withMiddleware($csrfMiddleware);

    // Allow test users past the dashboard authorization gate
    Gate::define('viewWebhookShield', fn () => true);

    // Tell Laravel's CSRF middleware not to bypass verification for this test
    $originalEnv = app()->environment();
    app()['env'] = 'local';
});

afterEach(function () use (&$originalEnv): void {
    app()['env'] = $originalEnv;
});

test('accepts unauthenticated POST requests without a CSRF token on the ingestion route', function (): void {
    withExceptionHandling();
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    // @phpstan-ignore method.notFound
    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    // Should not fail with 419 (CSRF) or 401/302 (Auth)
    expect($response->status())->not->toBeIn([401, 419]);
});

test('enforces CSRF protection on dashboard POST and DELETE routes', function (): void {

    /** @var WebhookRepositoryContract $repository */
    $repository = app(WebhookRepositoryContract::class);

    $event = WebhookEvent::pending(
        id: (string) Str::uuid(),
        source: WebhookSource::Stripe->value,
        eventType: 'invoice.paid',
        idempotencyKey: IdempotencyKey::fromString('payment-1'),
        payload: Payload::fromRaw('{"id":"payment-1"}'),
        headers: WebhookHeaders::fromArray(['X-Webhook-ID' => 'payment-1']),
    );

    $event->startProcessing();
    $event->markFailed('Generic error');
    $repository->save($event);

    $anotherEvent = WebhookEvent::pending(
        id: (string) Str::uuid(),
        source: WebhookSource::Stripe->value,
        eventType: 'payment.failed',
        idempotencyKey: IdempotencyKey::fromString('payment-2'),
        payload: Payload::fromRaw('{"id":"payment-2"}'),
        headers: WebhookHeaders::fromArray([]),
    );

    $anotherEvent->startProcessing();
    $anotherEvent->markFailed('Generic error');
    $repository->save($anotherEvent);

    // 1. Dashboard POST replay route without a CSRF token -> 419 Page Expired
    actingAs(dashboardUser())
        ->post("/webhook-shield/events/{$event->id}/replay")
        ->assertStatus(419);

    // 2. Dashboard POST bulk replay route without a CSRF token -> 419 Page Expired
    actingAs(dashboardUser())
        ->post('/webhook-shield/events/replay-bulk', ['ids' => [$event->id, $anotherEvent->id]])
        ->assertStatus(419);

    // 3. Dashboard DELETE purge route without a CSRF token -> 419 Page Expired
    actingAs(dashboardUser())
        ->delete('/webhook-shield/events')
        ->assertStatus(419);

});

test('does not attach web or CSRF middleware to the ingestion route definition', function (): void {
    $route = Route::getRoutes()->getByName('webhook-shield.ingest');

    assert($route instanceof RoutingRoute);

    expect($route->gatherMiddleware())->not->toContain('web');
});
