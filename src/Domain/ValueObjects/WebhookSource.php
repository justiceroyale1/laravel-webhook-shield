<?php

declare(strict_types=1);

namespace WebhookShield\Domain\ValueObjects;

enum WebhookSource: string
{
    case Stripe = 'stripe';
    case GitHub = 'github';
    case Shopify = 'shopify';
}
