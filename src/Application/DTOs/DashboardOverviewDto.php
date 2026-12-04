<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

final readonly class DashboardOverviewDto
{
    /**
     * @param  list<DashboardEventDto>  $recent
     * @param  list<DashboardSourceDto>  $sources
     * @param  list<DashboardEventDto>  $dlqAlerts
     */
    public function __construct(
        public int $total,
        public int $delivered,
        public int $failed,
        public int $pending,
        public int $processing,
        public int $deadLettered,
        public float $successRate,
        public int $throughput,
        public array $recent,
        public array $sources,
        public array $dlqAlerts,
    ) {}

    /** @return array{total:int,delivered:int,failed:int,pending:int,processing:int,dead_lettered:int,success_rate:float,throughput:int,recent:list<array<string,mixed>>,sources:list<array{source:string,total:int}>,dlq_alerts:list<array<string,mixed>>} */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'delivered' => $this->delivered,
            'failed' => $this->failed,
            'pending' => $this->pending,
            'processing' => $this->processing,
            'dead_lettered' => $this->deadLettered,
            'success_rate' => $this->successRate,
            'throughput' => $this->throughput,
            'recent' => array_map(static fn (DashboardEventDto $event): array => $event->toArray(), $this->recent),
            'sources' => array_map(static fn (DashboardSourceDto $source): array => $source->toArray(), $this->sources),
            'dlq_alerts' => array_map(static fn (DashboardEventDto $event): array => $event->toArray(), $this->dlqAlerts),
        ];
    }
}
