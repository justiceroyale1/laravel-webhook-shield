<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property array<string, mixed>|null $headers
 * @property int $attempts
 * @property string $status
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $dispatched_at
 * @property CarbonImmutable|null $processed_at
 * @property CarbonImmutable|null $next_retry_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class WebhookEventModel extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return (string) config('webhook-shield.table_names.events', 'webhook_shield_events');
    }

    protected $guarded = [];

    /** @var array<string,string> */
    protected $casts = [
        'headers' => 'array',
        'attempts' => 'integer',
        'received_at' => 'immutable_datetime',
        'dispatched_at' => 'immutable_datetime',
        'processed_at' => 'immutable_datetime',
        'next_retry_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    /** @return HasMany<DeliveryAttemptModel, $this> */
    public function deliveryAttempts(): HasMany
    {
        return $this->hasMany(DeliveryAttemptModel::class, 'webhook_event_id');
    }
}
