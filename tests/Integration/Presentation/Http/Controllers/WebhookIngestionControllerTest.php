<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\HeaderBag;
use WebhookShield\Application\Actions\IngestWebhookAction;
use WebhookShield\Application\Contracts\DurableWebhookDispatcherContract;
use WebhookShield\Application\Contracts\IdempotencyKeyExtractorContract;
use WebhookShield\Application\Contracts\IngestBufferContract;
use WebhookShield\Application\Contracts\SignatureVerifierContract;
use WebhookShield\Application\Contracts\WebhookRepositoryContract;
use WebhookShield\Application\DTOs\BufferIngestionResult;
use WebhookShield\Application\DTOs\DecodedWebhookPayload;
use WebhookShield\Application\DTOs\WebhookEnvelope;
use WebhookShield\Domain\Entities\WebhookEvent;
use WebhookShield\Domain\ValueObjects\IdempotencyKey;
use WebhookShield\Domain\ValueObjects\WebhookHeader;
use WebhookShield\Domain\ValueObjects\WebhookHeaders;
use WebhookShield\Presentation\Http\Controllers\WebhookIngestionController;

final class IngestionControllerTestVerifier implements SignatureVerifierContract
{
    /** @var array<string, string|list<string>|null> */
    public array $receivedHeaders = [];

    public bool $valid = true;

    public function verify(string $payload, array $headers, string $secret): bool
    {
        $this->receivedHeaders = $headers;

        return $this->valid;
    }
}

final class IngestionControllerTestExtractor implements IdempotencyKeyExtractorContract
{
    public ?IdempotencyKey $result = null;

    public function extract(
        string $source,
        WebhookHeaders $headers,
        DecodedWebhookPayload $payload,
    ): ?IdempotencyKey {
        return $this->result;
    }
}

final class IngestionControllerTestRepository implements WebhookRepositoryContract
{
    public bool $insertResult = true;

    public function find(string $id): ?WebhookEvent
    {
        return null;
    }

    public function save(WebhookEvent $event): void {}

    public function delete(string $id): void {}

    public function insertIfNotExists(WebhookEvent $event): bool
    {
        return $this->insertResult;
    }

    public function insertManyIfNotExists(array $events): int
    {
        return 0;
    }

    public function findBySourceAndIdempotencyKey(
        string $source,
        string $idempotencyKey,
    ): ?WebhookEvent {
        return null;
    }

    public function markDispatched(array $eventIds): void {}

    public function claimForProcessing(string $eventId): ?WebhookEvent
    {
        return null;
    }
}

final class IngestionControllerTestDispatcher implements DurableWebhookDispatcherContract
{
    public function dispatch(string $eventId, string $source): void {}
}

final class IngestionControllerTestBuffer implements IngestBufferContract
{
    public function push(
        WebhookEnvelope $envelope,
        ?int $ttlSeconds = null,
    ): BufferIngestionResult {
        return BufferIngestionResult::accepted(
            $envelope->eventId,
            'test-stream-id',
        );
    }

    public static function streamKeyFor(string $source): string
    {
        return 'test-stream:'.$source;
    }

    public static function drainLockKeyFor(string $source): string
    {
        return 'test-lock:'.$source;
    }
}

/**
 * Allows tests to supply raw header values, including values that a normal
 * HTTP request would not ordinarily produce.
 */
final class IngestionControllerTestHeaderBag extends HeaderBag
{
    /**
     * @param  array<string, array<int, mixed>>  $values
     */
    public function __construct(private readonly array $values)
    {
        parent::__construct();
    }

    /**
     * @return array<string, array<int, mixed>>|array<int, mixed>
     */
    public function all(?string $key = null): array
    {
        if ($key !== null) {
            return $this->values[strtolower($key)] ?? [];
        }

        return $this->values;
    }
}

/**
 * @return array{
 *     controller: WebhookIngestionController,
 *     verifier: IngestionControllerTestVerifier,
 *     extractor: IngestionControllerTestExtractor,
 *     repository: IngestionControllerTestRepository
 * }
 */
function makeIngestionControllerTestSubject(
    bool $signatureValid = true,
    bool $insertResult = true,
    ?IdempotencyKey $idempotencyKey = null,
    string $verifierClass = IngestionControllerTestVerifier::class,
): array {
    Event::fake();

    config()->set('webhook-shield.sources', [
        'stripe' => [
            'enabled' => true,
            'secret' => 'test-secret',
            'verifier' => $verifierClass,
            'idempotency_extractor' => IngestionControllerTestExtractor::class,
            'headers' => [
                'x-event-id',
                'x-event-type',
            ],
        ],
    ]);

    config()->set('webhook-shield.strict_json_validation', true);

    $verifier = new IngestionControllerTestVerifier;
    $verifier->valid = $signatureValid;

    $extractor = new IngestionControllerTestExtractor;
    $extractor->result = $idempotencyKey
        ?? IdempotencyKey::fromString('evt_controller_test');

    $repository = new IngestionControllerTestRepository;
    $repository->insertResult = $insertResult;

    app()->instance(IngestionControllerTestVerifier::class, $verifier);
    app()->instance(IngestionControllerTestExtractor::class, $extractor);

    $action = new IngestWebhookAction(
        $repository,
        $extractor,
        new IngestionControllerTestDispatcher,
        new IngestionControllerTestBuffer,
        false,
        true,
    );

    return [
        'controller' => new WebhookIngestionController($action),
        'verifier' => $verifier,
        'extractor' => $extractor,
        'repository' => $repository,
    ];
}

