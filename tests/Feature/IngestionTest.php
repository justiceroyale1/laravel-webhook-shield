<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookSource;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;

beforeEach(function () {
    // @phpstan-ignore method.notFound
    $this->artisan('migrate', ['--database' => 'sqlite'])->run();

    config()->set('webhook-shield.buffer.driver', 'database');

    Queue::fake();
});

/**
 * @return array{
 *     payload: string,
 *     headers: array<string,string>
 * }
 */
function stripeRequestPayload(string $payload, string $secret = 'whsec_test'): array
{
    $timestamp = time();

    return [
        'payload' => $payload,
        'headers' => [
            'Content-Type' => 'application/json',
            WebhookHeader::StripeSignature->value => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret),
        ],
    ];
}

test('it accepts a valid stripe webhook and persists its raw payload', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    // @phpstan-ignore method.notFound
    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(202);

    $repository = app(WebhookRepositoryContract::class);
    $event = $repository->findBySourceAndIdempotencyKey(WebhookSource::Stripe->value, 'evt_ingest_1');
    expect($event)->not->toBeNull()
        ->and($event?->payload->raw())->toBe($payload)
        ->and($event?->eventType)->toBe('invoice.paid');

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('it rejects invalid and expired signatures', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_invalid","type":"invoice.paid"}';

    // @phpstan-ignore method.notFound
    $invalid = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1=bad',
    ], $payload);

    $expiredTimestamp = time() - 301;
    // @phpstan-ignore method.notFound
    $expired = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$expiredTimestamp.',v1='.hash_hmac('sha256', $expiredTimestamp.'.'.$payload, 'whsec_test'),
    ], $payload);

    expect($invalid->getStatusCode())->toBe(401)
        ->and($expired->getStatusCode())->toBe(401)
        ->and(app(WebhookRepositoryContract::class)->findBySourceAndIdempotencyKey(WebhookSource::Stripe->value, 'evt_invalid'))->toBeNull();
});

test('it rejects unknown sources malformed payloads and missing idempotency keys', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::GitHub->value.'.secret', 'github-secret');
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'stripe-secret');
    config()->set('webhook-shield.strict_json_validation', true);

    // @phpstan-ignore method.notFound
    $unknown = $this->postJson('/webhook-shield/ingest/unknown', ['ok' => true]);

    $timestamp = time();
    $stripeSignature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.not-json', 'stripe-secret');

    // @phpstan-ignore method.notFound
    $malformed = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $stripeSignature,
    ], 'not-json');

    // @phpstan-ignore method.notFound
    $github = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::GitHub->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', '{}', 'github-secret'),
    ], '{}');

    expect($unknown->getStatusCode())->toBe(404)
        ->and($malformed->getStatusCode())->toBe(400)
        ->and($github->getStatusCode())->toBe(400);
});

test('it preserves the event when queue dispatch fails', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    app()->bind(DurableWebhookDispatcherContract::class, fn (): DurableWebhookDispatcherContract => new class implements DurableWebhookDispatcherContract
    {
        public function dispatch(string $eventId, string $source): void
        {
            throw new RuntimeException('Simulated queue outage');
        }
    });

    $payload = '{"id":"evt_queue_failure","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    // @phpstan-ignore method.notFound
    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    // execute() catches dispatch exceptions, logs them, and still returns 202 Accepted
    expect($response->getStatusCode())->toBe(202);

    $event = app(WebhookRepositoryContract::class)->findBySourceAndIdempotencyKey(WebhookSource::Stripe->value, 'evt_queue_failure');
    expect($event)->not->toBeNull();

    $eventsTable = (string) config('webhook-shield.table_names.events');
    if ($eventsTable !== '' && Schema::hasTable($eventsTable)) {
        expect(DB::table($eventsTable)->where('id', $event?->id)->exists())->toBeTrue();
    }
});

test('it returns duplicate for repeated requests and dispatches once', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_duplicate","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    // @phpstan-ignore method.notFound
    $first = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);
    // @phpstan-ignore method.notFound
    $second = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($first->getStatusCode())->toBe(202)
        ->and($second->getStatusCode())->toBe(200)
        ->and($second->headers->get('X-Webhook-Shield-Duplicate'))->toBe('true');

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('it verifies github and shopify webhooks', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::GitHub->value.'.secret', 'github-secret');
    config()->set('webhook-shield.sources.'.WebhookSource::Shopify->value.'.secret', 'shopify-secret');

    $githubPayload = '{"id":"github-id"}';
    // @phpstan-ignore method.notFound
    $github = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::GitHub->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $githubPayload, 'github-secret'),
        'HTTP_X_GITHUB_DELIVERY' => 'github-delivery-1',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $githubPayload);

    $shopifyPayload = '{"id":"shopify-id","topic":"orders/create"}';
    // @phpstan-ignore method.notFound
    $shopify = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Shopify->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $shopifyPayload, 'shopify-secret', true)),
        'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'shopify-delivery-1',
        'HTTP_X_SHOPIFY_TOPIC' => 'orders/create',
    ], $shopifyPayload);

    expect($github->getStatusCode())->toBe(202)
        ->and($shopify->getStatusCode())->toBe(202);
});
