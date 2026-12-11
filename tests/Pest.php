<?php

declare(strict_types=1);

use WebhookShield\Tests\TestCase;

pest()->extend(TestCase::class)
    ->in('Feature', 'Unit', 'Integration', 'Architecture');
