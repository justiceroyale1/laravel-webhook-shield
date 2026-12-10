<?php

use WebhookShield\Application\DTOs\DashboardSourceDto;
use WebhookShield\Domain\ValueObjects\WebhookSource;

test('it serializes dashboard source data to an array', function () {
    $dto = new DashboardSourceDto(
        source: WebhookSource::Stripe->value,
        total: 25,
    );

    expect($dto->toArray())->toBe([
        'source' => WebhookSource::Stripe->value,
        'total' => 25,
    ]);
});
