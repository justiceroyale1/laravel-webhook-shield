<?php

declare(strict_types=1);

namespace WebhookShield\Application\Contracts;

use WebhookShield\Application\DTOs\DashboardEventDetailDto;
use WebhookShield\Application\DTOs\DashboardEventPageDto;
use WebhookShield\Application\DTOs\DashboardOverviewDto;

interface DashboardQueryContract
{
    public function overview(): DashboardOverviewDto;

    /** @param array<string,string> $filters */
    public function events(array $filters = []): DashboardEventPageDto;

    public function eventDetail(string $id): ?DashboardEventDetailDto;
}
