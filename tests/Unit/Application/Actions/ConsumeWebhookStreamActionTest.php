<?php

use WebhookShield\Application\Actions\ConsumeWebhookStreamAction;
use WebhookShield\Application\Contracts\WebhookStreamDrainerContract;
use WebhookShield\Tests\Support\FakeWebhookStreamDrainer;

test('once mode drains every source and returns the total number of webhooks', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $drainer->results = [4, 6];

    $action = new ConsumeWebhookStreamAction($drainer);

    $total = $action->execute(
        sources: ['stripe', 'github'],
        batchSize: 25,
        blockMs: 5000,
        once: true,
    );

    expect($total)->toBe(10)
        ->and($drainer->calls)->toBe([
            [
                'source' => 'stripe',
                'batchSize' => 25,
                'maxBatches' => 50,
                'blockMs' => 0,
            ],
            [
                'source' => 'github',
                'batchSize' => 25,
                'maxBatches' => 50,
                'blockMs' => 0,
            ],
        ]);
});

test('once mode returns zero when no webhooks are drained', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $action = new ConsumeWebhookStreamAction($drainer);

    $total = $action->execute(
        sources: ['stripe', 'github'],
        once: true,
    );

    expect($total)->toBe(0)
        ->and($drainer->calls)->toHaveCount(2);
});

test('daemon mode blocks when consuming a single source', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $shouldQuit = false;

    $drainer->afterDrain = function () use (&$shouldQuit): void {
        $shouldQuit = true;
    };

    $action = new ConsumeWebhookStreamAction($drainer);

    $result = $action->execute(
        sources: ['stripe'],
        batchSize: 25,
        blockMs: 1500,
        shouldQuit: function () use (&$shouldQuit): bool {
            return $shouldQuit;
        },
        sleep: static function (int $microseconds): void {},
    );

    expect($result)->toBe(0)
        ->and($drainer->calls)->toBe([
            [
                'source' => 'stripe',
                'batchSize' => 25,
                'maxBatches' => 10,
                'blockMs' => 1500,
            ],
        ]);
});

test('daemon mode uses non-blocking reads when consuming multiple sources', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $shouldQuit = false;

    $drainer->afterDrain = function (
        string $source,
        int $call,
    ) use (&$shouldQuit): void {
        if ($call === 2) {
            $shouldQuit = true;
        }
    };

    $action = new ConsumeWebhookStreamAction($drainer);

    $action->execute(
        sources: ['stripe', 'github'],
        batchSize: 25,
        blockMs: 1500,
        shouldQuit: function () use (&$shouldQuit): bool {
            return $shouldQuit;
        },
        sleep: static function (int $microseconds): void {},
    );

    expect($drainer->calls)->toBe([
        [
            'source' => 'stripe',
            'batchSize' => 25,
            'maxBatches' => 10,
            'blockMs' => 0,
        ],
        [
            'source' => 'github',
            'batchSize' => 25,
            'maxBatches' => 10,
            'blockMs' => 0,
        ],
    ]);
});

test('daemon mode continues polling without idle sleep when messages are drained', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $drainer->results = [1, 0];

    $shouldQuit = false;
    $sleepCalls = [];

    $drainer->afterDrain = function (
        string $source,
        int $call,
    ) use (&$shouldQuit): void {
        if ($call === 2) {
            $shouldQuit = true;
        }
    };

    $action = new ConsumeWebhookStreamAction($drainer);

    $result = $action->execute(
        sources: ['stripe', 'github'],
        batchSize: 100,
        blockMs: 2000,
        shouldQuit: function () use (&$shouldQuit): bool {
            return $shouldQuit;
        },
        sleep: function (int $microseconds) use (&$sleepCalls): void {
            $sleepCalls[] = $microseconds;
        },
    );

    expect($result)->toBe(0)
        ->and($drainer->calls)->toHaveCount(2)
        ->and(array_column($drainer->calls, 'source'))
        ->toBe(['stripe', 'github'])
        ->and($sleepCalls)->toBeEmpty();
});

test('daemon mode sleeps between idle polling cycles', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $drainer->results = [0, 0];

    $shouldQuit = false;
    $sleepCalls = [];

    $action = new ConsumeWebhookStreamAction($drainer);

    $result = $action->execute(
        sources: ['stripe', 'github'],
        batchSize: 100,
        blockMs: 0,
        shouldQuit: function () use (&$shouldQuit): bool {
            return $shouldQuit;
        },
        sleep: function (int $microseconds) use (
            &$shouldQuit,
            &$sleepCalls,
        ): void {
            $sleepCalls[] = $microseconds;
            $shouldQuit = true;
        },
    );

    expect($result)->toBe(0)
        ->and($drainer->calls)->toHaveCount(2)
        ->and(array_column($drainer->calls, 'source'))
        ->toBe(['stripe', 'github'])
        ->and($sleepCalls)->toBe([250_000]);
});

test('daemon mode stops processing remaining sources when shutdown is requested', function () {
    $drainer = new FakeWebhookStreamDrainer;

    $shouldQuit = false;

    $drainer->afterDrain = function () use (&$shouldQuit): void {
        $shouldQuit = true;
    };

    $action = new ConsumeWebhookStreamAction($drainer);

    $result = $action->execute(
        sources: ['stripe', 'github', 'twilio'],
        shouldQuit: function () use (&$shouldQuit): bool {
            return $shouldQuit;
        },
        sleep: static function (int $microseconds): void {},
    );

    expect($result)->toBe(0)
        ->and($drainer->calls)->toHaveCount(1)
        ->and(array_column($drainer->calls, 'source'))
        ->toBe(['stripe']);
});

test('executes the default sleep callback when no events are drained', function (): void {
    $drainer = new class implements WebhookStreamDrainerContract
    {
        public int $calls = 0;

        public function drain(
            string $source,
            int $batchSize = 100,
            int $maxBatches = 10,
            int $blockMs = 0,
        ): int {
            $this->calls++;

            return 0;
        }
    };

    $action = new ConsumeWebhookStreamAction($drainer);

    $shouldQuitCalls = 0;

    $result = $action->execute(
        sources: ['stripe'],
        blockMs: 0,
        shouldQuit: static function () use (&$shouldQuitCalls): bool {
            return ++$shouldQuitCalls >= 4;
        },
    );

    expect($result)->toBe(0)
        ->and($drainer->calls)->toBe(1)
        ->and($shouldQuitCalls)->toBe(4);
});

test('uses the default shouldQuit callback when no shouldQuit is provided', function (): void {
    $drainer = new class implements WebhookStreamDrainerContract
    {
        public int $calls = 0;

        public function drain(
            string $source,
            int $batchSize = 100,
            int $maxBatches = 10,
            int $blockMs = 0,
        ): int {
            $this->calls++;

            if ($this->calls === 2) {
                throw new RuntimeException('Stop continuous consumption.');
            }

            return 1;
        }
    };

    $action = new ConsumeWebhookStreamAction($drainer);

    expect(fn () => $action->execute(
        sources: ['stripe'],
        blockMs: 0,
    ))->toThrow(
        RuntimeException::class,
        'Stop continuous consumption.',
    );

    expect($drainer->calls)->toBe(2);
});
