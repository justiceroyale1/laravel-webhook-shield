<?php

declare(strict_types=1);

namespace WebhookShield\Application\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;
use WebhookShield\Application\Contracts\AtomicIngestionLockContract;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\Contracts\IngestBufferContract;
use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\DTOs\IngestionResult;
use WebhookShield\Application\DTOs\IngestionStage;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;

final readonly class IngestWebhookAction
{
    public function __construct(
        private WebhookRepositoryContract $events,
        private IdempotencyKeyExtractorContract $extractors,
        private AtomicIngestionLockContract $lock,
        private DurableWebhookDispatcherContract $dispatcher,
        private IngestBufferContract $buffer,
    ) {}

    /** @param array<string,string|list<string>|null> $headers */
    public function execute(string $source, string $rawPayload, array $headers): IngestionResult
    {
        $stage = IngestionStage::SourceResolution;
        $idempotencyKey = null;
        $eventId = null;
        $lockAcquired = false;

        try {
            $sourceConfig = $this->resolveSource($source);
            if ($sourceConfig === null) {
                return IngestionResult::unknownSource();
            }

            $stage = IngestionStage::PayloadValidation;
            $payloadResult = $this->validatePayload($source, $rawPayload);
            if ($payloadResult !== null) {
                return $payloadResult;
            }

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
            $signatureValid = $verifier->verify($rawPayload, $headers, $secret);
            if (! $signatureValid) {
                $this->logFailure($stage, $source, null, new RuntimeException('Webhook signature verification failed.'));

                return IngestionResult::invalidSignature();
            }

            $stage = IngestionStage::ExtractorResolution;
            $extractor = $this->resolveExtractor($source, $sourceConfig);
            if ($extractor === null) {
                return IngestionResult::temporaryFailure();
            }

            $stage = IngestionStage::IdempotencyExtraction;
            $idempotencyKey = $extractor->extract($source, $headers, $rawPayload);
            if ($idempotencyKey === null) {
                $this->logFailure($stage, $source, null, new RuntimeException('Idempotency key could not be extracted.'));

                return IngestionResult::malformed();
            }

            if (config('webhook-shield.buffer.driver') === 'redis') {
                return $this->ingestViaRedisBuffer($source, $sourceConfig, $rawPayload, $headers, $idempotencyKey, $eventId, $stage);
            }

            $stage = IngestionStage::AtomicLock;
            $lockAcquired = $this->lock->acquire($source, $idempotencyKey->value());

            $stage = IngestionStage::DuplicateLookup;
            $existing = $this->events->findBySourceAndIdempotencyKey($source, $idempotencyKey->value());
            if ($existing !== null) {
                return IngestionResult::duplicate($existing->id);
            }

            $stage = IngestionStage::EventCreation;
            $event = $this->createEvent($source, $sourceConfig, $rawPayload, $headers, $idempotencyKey);
            $eventId = $event->id;

            $stage = IngestionStage::Persistence;
            $this->dispatcher->persistAndOutbox($event);

            $stage = IngestionStage::QueueDispatch;
            $this->dispatcher->dispatch($event);

            $stage = IngestionStage::OutboxUpdate;
            $this->dispatcher->markDispatched($event->id);

            return IngestionResult::accepted($event->id);
        } catch (UniqueConstraintViolationException $exception) {
            $stage = IngestionStage::UniqueConstraintRace;

            return $this->handleUniqueRace(
                $source,
                $idempotencyKey?->value(),
                $exception,
            );
        } catch (Throwable $exception) {
            $this->logFailure(
                $stage,
                $source,
                $idempotencyKey?->value(),
                $exception,
                $eventId,
            );

            return IngestionResult::temporaryFailure();
        } finally {
            if ($lockAcquired && $idempotencyKey !== null) {
                try {
                    $this->lock->release($source, $idempotencyKey->value());
                } catch (Throwable $exception) {
                    $this->logFailure(IngestionStage::LockRelease, $source, $idempotencyKey->value(), $exception);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $sourceConfig
     * @param  array<string, string|list<string>|null>  $headers
     *
     * @param-out string $eventId
     */
    private function ingestViaRedisBuffer(
        string $source,
        array $sourceConfig,
        string $rawPayload,
        array $headers,
        IdempotencyKey $idempotencyKey,
        ?string &$eventId,
        IngestionStage &$stage,
    ): IngestionResult {
        $stage = IngestionStage::Persistence;
        $eventId = (string) Str::uuid();

        $bufferResult = $this->buffer->push(
            envelope: new WebhookEnvelope(
                eventId: $eventId,
                source: $source,
                eventType: $this->eventType($sourceConfig, $headers, $rawPayload),
                idempotencyKey: $idempotencyKey->value(),
                headers: $headers,
                payload: $rawPayload,
                receivedAt: now()->toIso8601String(),
            ),
        );

        if (! $bufferResult->accepted) {
            return IngestionResult::duplicate($bufferResult->eventId);
        }

        return IngestionResult::accepted($bufferResult->eventId);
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

    private function validatePayload(string $source, string $payload): ?IngestionResult
    {
        if (trim($payload) === '') {
            $this->logFailure(IngestionStage::PayloadValidation, $source, null, new RuntimeException('Payload is empty.'));

            return IngestionResult::malformed();
        }

        try {
            json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $this->logFailure(IngestionStage::PayloadValidation, $source, null, $exception);

            return IngestionResult::malformed();
        }

        return null;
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

    /** @param array<string,mixed> $sourceConfig
     * @param  array<string,string|list<string>|null>  $headers
     */
    private function createEvent(string $source, array $sourceConfig, string $payload, array $headers, IdempotencyKey $idempotencyKey): WebhookEvent
    {
        $eventType = $this->eventType($sourceConfig, $headers, $payload);
        $relevantHeaderNames = $this->configuredHeaderNames($sourceConfig);
        $relevantHeaders = $this->relevantHeaders($headers, $relevantHeaderNames);

        return WebhookEvent::pending(
            id: (string) Str::uuid(),
            source: $source,
            eventType: $eventType,
            idempotencyKey: $idempotencyKey,
            payload: Payload::fromRaw($payload),
            headers: WebhookHeaders::fromArray($relevantHeaders),
        );
    }

    private function handleUniqueRace(string $source, ?string $idempotencyKey, UniqueConstraintViolationException $exception): IngestionResult
    {
        $this->logFailure(IngestionStage::UniqueConstraintRace, $source, $idempotencyKey, $exception);

        if ($idempotencyKey === null) {
            return IngestionResult::temporaryFailure();
        }

        try {
            $existing = $this->events->findBySourceAndIdempotencyKey($source, $idempotencyKey);
        } catch (Throwable $lookupException) {
            $this->logFailure(IngestionStage::DuplicateLookup, $source, $idempotencyKey, $lookupException);

            return IngestionResult::temporaryFailure();
        }

        return $existing === null
            ? IngestionResult::temporaryFailure()
            : IngestionResult::duplicate($existing->id);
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

    /** @param array<string,mixed> $sourceConfig
     * @param  array<string,string|list<string>|null>  $headers
     */
    private function eventType(array $sourceConfig, array $headers, string $payload): string
    {
        $headerName = $sourceConfig['event_type_header'] ?? null;
        if (is_string($headerName) && $headerName !== '') {
            $value = $this->header($headers, $headerName);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        $payloadField = $sourceConfig['event_type_payload_field'] ?? null;
        if (is_string($payloadField) && $payloadField !== '') {
            try {
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                $value = $this->payloadValue($decoded, $payloadField);
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            } catch (JsonException) {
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

    private function payloadValue(mixed $payload, string $field): mixed
    {
        $value = $payload;
        foreach (explode('.', $field) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /** @param array<string,string|list<string>|null> $headers
     * @param  list<string>  $names
     * @return array<string,string|list<string>|null>
     */
    private function relevantHeaders(array $headers, array $names): array
    {
        $relevant = [];
        foreach ($names as $name) {
            $value = $this->header($headers, $name);
            if ($value !== null) {
                $relevant[$name] = $value;
            }
        }

        return $relevant;
    }

    /** @param array<string,string|list<string>|null> $headers */
    /** @param array<string,string|list<string>|null> $headers
     * @return string|list<string>|null
     */
    private function header(array $headers, string $name): string|array|null
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
