<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Domain\Events\WebhookIngested;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookSource;
use WebhookShield\Infrastructure\Queue\ProcessWebhookJob;
use WebhookShield\Tests\Support\NullIdempotencyKeyExtractor;
use WebhookShield\Tests\Support\ThrowingIdempotencyKeyExtractor;

use function Pest\Laravel\artisan;

beforeEach(function () {

    artisan('migrate', ['--database' => 'sqlite']);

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

final class InvalidWebhookVerifier {}

test('it accepts a valid stripe webhook and persists its raw payload', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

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

test('it stores and queues a webhook with a single insert before replying', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_single_insert","type":"invoice.paid"}';

    DB::enableQueryLog();
    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => stripeRequestPayload($payload)['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(202)
        ->and(DB::getQueryLog())->toHaveCount(1)
        ->and(DB::getQueryLog()[0]['query'])->toStartWith('insert');
    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('it rejects invalid and expired signatures', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    $payload = '{"id":"evt_invalid","type":"invoice.paid"}';

    $invalid = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.time().',v1=bad',
    ], $payload);

    $expiredTimestamp = time() - 301;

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

    $unknown = $this->postJson('/webhook-shield/ingest/unknown', ['ok' => true]);

    $timestamp = time();
    $stripeSignature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.not-json', 'stripe-secret');

    $malformed = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $stripeSignature,
    ], 'not-json');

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

    $first = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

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

    $github = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::GitHub->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $githubPayload, 'github-secret'),
        'HTTP_X_GITHUB_DELIVERY' => 'github-delivery-1',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $githubPayload);

    $shopifyPayload = '{"id":"shopify-id","topic":"orders/create"}';

    $shopify = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Shopify->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $shopifyPayload, 'shopify-secret', true)),
        'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'shopify-delivery-1',
        'HTTP_X_SHOPIFY_TOPIC' => 'orders/create',
    ], $shopifyPayload);

    expect($github->getStatusCode())->toBe(202)
        ->and($shopify->getStatusCode())->toBe(202);
});

test('it rejects empty webhook payloads', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '';
    $request = stripeRequestPayload($payload);

    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(400)
        ->and(app(WebhookRepositoryContract::class)->findBySourceAndIdempotencyKey(
            WebhookSource::Stripe->value,
            ''
        ))->toBeNull();

    Queue::assertNothingPushed();
});

dataset('invalid verifier configurations', [
    'missing verifier' => [
        null,
    ],
    'empty verifier' => [
        '',
    ],
    'unresolvable verifier' => [
        'WebhookShield\\Tests\\NonExistentVerifier',
    ],
    'verifier does not implement the contract' => [
        InvalidWebhookVerifier::class,
    ],
]);

test('it returns a temporary failure when the configured verifier is invalid', function (mixed $verifier) {
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.verifier',
        $verifier
    );

    $payload = '{"id":"evt_invalid_verifier","type":"invoice.paid"}';

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        $payload,
    );

    expect($response->getStatusCode())->toBe(503);

    Queue::assertNothingPushed();
})->with('invalid verifier configurations');

test('it rejects a webhook when the signing secret is not configured', function () {
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret',
        ''
    );

    $payload = '{"id":"evt_missing_secret","type":"invoice.paid"}';

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        $payload,
    );

    expect($response->getStatusCode())->toBe(401);

    Queue::assertNothingPushed();

    $eventsTable = (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
    expect(DB::table($eventsTable)
        ->where('event_id', 'evt_missing_secret')
        ->exists())->toBeFalse();
});

test('it returns a temporary failure when the idempotency extractor cannot be resolved', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.idempotency_extractor',
        'WebhookShield\\Tests\\MissingIdempotencyExtractor',
    );

    $request = stripeRequestPayload(
        '{"id":"evt_invalid_extractor","type":"invoice.paid"}',
    );

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $request['payload'],
    );

    expect($response->status())->toBe(503)
        ->and($response->json('error'))->toBe('Temporary internal failure');

    Queue::assertNothingPushed();
});

test('it returns a malformed response when the idempotency key cannot be extracted', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.idempotency_extractor',
        NullIdempotencyKeyExtractor::class,
    );

    $request = stripeRequestPayload(
        '{"id":"evt_missing_idempotency_key","type":"invoice.paid"}',
    );

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $request['payload'],
    );

    expect($response->status())->toBe(400)
        ->and($response->json('error'))->toBe('Malformed webhook request');

    Queue::assertNothingPushed();
});

