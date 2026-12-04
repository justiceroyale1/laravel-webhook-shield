<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

final readonly class DashboardEventPageDto
{
    /** @param list<DashboardEventDto> $events */
    public function __construct(public array $events, public DashboardPaginationDto $pagination) {}

    /** @return array{data:list<array<string,mixed>>,meta:array{current_page:int,per_page:int,total:int,last_page:int}} */
    public function toArray(): array
    {
        return [
            'data' => array_map(
                static fn (DashboardEventDto $event): array => $event->toArray(),
                $this->events,
            ),
            'meta' => $this->pagination->toArray(),
        ];
    }
}
