<?php

declare(strict_types=1);

namespace WebhookShield\Domain\Events;

enum EventStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case DeadLettered = 'dead_lettered';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Processing],
            self::Processing => [self::Delivered, self::Failed, self::DeadLettered],
            self::Failed => [self::Processing, self::Pending, self::DeadLettered],
            self::Delivered, self::DeadLettered => [self::Pending],
        };
    }

    public function canTransitionTo(self $status): bool
    {
        return in_array($status, $this->allowedTransitions(), true);
    }

    /** @return list<self> */
    public static function retryableStatuses(): array
    {
        return [self::Failed];
    }

    /** @return list<self> */
    public static function pruneableStatuses(): array
    {
        return [self::Delivered, self::DeadLettered];
    }

    public function needsProcessingStart(): bool
    {
        return match ($this) {
            self::Pending, self::Failed => true,
            self::Processing, self::Delivered, self::DeadLettered => false,
        };
    }

    public function isProcessingEligible(): bool
    {
        return match ($this) {
            self::Pending, self::Processing, self::Failed => true,
            self::Delivered, self::DeadLettered => false,
        };
    }

    public function isDeadLettered(): bool
    {
        return $this === self::DeadLettered;
    }

    public function isReplayEligible(): bool
    {
        return match ($this) {
            self::DeadLettered, self::Failed, self::Delivered => true,
            self::Pending, self::Processing => false,
        };
    }

    /**
     * Status values eligible to be atomically claimed for processing.
     *
     * @return list<string>
     */
    public static function claimableValues(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->isProcessingEligible()),
        ));
    }
}
