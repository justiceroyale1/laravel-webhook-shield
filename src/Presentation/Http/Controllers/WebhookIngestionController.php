<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use WebhookShield\Application\Actions\IngestWebhookAction;
use WebhookShield\Application\DTOs\IngestionStatus;
use WebhookShield\Domain\ValueObjects\WebhookHeader;

final readonly class WebhookIngestionController
{
    private const HEADERS_JSON = ['Content-Type' => 'application/json'];

    public function __construct(private IngestWebhookAction $ingest) {}

    public function __invoke(Request $request, string $source): JsonResponse
    {
        $result = $this->ingest->execute(
            $source,
            $request->getContent(),
            $this->extractHeaders($request),
        );

        return match ($result->status) {
            IngestionStatus::Accepted => new JsonResponse(
                ['accepted' => true, 'event_id' => $result->eventId],
                202,
                self::HEADERS_JSON,
            ),
            IngestionStatus::Duplicate => new JsonResponse(
                ['duplicate' => true],
                200,
                [
                    'Content-Type' => 'application/json',
                    WebhookHeader::DuplicateResponse->value => 'true',
                ],
            ),
            IngestionStatus::InvalidSignature => new JsonResponse(
                ['error' => 'Invalid webhook signature'],
                401,
                self::HEADERS_JSON,
            ),
            IngestionStatus::UnknownSource => new JsonResponse(
                ['error' => 'Unknown webhook source'],
                404,
                self::HEADERS_JSON,
            ),
            IngestionStatus::Malformed => new JsonResponse(
                ['error' => 'Malformed webhook request'],
                400,
                self::HEADERS_JSON,
            ),
            IngestionStatus::TemporaryFailure => new JsonResponse(
                ['error' => 'Temporary internal failure'],
                503,
                self::HEADERS_JSON,
            ),
        };
    }

    /** @return array<string, string|list<string>|null> */
    private function extractHeaders(Request $request): array
    {
        /** @var array<string, string|list<string>|null> $headers */
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            // Fast path: 99% of HTTP headers have a single non-empty string value
            if (isset($values[0]) && ! isset($values[1])) {
                $headers[$name] = $values[0] !== '' ? $values[0] : null;

                continue;
            }

            $normalized = [];
            foreach ($values as $value) {
                if (is_string($value) && $value !== '') {
                    $normalized[] = $value;
                }
            }

            $headers[$name] = match (count($normalized)) {
                0 => null,
                1 => $normalized[0],
                default => $normalized,
            };
        }

        return $headers;
    }
}
