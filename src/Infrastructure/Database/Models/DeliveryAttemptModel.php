<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $attempt_number
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $completed_at
 * @property int|null $duration_ms
 * @property array<string, mixed>|null $response_metadata
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class DeliveryAttemptModel extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return (string) config('webhook-shield.table_names.attempts', 'webhook_shield_attempts');
    }

    protected $guarded = [];

    /** @var array<string,string> */
    protected $casts = [
        'attempt_number' => 'integer',
        'started_at' => 'immutable_datetime',
        'completed_at' => 'immutable_datetime',
        'duration_ms' => 'integer',
        'response_metadata' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    /** @return BelongsTo<WebhookEventModel, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(WebhookEventModel::class, 'webhook_event_id');
    }
}
