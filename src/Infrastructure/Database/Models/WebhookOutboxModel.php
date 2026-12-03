<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WebhookOutboxModel extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return (string) config('webhook-shield.table_names.outbox', 'webhook_shield_outbox');
    }

    protected $guarded = [];

    /** @var array<string,string> */
    protected $casts = [
        'available_at' => 'datetime',
        'dispatched_at' => 'datetime',
    ];
}
