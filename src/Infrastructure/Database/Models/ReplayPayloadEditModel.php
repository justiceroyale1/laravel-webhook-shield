<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ReplayPayloadEditModel extends Model
{
    use HasUuids;

    public function getTable(): string
    {
        return (string) config('webhook-shield.table_names.events', 'webhook_shield_events').'_payload_edits';
    }

    protected $guarded = [];

    /** @var array<string,string> */
    protected $casts = [
        'original_payload' => 'array',
        'edited_payload' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