test('it returns a temporary failure when an exception occurs during ingestion', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.idempotency_extractor',
        ThrowingIdempotencyKeyExtractor::class,
    );

    $request = stripeRequestPayload(
        '{"id":"evt_extractor_exception","type":"invoice.paid"}',
    );

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $request['payload'],
    );

    expect($response->status())->toBe(503)
        ->and($response->json('error'))->toBe('Temporary internal failure');

    Queue::assertNothingPushed();
});

test('it returns a duplicate response when the Redis buffer rejects an already ingested event', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    config()->set('webhook-shield.buffer.driver', 'redis');

    $eventId = 'evt_'.Str::uuid7();

    $payload = json_encode([
        'id' => $eventId,
        'type' => 'invoice.paid',
    ], JSON_THROW_ON_ERROR);

    $firstRequest = stripeRequestPayload($payload);

    $firstResponse = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $firstRequest['headers'][WebhookHeader::StripeSignature->value],
        ],
        $firstRequest['payload'],
    );

    expect($firstResponse->status())->toBe(202);

    // Submit the same event again with a fresh valid signature.
    $secondRequest = stripeRequestPayload($payload);

    $secondResponse = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $secondRequest['headers'][WebhookHeader::StripeSignature->value],
        ],
        $secondRequest['payload'],
    );

    expect($secondResponse->status())->toBe(200)
        ->and($secondResponse->json())->toBe(['duplicate' => true])
        ->and($secondResponse->headers->get(WebhookHeader::DuplicateResponse->value))->toBe('true');
})->group('redis');

test('it uses the default idempotency extractor when none is configured', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.idempotency_extractor',
        null,
    );

    $request = stripeRequestPayload(
        '{"id":"evt_default_extractor","type":"invoice.paid"}',
    );

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $request['payload'],
    );

    $response->assertAccepted();
});

test('it returns temporary failure when the configured idempotency extractor is invalid', function () {
    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $extractorClass = 'Tests\\Fixtures\\InvalidIdempotencyExtractor';

    // Make the Laravel container resolve the configured class to an invalid object.
    app()->bind($extractorClass, fn () => new stdClass);

    config([
        'webhook-shield.sources.stripe.idempotency_extractor' => $extractorClass,
    ]);

    $request = stripeRequestPayload(
        '{"id":"evt_test_123","type":"payment_intent.succeeded"}',
    );

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $request['payload'],
    );

    $response
        ->assertStatus(503)
        ->assertJson([
            'error' => 'Temporary internal failure',
        ]);

    Queue::assertNothingPushed();
});

test('it defaults event type to unknown when no event type can be resolved', function () {
    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret',
        'whsec_test'
    );

    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.event_type_header',
        null
    );

    config()->set(
        'webhook-shield.sources.'.WebhookSource::Stripe->value.'.event_type_payload_field',
        null
    );

    $payload = '{"id":"evt_ingest_unknown","data":{"object":{}}}';
    $request = stripeRequestPayload($payload);

    $response = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $payload,
    );

    expect($response->getStatusCode())->toBe(202);

    $repository = app(WebhookRepositoryContract::class);

    $event = $repository->findBySourceAndIdempotencyKey(
        WebhookSource::Stripe->value,
        'evt_ingest_unknown',
    );

    expect($event)->not->toBeNull()
        ->and($event?->eventType)->toBe('unknown')
        ->and($event?->payload->raw())->toBe($payload);

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

dataset('invalid webhook header configurations', [
    'string' => 'Stripe-Signature',
    'integer' => 123,
    'boolean' => true,
    'object' => (object) ['header' => 'Stripe-Signature'],
]);

test('it ignores invalid configured headers when creating an event', function (mixed $headers) {
    $source = WebhookSource::Stripe->value;

    config()->set("webhook-shield.sources.{$source}.secret", 'whsec_test');
    config()->set("webhook-shield.sources.{$source}.headers", $headers);

    $payload = '{"id":"evt_invalid_headers","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    $response = $this->call(
        'POST',
        "/webhook-shield/ingest/{$source}",
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
        ],
        $payload,
    );

    expect($response->getStatusCode())->toBe(202);

    $repository = app(WebhookRepositoryContract::class);

    $event = $repository->findBySourceAndIdempotencyKey(
        $source,
        'evt_invalid_headers',
    );

    expect($event)->not->toBeNull()
        ->and($event?->headers->all())->toBe([]);

    Queue::assertPushed(ProcessWebhookJob::class, 1);
})->with('invalid webhook header configurations');

