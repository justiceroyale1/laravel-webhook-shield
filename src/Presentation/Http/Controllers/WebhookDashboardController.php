<?php

declare(strict_types=1);

namespace WebhookShield\Presentation\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use WebhookShield\Application\Actions\ReplayWebhookAction;
use WebhookShield\Application\Contracts\DashboardQueryContract;
use WebhookShield\Domain\Events\EventStatus;
use WebhookShield\Domain\ValueObjects\Payload;
use WebhookShield\Infrastructure\Database\Models\WebhookEventModel;
use WebhookShield\Presentation\Http\Requests\DashboardEventsRequest;

final class WebhookDashboardController extends Controller
{
    public function __construct(
        private readonly DashboardQueryContract $dashboard,
        private readonly ReplayWebhookAction $replay,
    ) {}

    public function overview(Request $request): InertiaResponse|JsonResponse
    {
        $props = ['metrics' => $this->dashboard->overview()->toArray()];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Dashboard', $props);
    }

    public function events(DashboardEventsRequest $request): InertiaResponse|JsonResponse
    {
        $filters = $request->validated();

        $props = ['events' => $this->dashboard->events($filters)->toArray()];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('Events', $props);
    }

    public function event(Request $request, WebhookEventModel $event): InertiaResponse|JsonResponse
    {
        $details = $this->dashboard->eventDetail((string) $event->getKey());
        if ($details === null) {
            abort(404);
        }

        $props = ['event' => $details->toArray()];

        return $request->expectsJson() ? response()->json($props) : Inertia::render('EventInspector', $props);
    }

    public function replay(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'payload' => ['nullable', 'string'],
        ]);

        $editedPayload = null;
        if (array_key_exists('payload', $validated) && $validated['payload'] !== null) {
            json_decode($validated['payload'], true, 512, JSON_THROW_ON_ERROR);
            $editedPayload = Payload::fromRaw($validated['payload']);
        }

        $event = $this->replay->replay($id, $editedPayload);

        return response()->json(['ok' => true, 'event' => $event->id]);
    }

    public function replayMany(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['required', 'string'],
        ]);

        $count = $this->replay->replayMany($validated['ids']);

        return response()->json(['ok' => true, 'replayed' => $count]);
    }

    public function purge(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'confirm' => ['required', 'accepted'],
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['required', 'string'],
        ]);

        $count = WebhookEventModel::query()
            ->whereKey($validated['ids'])
            ->where('status', EventStatus::DeadLettered->value)
            ->delete();

        return response()->json(['ok' => true, 'purged' => $count]);
    }
}
