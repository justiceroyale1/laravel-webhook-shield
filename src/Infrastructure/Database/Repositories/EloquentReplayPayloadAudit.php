<?php

declare(strict_types=1);

namespace WebhookShield\Infrastructure\Database\Repositories;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WebhookShield\Application\Contracts\ReplayPayloadAuditContract;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Infrastructure\Database\Models\DeliveryAttemptModel;
use WebhookShield\Infrastructure\Database\Models\ReplayPayloadEditModel;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;

final readonly class EloquentReplayPayloadAudit implements ReplayPayloadAuditContract
{
    public function record(string $webhookEventId, Payload $originalPayload, Payload $editedPayload, ?string $editedBy): void
    {
        DB::transaction(function () use ($webhookEventId, $originalPayload, $editedPayload, $editedBy): void {
            $eventModel = WebhookEventModel::query()->findOrFail($webhookEventId);
            $eventModel->forceFill(['original_payload' => $originalPayload->raw()])->save();

            /** @var DeliveryAttemptModel|null $deliveryAttempt */
            $deliveryAttempt = DeliveryAttemptModel::query()
                ->where('webhook_event_id', $webhookEventId)
                ->orderByDesc('attempt_number')
                ->first();

            ReplayPayloadEditModel::query()->create([
                'id' => (string) Str::uuid(),
                'webhook_event_id' => $webhookEventId,
                'delivery_attempt_id' => $deliveryAttempt?->getAttribute('id'),
                'original_payload' => $originalPayload->raw(),
                'edited_payload' => $editedPayload->raw(),
                'edited_by' => $editedBy,
            ]);
        });
    }
}
