<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use WebhookShield\Application\Actions\IngestWebhookAction;
use WebhookShield\Application\DTOs\IngestionStatus;
use WebhookShield\Domain\ValueObjects\WebhookHeader;

final class WebhookIngestionController extends Controller
{
    public function __construct(private readonly IngestWebhookAction $ingest) {}

    public function __invoke(Request $request, string $source): JsonResponse
    {
        /** @var array<string,string|list<string>|null> $headers */
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $normalized = [];
            foreach ($values as $value) {
                if (is_string($value) && $value !== '') {
                    $normalized[] = $value;
                }
            }

            if ($normalized === []) {
                $headers[$name] = null;
            } elseif (count($normalized) === 1) {
                $headers[$name] = $normalized[0];
            } else {
                $headers[$name] = $normalized;
            }
        }

        $result = $this->ingest->execute($source, $request->getContent(), $headers);

        return match ($result->status) {
            IngestionStatus::Accepted => response()->json(['accepted' => true, 'event_id' => $result->eventId], 202),
            IngestionStatus::Duplicate => response()->json(['duplicate' => true], 200)->header(WebhookHeader::DuplicateResponse->value, 'true'),
            IngestionStatus::InvalidSignature => response()->json(['error' => 'Invalid webhook signature'], 401),
            IngestionStatus::UnknownSource => response()->json(['error' => 'Unknown webhook source'], 404),
            IngestionStatus::Malformed => response()->json(['error' => 'Malformed webhook request'], 400),
            IngestionStatus::TemporaryFailure => response()->json(['error' => 'Temporary internal failure'], 503),
        };
    }
}
