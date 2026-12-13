<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Presentation\Http\Controllers\WebhookDashboardController;
use WebhookShield\Presentation\Http\Requests\DashboardEventsRequest;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Gate::define('viewWebhookShield', fn (): bool => true);
});

/**
 * @param  array<string, mixed>  $parameters
 */
function dashboardJsonRequest(
    string $method = 'GET',
    array $parameters = [],
): Request {
    return Request::create(
        '/webhook-shield',
        $method,
        $parameters,
        [],
        [],
        ['HTTP_ACCEPT' => 'application/json'],
    );
}

/**
 * @param  array<string, mixed>  $filters
 */
function dashboardEventsRequest(array $filters = []): DashboardEventsRequest
{
    Gate::define('viewWebhookShield', fn ($user = null): bool => true);

    $request = Request::create(
        '/webhook-shield/events',
        'GET',
        $filters,
        [],
        [],
        ['HTTP_ACCEPT' => 'application/json'],
    );

    $formRequest = DashboardEventsRequest::createFrom($request);

    $formRequest->setContainer(app());
    $formRequest->setRedirector(app('redirect'));
    $formRequest->validateResolved();

    return $formRequest;
}

test('returns overview metrics as JSON', function (): void {
    createDashboardEvent();
    createDashboardEvent([
        'status' => EventStatus::Delivered->value,
    ]);

    $controller = app(WebhookDashboardController::class);

    $response = $controller->overview(dashboardJsonRequest());

    assert($response instanceof JsonResponse);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))
        ->toHaveKey('metrics')
        ->and($response->getData(true)['metrics']['total'])
        ->toBe(2);
});

test('returns the overview as an Inertia response', function (): void {
    $controller = app(WebhookDashboardController::class);

    $response = $controller->overview(Request::create('/webhook-shield'));

    assert($response instanceof JsonResponse);

    expect($response)->toBeInstanceOf(InertiaResponse::class);
});

test('returns filtered events as JSON', function (): void {
    createDashboardEvent([
        'source' => 'stripe',
        'event_type' => 'invoice.paid',
    ]);

    createDashboardEvent([
        'source' => 'github',
        'event_type' => 'push',
    ]);

    $controller = app(WebhookDashboardController::class);

    $response = $controller->events(
        dashboardEventsRequest(['source' => 'stripe']),
    );

    expect($response)
        ->toBeInstanceOf(JsonResponse::class);

    assert($response instanceof JsonResponse);

    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($data)->toHaveKey('events')
        ->and($data['events']['data'])->toHaveCount(1)
        ->and($data['events']['data'][0]['source'])->toBe('stripe');
});

test('returns events as an Inertia response', function (): void {
    $controller = app(WebhookDashboardController::class);

    $request = dashboardEventsRequest();

    // The request's Accept header determines the response type.
    $request->headers->remove('Accept');

    $response = $controller->events($request);

    expect($response)->toBeInstanceOf(InertiaResponse::class);
});

test('returns an event detail as JSON', function (): void {
    $event = createDashboardEvent();

    $controller = app(WebhookDashboardController::class);

    $response = $controller->event(
        dashboardJsonRequest(),
        $event,
    );

    expect($response)
        ->toBeInstanceOf(JsonResponse::class);

    assert($response instanceof JsonResponse);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))
        ->toHaveKey('event')
        ->and($response->getData(true)['event']['id'])
        ->toBe((string) $event->getKey());
});

test('returns an event detail as an Inertia response', function (): void {
    $event = createDashboardEvent();

    $controller = app(WebhookDashboardController::class);

    $response = $controller->event(
        Request::create('/webhook-shield/events/'.$event->getKey()),
        $event,
    );

    expect($response)->toBeInstanceOf(InertiaResponse::class);
});

test('returns 404 when event details cannot be found', function (): void {
    $event = createDashboardEvent();

    $event->delete();

    $controller = app(WebhookDashboardController::class);

    expect(fn () => $controller->event(
        dashboardJsonRequest(),
        $event,
    ))->toThrow(NotFoundHttpException::class);
});

test('replays an event using the real replay implementation', function (): void {
    Queue::fake();

    $event = createDashboardEvent([
        'status' => EventStatus::Failed->value,
    ]);

    $controller = app(WebhookDashboardController::class);

    expect($event->attempts)->toBe(1);

    $response = $controller->replay(
        dashboardJsonRequest('POST'),
        (string) $event->getKey(),
    );

    $event->refresh();

    expect($response)
        ->toBeInstanceOf(JsonResponse::class);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))
        ->toMatchArray([
            'ok' => true,
            'event' => (string) $event->getKey(),
        ])
        ->and($event->status)->toBe(EventStatus::Processing->value)
        ->and($event->attempts)->toBe(2)
        ->and(
            DeliveryAttemptModel::query()
                ->where('webhook_event_id', $event->getKey())
                ->where('attempt_number', 2)
                ->exists()
        )->toBeTrue();
});

test('replays an event with an edited payload', function (): void {
    Queue::fake();

    $event = createDashboardEvent([
        'status' => EventStatus::Failed->value,
        'payload' => '{"id":"original","amount":100}',
    ]);

    $editedPayload = '{"id":"edited","amount":200}';

    $controller = app(WebhookDashboardController::class);

    $response = $controller->replay(
        dashboardJsonRequest('POST', [
            'payload' => $editedPayload,
        ]),
        (string) $event->getKey(),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['ok'])->toBeTrue();

    $event->refresh();

    expect($event->status)->toBe(EventStatus::Processing->value);
});

test('replays multiple events using the real replay implementation', function (): void {
    Queue::fake();

    $first = createDashboardEvent([
        'status' => EventStatus::Failed->value,
    ]);

    $second = createDashboardEvent([
        'status' => EventStatus::DeadLettered->value,
    ]);

    $controller = app(WebhookDashboardController::class);

    $response = $controller->replayMany(
        dashboardJsonRequest('POST', [
            'ids' => [
                (string) $first->getKey(),
                (string) $second->getKey(),
            ],
        ]),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))
        ->toMatchArray([
            'ok' => true,
            'replayed' => 2,
        ]);

    $first->refresh();
    $second->refresh();

    expect($first->status)->toBe(EventStatus::Processing->value)
        ->and($second->status)->toBe(EventStatus::Processing->value);
});

test('purges dead-lettered events', function (): void {
    $deadLettered = createDashboardEvent([
        'status' => EventStatus::DeadLettered->value,
    ]);

    $failed = createDashboardEvent([
        'status' => EventStatus::Failed->value,
    ]);

    $controller = app(WebhookDashboardController::class);

    $response = $controller->purge(
        dashboardJsonRequest('DELETE', [
            'confirm' => true,
            'ids' => [
                (string) $deadLettered->getKey(),
                (string) $failed->getKey(),
            ],
        ]),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))
        ->toMatchArray([
            'ok' => true,
            'purged' => 1,
        ]);

    $event = WebhookEventModel::query()->find($deadLettered->getKey());
    $failed = WebhookEventModel::query()->find($failed->getKey());

    assert($event instanceof WebhookEventModel);
    assert($failed instanceof WebhookEventModel);

    expect($event)->toBeNull()
        ->and($failed)->not->toBeNull();
});
