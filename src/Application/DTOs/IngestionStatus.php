<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

enum IngestionStatus: string
{
    case Accepted = 'accepted';
    case Duplicate = 'duplicate';
    case InvalidSignature = 'invalid_signature';
    case UnknownSource = 'unknown_source';
    case Malformed = 'malformed';
    case TemporaryFailure = 'temporary_failure';
}