/**
 * @param  array<string, array<int, mixed>>  $headers
 */
function invokeIngestionControllerTest(
    WebhookIngestionController $controller,
    array $headers = [],
    string $payload = '{"id":"evt_controller_test","type":"invoice.paid"}',
): JsonResponse {
    $request = Request::create(
        '/webhook-shield/ingest/stripe',
        'POST',
        [],
        [],
        [],
        [],
        $payload,
    );

    $request->headers = new IngestionControllerTestHeaderBag($headers);

    return $controller($request, 'stripe');
}

test('returns accepted response for successfully ingested webhook', function (): void {
    $subject = makeIngestionControllerTestSubject();

    $response = invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => ['evt_123'],
            'x-event-type' => ['invoice.paid'],
        ],
    );

    expect($response->getStatusCode())->toBe(202)
        ->and($response->getData(true))->toHaveKey('accepted', true)
        ->and($response->getData(true))->toHaveKey('event_id')
        ->and($response->headers->get('Content-Type'))->toContain('application/json');
});

test('returns duplicate response when webhook already exists', function (): void {
    $subject = makeIngestionControllerTestSubject(
        insertResult: false,
    );

    $response = invokeIngestionControllerTest(
        $subject['controller'],
    );

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe([
            'duplicate' => true,
        ])
        ->and($response->headers->get(
            WebhookHeader::DuplicateResponse->value,
        ))->toBe('true');
});

test('returns unauthorized response for invalid webhook signature', function (): void {
    $subject = makeIngestionControllerTestSubject(
        signatureValid: false,
    );

    $response = invokeIngestionControllerTest(
        $subject['controller'],
    );

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getData(true))->toBe([
            'error' => 'Invalid webhook signature',
        ]);
});

test('returns not found response for unknown webhook source', function (): void {
    $subject = makeIngestionControllerTestSubject();

    $response = $subject['controller'](
        Request::create('/webhook-shield/ingest/unknown', 'POST', [], [], [], [], '{"id":"evt_123"}'),
        'unknown',
    );

    expect($response->getStatusCode())->toBe(404)
        ->and($response->getData(true))->toBe([
            'error' => 'Unknown webhook source',
        ]);
});

test('returns bad request response for malformed webhook payload', function (): void {
    $subject = makeIngestionControllerTestSubject();

    $response = invokeIngestionControllerTest(
        $subject['controller'],
        payload: '',
    );

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getData(true))->toBe([
            'error' => 'Malformed webhook request',
        ]);
});

test('returns service unavailable when signature verifier cannot be resolved', function (): void {
    $subject = makeIngestionControllerTestSubject(
        verifierClass: stdClass::class,
    );

    $response = invokeIngestionControllerTest(
        $subject['controller'],
    );

    expect($response->getStatusCode())->toBe(503)
        ->and($response->getData(true))->toBe([
            'error' => 'Temporary internal failure',
        ]);
});

test('extracts a single non-empty header value using the fast path', function (): void {
    $subject = makeIngestionControllerTestSubject();

    invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => ['evt_123'],
        ],
    );

    expect($subject['verifier']->receivedHeaders)
        ->toHaveKey('x-event-id', 'evt_123');
});

test('converts a single empty header value to null', function (): void {
    $subject = makeIngestionControllerTestSubject();

    invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => [''],
        ],
    );

    expect($subject['verifier']->receivedHeaders)
        ->toHaveKey('x-event-id', null);
});

test('converts multiple header values to a list', function (): void {
    $subject = makeIngestionControllerTestSubject();

    invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => ['evt_123', 'evt_456'],
        ],
    );

    expect($subject['verifier']->receivedHeaders)
        ->toHaveKey('x-event-id', ['evt_123', 'evt_456']);
});

test('converts multiple header values with one valid value to a string', function (): void {
    $subject = makeIngestionControllerTestSubject();

    invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => ['', 'evt_123'],
        ],
    );

    expect($subject['verifier']->receivedHeaders)
        ->toHaveKey('x-event-id', 'evt_123');
});

test('converts multiple empty header values to null', function (): void {
    $subject = makeIngestionControllerTestSubject();

    invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => ['', ''],
        ],
    );

    expect($subject['verifier']->receivedHeaders)
        ->toHaveKey('x-event-id', null);
});

test('ignores non-string values when normalizing multiple header values', function (): void {
    $subject = makeIngestionControllerTestSubject();

    invokeIngestionControllerTest(
        $subject['controller'],
        [
            'x-event-id' => ['', 123, 'evt_123'],
        ],
    );

    expect($subject['verifier']->receivedHeaders)
        ->toHaveKey('x-event-id', 'evt_123');
});
