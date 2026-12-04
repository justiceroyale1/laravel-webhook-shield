<?php

declare(strict_types=1);

namespace WebhookShield\Application\DTOs;

final readonly class DashboardSourceDto
{
    public function __construct(public string $source, public int $total) {}

    /** @return array{source:string,total:int} */
    public function toArray(): array
    {
        return ['source' => $this->source, 'total' => $this->total];
    }
}
