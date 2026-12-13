<?php

declare(strict_types=1);

use WebhookShield\Presentation\Console\NativeSignalRegistrar;

test('registers the supplied signals with the supplied callback', function (): void {
    if (! function_exists('pcntl_signal')) {
        $this->markTestSkipped('The PCNTL extension is required.');
    }

    $originalTermHandler = pcntl_signal_get_handler(SIGTERM);
    $originalIntHandler = pcntl_signal_get_handler(SIGINT);

    $callback = static function (): void {};

    try {
        $registrar = new NativeSignalRegistrar;

        $registrar->register(
            signals: [SIGTERM, SIGINT],
            callback: $callback,
        );

        expect(pcntl_signal_get_handler(SIGTERM))->toBe($callback)
            ->and(pcntl_signal_get_handler(SIGINT))->toBe($callback);
    } finally {
        pcntl_signal(SIGTERM, $originalTermHandler);
        pcntl_signal(SIGINT, $originalIntHandler);
    }
});

test('throws an exception when pcntl signal handling is unavailable', function (): void {
    $registrar = new NativeSignalRegistrar(
        functionExists: static fn (string $function): bool => false,
    );

    expect(
        fn () => $registrar->register(
            signals: [SIGTERM, SIGINT],
            callback: static function (): void {},
        ),
    )->toThrow(
        RuntimeException::class,
        'The PCNTL extension is required for daemon signal handling.',
    );
});
