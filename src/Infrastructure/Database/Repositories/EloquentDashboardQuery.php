<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use JsonException;
use WebhookShield\Application\Contracts\DashboardQueryContract;
use WebhookShield\Application\DTOs\DashboardAttemptDto;
use WebhookShield\Application\DTOs\DashboardEventDetailDto;
use WebhookShield\Application\DTOs\DashboardEventDto;
use WebhookShield\Application\DTOs\DashboardEventPageDto;
use WebhookShield\Application\DTOs\DashboardOverviewDto;
use WebhookShield\Application\DTOs\DashboardPaginationDto;
use WebhookShield\Application\DTOs\DashboardSourceDto;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final readonly class EloquentDashboardQuery implements DashboardQueryContract
{
    public function overview(): DashboardOverviewDto
    {
        $events = WebhookEventModel::query();
        $total = (clone $events)->count();
        $delivered = (clone $events)->where('status', EventStatus::Delivered->value)->count();
        $failed = (clone $events)->where('status', EventStatus::Failed->value)->count();
        $pending = (clone $events)->where('status', EventStatus::Pending->value)->count();
        $processing = (clone $events)->where('status', EventStatus::Processing->value)->count();
        $deadLettered = (clone $events)->where('status', EventStatus::DeadLettered->value)->count();
        $throughput = (clone $events)->whereNotNull('processed_at')->where('processed_at', '>=', now()->subHour())->count();

        /** @var Collection<int,WebhookEventModel> $recent */
        $recent = (clone $events)->orderByDesc('created_at')->limit(8)->get();
        /** @var \Illuminate\Support\Collection<int, object{source:string,total:int}> $sources */
        $sources = (clone $events)
            ->select('source', DB::raw('count(*) as total'))
            ->groupBy('source')
            ->get()
            ->toBase();
        /** @var Collection<int,WebhookEventModel> $alerts */
        $alerts = (clone $events)->where('status', EventStatus::DeadLettered->value)->orderByDesc('updated_at')->limit(5)->get();

        /** @var list<DashboardEventDto> $recentEvents */
        $recentEvents = [];
        foreach ($recent as $model) {
            $recentEvents[] = $this->eventSummary($model);
        }

        /** @var list<DashboardSourceDto> $sourceDtos */
        $sourceDtos = [];
        foreach ($sources as $row) {
            $sourceDtos[] = new DashboardSourceDto((string) $row->source, (int) $row->total);
        }

        /** @var list<DashboardEventDto> $dlqEvents */
        $dlqEvents = [];
        foreach ($alerts as $model) {
            $dlqEvents[] = $this->eventSummary($model);
        }

        return new DashboardOverviewDto(
            total: $total,
            delivered: $delivered,
            failed: $failed,
            pending: $pending,
            processing: $processing,
            deadLettered: $deadLettered,
            successRate: $total === 0 ? 0.0 : round(($delivered / $total) * 100, 2),
            throughput: $throughput,
            recent: $recentEvents,
            sources: $sourceDtos,
            dlqAlerts: $dlqEvents,
        );
    }

    public function events(array $filters = []): DashboardEventPageDto
    {
        $query = $this->filteredQuery($filters);
        $sort = $filters['sort'] ?? 'created_at';
        $allowedSorts = ['created_at', 'received_at', 'processed_at', 'source', 'status', 'event_type'];
        $sort = in_array($sort, $allowedSorts, true) ? $sort : 'created_at';
        $direction = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 25)));

        $page = $query->orderBy($sort, $direction)->paginate($perPage, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        /** @var list<DashboardEventDto> $eventDtos */
        $eventDtos = [];
        foreach ($page->items() as $model) {
            $eventDtos[] = $this->eventSummary($model);
        }

        return new DashboardEventPageDto(
            events: $eventDtos,
            pagination: new DashboardPaginationDto(
                currentPage: $page->currentPage(),
                perPage: $page->perPage(),
                total: $page->total(),
                lastPage: max(1, $page->lastPage()),
            ),
        );
    }

    public function eventDetail(string $id): ?DashboardEventDetailDto
    {
        $model = WebhookEventModel::query()->find($id);
        if ($model === null) {
            return null;
        }

        /** @var Collection<int,DeliveryAttemptModel> $attempts */
        $attempts = DeliveryAttemptModel::query()
            ->where('webhook_event_id', $id)
            ->orderBy('attempt_number')
            ->get();

        $payload = $this->redactJson((string) $model->getAttribute('payload'));
        $originalPayload = $model->getAttribute('original_payload');

        /** @var list<DashboardAttemptDto> $attemptDtos */
        $attemptDtos = [];
        foreach ($attempts as $attempt) {
            $attemptDtos[] = new DashboardAttemptDto(
                id: (string) $attempt->getAttribute('id'),
                attemptNumber: (int) $attempt->getAttribute('attempt_number'),
                status: EventStatus::from((string) $attempt->getAttribute('status')),
                startedAt: $this->isoDate($attempt->getAttribute('started_at')),
                completedAt: $this->isoDate($attempt->getAttribute('completed_at')),
                durationMs: $attempt->getAttribute('duration_ms') === null ? null : (int) $attempt->getAttribute('duration_ms'),
                exceptionClass: $attempt->getAttribute('exception_class') === null ? null : (string) $attempt->getAttribute('exception_class'),
                errorMessage: $attempt->getAttribute('error_message') === null ? null : (string) $attempt->getAttribute('error_message'),
                responseMetadata: $attempt->getAttribute('response_metadata') === null ? null : (array) $attempt->getAttribute('response_metadata'),
            );
        }

        return new DashboardEventDetailDto(
            event: $this->eventSummary($model),
            payload: $payload,
            originalPayload: $originalPayload === null ? $payload : $this->redactJson((string) $originalPayload),
            headers: $this->redactHeaders((array) $model->getAttribute('headers')),
            attempts: $attemptDtos,
        );
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<WebhookEventModel>
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = WebhookEventModel::query();

        if (($source = trim($filters['source'] ?? '')) !== '') {
            $query->where('source', $source);
        }
        if (($status = trim($filters['status'] ?? '')) !== '') {
            $query->where('status', $status);
        }
        if (($eventType = trim($filters['event_type'] ?? '')) !== '') {
            $query->where('event_type', 'like', '%'.$eventType.'%');
        }
        if (($search = trim($filters['search'] ?? '')) !== '') {
            $query->where(function (Builder $searchQuery) use ($search): void {
                $searchQuery->where('idempotency_key', 'like', '%'.$search.'%')
                    ->orWhere('event_type', 'like', '%'.$search.'%')
                    ->orWhere('source', 'like', '%'.$search.'%');
            });
        }
        if (($from = trim($filters['from'] ?? '')) !== '') {
            $query->where('created_at', '>=', $from);
        }
        if (($to = trim($filters['to'] ?? '')) !== '') {
            $query->where('created_at', '<=', $to);
        }

        return $query;
    }

    private function eventSummary(WebhookEventModel $model): DashboardEventDto
    {
        return new DashboardEventDto(
            id: (string) $model->getAttribute('id'),
            source: (string) $model->getAttribute('source'),
            eventType: (string) $model->getAttribute('event_type'),
            status: EventStatus::from((string) $model->getAttribute('status')),
            attempts: (int) $model->getAttribute('attempts'),
            lastError: $model->getAttribute('last_error') === null ? null : (string) $model->getAttribute('last_error'),
            receivedAt: $this->isoDate($model->getAttribute('received_at')),
            processedAt: $this->isoDate($model->getAttribute('processed_at')),
            nextRetryAt: $this->isoDate($model->getAttribute('next_retry_at')),
            createdAt: $this->isoDate($model->getAttribute('created_at')),
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, mixed>
     */
    private function redactHeaders(array $headers): array
    {
        /** @var array<string, mixed> $redacted */
        $redacted = [];
        foreach ($headers as $name => $value) {
            $key = strtolower((string) $name);
            $sensitive = str_contains($key, 'authorization') || str_contains($key, 'secret') || str_contains($key, 'signature') || str_contains($key, 'token') || str_contains($key, 'cookie');
            $redacted[(string) $name] = $sensitive ? '[REDACTED]' : $value;
        }

        return $redacted;
    }

    private function redactJson(string $raw): mixed
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return '[INVALID JSON]';
        }

        return $this->redactValue($decoded);
    }

    private function isoDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return $value === null ? null : (string) $value;
    }

    private function redactValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];
        foreach ($value as $key => $child) {
            $keyText = strtolower((string) $key);
            $sensitive = str_contains($keyText, 'secret') || str_contains($keyText, 'token') || str_contains($keyText, 'password') || str_contains($keyText, 'authorization') || str_contains($keyText, 'cookie');
            $redacted[$key] = $sensitive ? '[REDACTED]' : $this->redactValue($child);
        }

        return $redacted;
    }
}