test('it dispatches a webhook ingested event after successfully ingesting a webhook', function () {
    Event::fake([WebhookIngested::class]);

    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(202);

    Event::assertDispatched(
        WebhookIngested::class,
        fn (WebhookIngested $event): bool => $event->event->source === WebhookSource::Stripe->value
            && $event->event->eventType === 'invoice.paid'
            && $event->event->idempotencyKey->value() === 'evt_ingest_1'
            && $event->event->payload->raw() === $payload
    );

    Event::assertDispatchedTimes(WebhookIngested::class, 1);
});

test('it does not dispatch a webhook ingested event for duplicate webhooks', function () {
    Event::fake([WebhookIngested::class]);

    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ];

    $firstResponse = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [], [], [], $server, $payload,
    );

    $secondResponse = $this->call(
        'POST',
        '/webhook-shield/ingest/'.WebhookSource::Stripe->value,
        [], [], [], $server, $payload,
    );

    expect($firstResponse->getStatusCode())->toBe(202)
        ->and($secondResponse->getStatusCode())->toBe(200);

    Event::assertDispatchedTimes(WebhookIngested::class, 1);
});

test('it allows consumers to listen for successfully ingested webhooks', function () {
    $receivedEvents = [];

    Event::listen(
        WebhookIngested::class,
        function (WebhookIngested $event) use (&$receivedEvents): void {
            $receivedEvents[] = $event;
        },
    );

    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(202)
        ->and($receivedEvents)->toHaveCount(1)
        ->and($receivedEvents[0])->toBeInstanceOf(WebhookIngested::class)
        ->and($receivedEvents[0]->event->source)->toBe(WebhookSource::Stripe->value)
        ->and($receivedEvents[0]->event->eventType)->toBe('invoice.paid')
        ->and($receivedEvents[0]->event->payload->raw())->toBe($payload);
});

test('it does not dispatch a webhook ingested event when signature verification fails', function () {
    Event::fake([WebhookIngested::class]);

    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';

    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 'invalid-signature',
    ], $payload);

    expect($response->getStatusCode())->toBe(401);

    Event::assertNotDispatched(WebhookIngested::class);
});

test('it dispatches a WebhookIngested event after successful ingestion', function () {
    Event::fake([WebhookIngested::class]);

    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(202);

    Event::assertDispatched(WebhookIngested::class);

    $repository = app(WebhookRepositoryContract::class);
    $event = $repository->findBySourceAndIdempotencyKey(
        WebhookSource::Stripe->value,
        'evt_ingest_1',
    );

    expect($event)->not->toBeNull()
        ->and($event?->payload->raw())->toBe($payload)
        ->and($event?->eventType)->toBe('invoice.paid');

    Queue::assertPushed(ProcessWebhookJob::class, 1);
});

test('it logs an error when a WebhookIngested listener fails', function () {
    $loggedMessages = [];

    Log::listen(function ($message) use (&$loggedMessages) {
        $loggedMessages[] = $message;
    });

    Event::listen(
        WebhookIngested::class,
        fn (WebhookIngested $event) => throw new RuntimeException('Event listener failed.')
    );

    config()->set('webhook-shield.sources.'.WebhookSource::Stripe->value.'.secret', 'whsec_test');

    $payload = '{"id":"evt_ingest_1","type":"invoice.paid"}';
    $request = stripeRequestPayload($payload);

    $response = $this->call('POST', '/webhook-shield/ingest/'.WebhookSource::Stripe->value, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $request['headers'][WebhookHeader::StripeSignature->value],
    ], $payload);

    expect($response->getStatusCode())->toBe(202);

    $repository = app(WebhookRepositoryContract::class);
    $event = $repository->findBySourceAndIdempotencyKey(
        WebhookSource::Stripe->value,
        'evt_ingest_1',
    );

    expect($event)->not->toBeNull()
        ->and($event?->payload->raw())->toBe($payload)
        ->and($event?->eventType)->toBe('invoice.paid');

    Queue::assertPushed(ProcessWebhookJob::class, 1);

    $failureLog = collect($loggedMessages)->first(
        fn ($message): bool => $message->message === 'Webhook ingested event listener failed.'
    );

    expect($failureLog)->not->toBeNull()
        ->and($failureLog->context['event_id'])->toBe($event?->id)
        ->and($failureLog->context['source'])->toBe(WebhookSource::Stripe->value)
        ->and($failureLog->context['exception'])->toBe(RuntimeException::class)
        ->and($failureLog->context['message'])->toBe('Event listener failed.');
});
