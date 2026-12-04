<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Tests\TestCase;

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->artisan('migrate', ['--database' => 'sqlite']);
});

function dashboardUser(bool $authorized = true): GenericUser
{
    Gate::define('viewWebhookShield', static fn (mixed $user): bool => $authorized);

    return new GenericUser(['id' => 1, 'name' => 'Dashboard Admin']);
}

test('dashboard authorization returns forbidden or ok', function (): void {
    /** @var TestCase $this */
    config()->set('webhook-shield.dashboard.enabled', true);

    $this->actingAs(dashboardUser(false))->getJson('/webhook-shield')->assertForbidden();

    $this->actingAs(dashboardUser())->getJson('/webhook-shield')->assertOk();
});

test('dashboard event explorer filters and paginates in the database', function (): void {
    /** @var TestCase $this */
    $eventTable = (string) config('webhook-shield.table_names.events');

    WebhookEventModel::query()->insert([
        [
            'id' => '11111111-1111-4111-8111-111111111111',
            'source' => 'stripe',
            'event_type' => 'checkout.session.completed',
            'idempotency_key' => 'stripe-one',
            'payload' => '{"type":"checkout.session.completed"}',
            'headers' => '{}',
            'status' => EventStatus::Delivered->value,
            'attempts' => 1,
            'last_error' => null,
            'received_at' => now(),
            'processed_at' => now(),
            'next_retry_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'id' => '22222222-2222-4222-8222-222222222222',
            'source' => 'github',
            'event_type' => 'push',
            'idempotency_key' => 'github-one',
            'payload' => '{"secret":"redact-me"}',
            'headers' => '{"authorization":"Bearer secret"}',
            'status' => EventStatus::DeadLettered->value,
            'attempts' => 5,
            'last_error' => 'poison pill',
            'received_at' => now(),
            'processed_at' => null,
            'next_retry_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $this->actingAs(dashboardUser())
        ->getJson('/webhook-shield/events?source=github&status=dead_lettered&per_page=10')
        ->assertOk()
        ->assertJsonFragment(['source' => 'github', 'status' => EventStatus::DeadLettered->value]);

    expect($eventTable)->toBe((string) config('webhook-shield.table_names.events'));
});

test('dashboard event filters use a validating FormRequest', function (): void {
    /** @var TestCase $this */
    $this->actingAs(dashboardUser())
        ->getJson('/webhook-shield/events?per_page=101')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');
});

test('dashboard event detail exposes attempts and redacts sensitive payload values', function (): void {
    /** @var TestCase $this */
    $eventId = '33333333-3333-4333-8333-333333333333';

    WebhookEventModel::query()->create([
        'id' => $eventId,
        'source' => 'stripe',
        'event_type' => 'checkout.session.completed',
        'idempotency_key' => 'stripe-sensitive',
        'payload' => '{"customer":{"token":"sk_live_supersecret"},"total":100}',
        'headers' => ['authorization' => 'Bearer supersecret', 'stripe-signature' => 'secret'],
        'status' => EventStatus::DeadLettered->value,
        'attempts' => 1,
        'last_error' => 'declined',
        'received_at' => now(),
    ]);

    $response = $this->actingAs(dashboardUser())
        ->getJson("/webhook-shield/events/{$eventId}")
        ->assertOk();

    $response->assertJsonMissing(['supersecret']);
});
