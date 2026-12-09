<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use WebhookShield\WebhookShieldServiceProvider;

test('the package service provider is registered', function () {
    /** @var Application $app */
    $app = app();

    expect($app->getProvider(WebhookShieldServiceProvider::class))->not->toBeNull();
});

test('the package configuration is available', function () {
    expect(config('webhook-shield.enabled'))->toBeTrue()
        ->and(config('webhook-shield.dashboard.path'))->toBe('webhook-shield');
});

test('the package configuration can be published', function () {
    /** @var Application $app */
    $app = app();
    $provider = $app->getProvider(WebhookShieldServiceProvider::class);

    expect($provider)->not->toBeNull();
    assert($provider instanceof WebhookShieldServiceProvider);

    expect($provider->pathsToPublish(WebhookShieldServiceProvider::class, 'webhook-shield-config'))
        ->not->toBeEmpty();
});

test('the package registers the viewWebhookShield gate', function () {
    expect(Gate::has('viewWebhookShield'))->toBeTrue();
});

test('the viewWebhookShield gate allows access in local environment', function () {
    app()['env'] = 'local';

    expect(Gate::allows('viewWebhookShield'))->toBeTrue();
});

test('the viewWebhookShield gate denies access outside local environment', function () {
    app()['env'] = 'staging';

    expect(Gate::allows('viewWebhookShield'))->toBeFalse();
});
