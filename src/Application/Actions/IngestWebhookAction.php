<?php

declare(strict_types=1);

namespace WebhookShield\Application\Actions;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\Contracts\IngestBufferContract;
use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Application\DTOs\IngestionResult;
use WebhookShield\Application\DTOs\IngestionStage;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\Events\WebhookIngested;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

final readonly class IngestWebhookAction
{
    private bool $useRedisBuffer;

    private bool $strictJsonValidation;

    public function __construct(
        private WebhookRepositoryContract $events,
        private IdempotencyKeyExtractorContract $extractors,
        private DurableWebhookDispatcherContract $dispatcher,
        private IngestBufferContract $buffer,
        ?bool $useRedisBuffer = null,
        ?bool $strictJsonValidation = null,
    ) {
        $this->useRedisBuffer = $useRedisBuffer ?? (config('webhook-shield.buffer.driver') === 'redis');
        $this->strictJsonValidation = $strictJsonValidation ?? (bool) config('webhook-shield.strict_json_validation', true);
    }

    /** @param array<string,string|list<string>|null> $headers */
    public function execute(string $source, string $rawPayload, array $headers): IngestionResult
    {
        $stage = IngestionStage::SourceResolution;
        $idempotencyKey = null;
        $eventId = null;

        try {
            // 1. Source resolution (fast config lookup)
            $sourceConfig = $this->resolveSource($source);
            if ($sourceConfig === null) {
                return IngestionResult::unknownSource();
            }

            // 2. Cheap empty-body guard before crypto or JSON parsing
            if ($rawPayload === '') {
                $stage = IngestionStage::PayloadValidation;

                return IngestionResult::malformed();
            }

            // 3. Signature verification BEFORE JSON decoding
            $stage = IngestionStage::VerifierResolution;
            $verifier = $this->resolveVerifier($source, $sourceConfig);
            if ($verifier === null) {
                return IngestionResult::temporaryFailure();
            }

            $secret = (string) ($sourceConfig['secret'] ?? '');
            if ($secret === '') {
                $stage = IngestionStage::SignatureVerification;
                $this->logFailure($stage, $source, null, new RuntimeException('Webhook secret is not configured.'));

                return IngestionResult::invalidSignature();
            }

            $stage = IngestionStage::SignatureVerification;
            if (! $verifier->verify($rawPayload, $headers, $secret)) {
                $this->logFailure($stage, $source, null, new RuntimeException('Webhook signature verification failed.'));

                return IngestionResult::invalidSignature();
            }

            // 4. Optional strict JSON check (runs C-level json_validate before allocating objects)
            if ($this->strictJsonValidation) {
                $stage = IngestionStage::PayloadValidation;
                if (! json_validate($rawPayload)) {
                    return IngestionResult::malformed();
                }
            }

            // 5. Wrap headers & lazy payload once for extraction + event creation
            $webhookHeaders = WebhookHeaders::fromArray($headers);
            $decodedPayload = new DecodedWebhookPayload($rawPayload);

            // 6. Idempotency key extraction
            $stage = IngestionStage::ExtractorResolution;
            $extractor = $this->resolveExtractor($source, $sourceConfig);
            if ($extractor === null) {
                $this->logFailure($stage, $source, null, new RuntimeException('Invalid idempotency key extractor.'));

                return IngestionResult::temporaryFailure();
            }

            $stage = IngestionStage::IdempotencyExtraction;
            $idempotencyKey = $extractor->extract($source, $webhookHeaders, $decodedPayload);
            if ($idempotencyKey === null) {
                $this->logFailure($stage, $source, null, new RuntimeException('Idempotency key could not be extracted.'));

                return IngestionResult::malformed();
            }

            // 7. Fast path: Redis Stream buffer
            $stage = IngestionStage::EventCreation;
            $event = $this->createEvent($source, $sourceConfig, $decodedPayload, $webhookHeaders, $idempotencyKey);
            $eventId = $event->id;

            // 8. Redis Stream buffer
            if ($this->useRedisBuffer) {
                return $this->ingestViaRedisBuffer(
                    $source,
                    $sourceConfig,
                    $decodedPayload,
                    $webhookHeaders,
                    $idempotencyKey,
                    $event,
                    $stage,
                );
            }

            // 9. Fallback durable DB path
            $stage = IngestionStage::Persistence;
            if (! $this->events->insertIfNotExists($event)) {
                $stage = IngestionStage::DuplicateLookup;

                return IngestionResult::duplicate();
            }

            $stage = IngestionStage::QueueDispatch;
            try {
                $this->dispatcher->dispatch($event->id, $event->source);
            } catch (Throwable $queueException) {
                $this->logFailure(
                    $stage,
                    $source,
                    $idempotencyKey->value(),
                    $queueException,
                    $event->id,
                );
            }

            $this->dispatchIngestedEvent($event);

            return IngestionResult::accepted($event->id);
        } catch (Throwable $exception) {
            $this->logFailure(
                $stage,
                $source,
                $idempotencyKey?->value(),
                $exception,
                $eventId,
            );

            return IngestionResult::temporaryFailure();
        }
    }

    /**
     * @param  array<string, mixed>  $sourceConfig
     */
    private function ingestViaRedisBuffer(
        string $source,
        array $sourceConfig,
        DecodedWebhookPayload $payload,
        WebhookHeaders $headers,
        IdempotencyKey $idempotencyKey,
        WebhookEvent $event,
        IngestionStage &$stage,
    ): IngestionResult {
        $stage = IngestionStage::Persistence;
        $relevantHeaders = $this->relevantHeaders($headers, $this->configuredHeaderNames($sourceConfig));

        $bufferResult = $this->buffer->push(
            envelope: new WebhookEnvelope(
                eventId: $event->id,
                source: $source,
                eventType: $this->eventType($sourceConfig, $headers, $payload),
                idempotencyKey: $idempotencyKey->value(),
                payload: $payload->raw, // Raw string untouched—zero re-encoding
                headers: $relevantHeaders,
            ),
        );

        if (! $bufferResult->accepted) {
            return IngestionResult::duplicate($bufferResult->eventId);
        }

        $this->dispatchIngestedEvent($event);

        return IngestionResult::accepted($bufferResult->eventId);
    }

    private function dispatchIngestedEvent(WebhookEvent $event): void
    {
        try {
            Event::dispatch(new WebhookIngested($event));
        } catch (Throwable $exception) {
            Log::error('Webhook ingested event listener failed.', [
                'event_id' => $event->id,
                'source' => $event->source,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /** @return array<string,mixed>|null */
    private function resolveSource(string $source): ?array
    {
        $sources = (array) config('webhook-shield.sources', []);
        $sourceConfig = $sources[$source] ?? null;

        if (! is_array($sourceConfig) || ($sourceConfig['enabled'] ?? true) !== true) {
            $this->logFailure(IngestionStage::SourceResolution, $source, null, new RuntimeException('Source is unknown or disabled.'));

            return null;
        }

        return $sourceConfig;
    }

    /** @param array<string,mixed> $sourceConfig */
    private function resolveVerifier(string $source, array $sourceConfig): ?SignatureVerifierContract
    {
        $verifierClass = $sourceConfig['verifier'] ?? null;
        if (! is_string($verifierClass) || $verifierClass === '') {
            $this->logFailure(IngestionStage::VerifierResolution, $source, null, new RuntimeException('Verifier is not configured.'));

            return null;
        }

        try {
            $verifier = app($verifierClass);
        } catch (Throwable $exception) {
            $this->logFailure(IngestionStage::VerifierResolution, $source, null, $exception);

            return null;
        }

        if (! $verifier instanceof SignatureVerifierContract) {
            $this->logFailure(IngestionStage::VerifierResolution, $source, null, new RuntimeException('Configured verifier does not implement SignatureVerifierContract.'));

            return null;
        }

        return $verifier;
    }

    /** @param array<string,mixed> $sourceConfig */
    private function resolveExtractor(string $source, array $sourceConfig): ?IdempotencyKeyExtractorContract
    {
        $extractorClass = $sourceConfig['idempotency_extractor'] ?? null;

        try {
            $extractor = is_string($extractorClass) && $extractorClass !== ''
                ? app($extractorClass)
                : $this->extractors;
        } catch (Throwable $exception) {
            $this->logFailure(IngestionStage::ExtractorResolution, $source, null, $exception);

            return null;
        }

        if (! $extractor instanceof IdempotencyKeyExtractorContract) {
            $this->logFailure(IngestionStage::ExtractorResolution, $source, null, new RuntimeException('Configured idempotency extractor is invalid.'));

            return null;
        }

        return $extractor;
    }

    /**
     * @param  array<string,mixed>  $sourceConfig
     */
    private function createEvent(
        string $source,
        array $sourceConfig,
        DecodedWebhookPayload $payload,
        WebhookHeaders $headers,
        IdempotencyKey $idempotencyKey,
    ): WebhookEvent {
        return WebhookEvent::pending(
            id: (string) Str::uuid7(),
            source: $source,
            eventType: $this->eventType($sourceConfig, $headers, $payload),
            idempotencyKey: $idempotencyKey,
            payload: Payload::fromRaw($payload->raw),
            headers: $headers->only($this->configuredHeaderNames($sourceConfig)),
        );
    }

    private function logFailure(IngestionStage $stage, string $source, ?string $idempotencyKey, Throwable $exception, ?string $eventId = null): void
    {
        Log::error('Webhook ingestion failure.', [
            'stage' => $stage->value,
            'source' => $source,
            'idempotency_key' => $idempotencyKey,
            'event_id' => $eventId,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }

    /**
     * @param  array<string,mixed>  $sourceConfig
     */
    private function eventType(array $sourceConfig, WebhookHeaders $headers, DecodedWebhookPayload $payload): string
    {
        $headerName = $sourceConfig['event_type_header'] ?? null;
        if (is_string($headerName) && $headerName !== '') {
            $value = $headers->first($headerName);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        $payloadField = $sourceConfig['event_type_payload_field'] ?? null;
        if (is_string($payloadField) && $payloadField !== '') {
            $value = $payload->get($payloadField);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return 'unknown';
    }

    /** @param array<string,mixed> $sourceConfig
     * @return list<string>
     */
    private function configuredHeaderNames(array $sourceConfig): array
    {
        $configured = $sourceConfig['headers'] ?? [];
        if (! is_array($configured)) {
            return [];
        }

        $names = [];
        foreach ($configured as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @param  list<string>  $names
     * @return array<string,string|list<string>|null>
     */
    private function relevantHeaders(WebhookHeaders $headers, array $names): array
    {
        $relevant = [];

        foreach ($names as $name) {
            $value = $headers->get($name);
            if ($value !== null) {
                $relevant[$name] = $value;
            }
        }

        return $relevant;
    }
}
