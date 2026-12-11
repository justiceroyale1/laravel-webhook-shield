
<?php

use WebhookShield\Infrastructure\Cache\CacheKey;

test('it defines the expected cache keys', function () {
    expect(CacheKey::Ingestion->value)->toBe('webhook-shield:ingestion')
        ->and(CacheKey::Processing->value)->toBe('webhook-shield:processing')
        ->and(CacheKey::ProcessingRate->value)->toBe('webhook-shield')
        ->and(CacheKey::Replay->value)->toBe('webhook-shield:replay')
        ->and(CacheKey::BulkReplay->value)->toBe('webhook-shield:replay:bulk');
});

test('it generates cache keys for an id', function () {
    expect(CacheKey::Ingestion->forId('123'))
        ->toBe('webhook-shield:ingestion:123')
        ->and(CacheKey::Processing->forId('123'))
        ->toBe('webhook-shield:processing:123')
        ->and(CacheKey::ProcessingRate->forId('123'))
        ->toBe('webhook-shield:123')
        ->and(CacheKey::Replay->forId('123'))
        ->toBe('webhook-shield:replay:123')
        ->and(CacheKey::BulkReplay->forId('123'))
        ->toBe('webhook-shield:replay:bulk:123');
});

test('it generates cache keys for a source', function () {
    expect(CacheKey::Ingestion->forSource('stripe'))
        ->toBe('webhook-shield:ingestion:stripe')
        ->and(CacheKey::Processing->forSource('stripe'))
        ->toBe('webhook-shield:processing:stripe')
        ->and(CacheKey::ProcessingRate->forSource('stripe'))
        ->toBe('webhook-shield:stripe')
        ->and(CacheKey::Replay->forSource('stripe'))
        ->toBe('webhook-shield:replay:stripe')
        ->and(CacheKey::BulkReplay->forSource('stripe'))
        ->toBe('webhook-shield:replay:bulk:stripe');
});

test('it generates ingestion cache keys using source and idempotency key', function () {
    expect(CacheKey::Ingestion->forIngestion('stripe', 'evt_123'))
        ->toBe('webhook-shield:ingestion:stripe:evt_123')
        ->and(CacheKey::Processing->forIngestion('stripe', 'evt_123'))
        ->toBe('webhook-shield:processing:stripe:evt_123')
        ->and(CacheKey::ProcessingRate->forIngestion('stripe', 'evt_123'))
        ->toBe('webhook-shield:stripe:evt_123')
        ->and(CacheKey::Replay->forIngestion('stripe', 'evt_123'))
        ->toBe('webhook-shield:replay:stripe:evt_123')
        ->and(CacheKey::BulkReplay->forIngestion('stripe', 'evt_123'))
        ->toBe('webhook-shield:replay:bulk:stripe:evt_123');
});
