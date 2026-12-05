<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
