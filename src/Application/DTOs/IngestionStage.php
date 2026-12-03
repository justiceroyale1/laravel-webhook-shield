<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

enum IngestionStage: string
{
    case SourceResolution = 'source_resolution';
    case PayloadValidation = 'payload_validation';
    case VerifierResolution = 'verifier_resolution';
    case SignatureVerification = 'signature_verification';
    case ExtractorResolution = 'extractor_resolution';
    case IdempotencyExtraction = 'idempotency_extraction';
    case AtomicLock = 'atomic_lock';
    case DuplicateLookup = 'duplicate_lookup';
    case EventCreation = 'event_creation';
    case Persistence = 'persistence';
    case UniqueConstraintRace = 'unique_constraint_race';
    case QueueDispatch = 'queue_dispatch';
    case OutboxUpdate = 'outbox_update';
    case LockRelease = 'lock_release';
}
