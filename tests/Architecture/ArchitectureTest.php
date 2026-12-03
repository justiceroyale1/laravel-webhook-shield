<?php

declare(strict_types=1);

arch('domain is framework independent')
    // @phpstan-ignore method.notFound
    ->expect('WebhookShield\Domain')
    ->not->toUse(['Illuminate']);

arch('application depends on contracts rather than concrete infrastructure')
    // @phpstan-ignore method.notFound
    ->expect('WebhookShield\Application')
    ->not->toUse(['WebhookShield\Infrastructure\Database\Models']);

arch('source classes use strict types')
    // @phpstan-ignore method.notFound
    ->expect('WebhookShield')
    ->toUseStrictTypes();
