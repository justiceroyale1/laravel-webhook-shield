
<?php

use WebhookShield\Infrastructure\Verifiers\Concerns\ResolvesHeader;

final class ResolvesHeaderTestHarness
{
    use ResolvesHeader;

    /**
     * @param  array<string, mixed>  $headers
     */
    public function resolve(array $headers, string $name): ?string
    {
        return $this->header($headers, $name);
    }
}

test('resolves a standard lowercase header key', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['x-signature' => 'signature-value'],
        'X-Signature',
    ))->toBe('signature-value');
});

test('resolves an exact case-sensitive header key', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['X-Signature' => 'signature-value'],
        'X-Signature',
    ))->toBe('signature-value');
});

test('resolves a header using case-insensitive lookup', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['X-SIGNATURE' => 'signature-value'],
        'X-Signature',
    ))->toBe('signature-value');
});

test('returns the first value when a header contains multiple values', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['x-signature' => ['first-value', 'second-value']],
        'X-Signature',
    ))->toBe('first-value');
});

test('returns null when a header array is empty', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['x-signature' => []],
        'X-Signature',
    ))->toBeNull();
});

test('returns null when a header value is null', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['x-signature' => null],
        'X-Signature',
    ))->toBeNull();
});

test('returns null when a header does not exist', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        [],
        'X-Signature',
    ))->toBeNull();
});

test('returns null when the resolved header value is not a string or array', function () {
    expect(new ResolvesHeaderTestHarness()->resolve(
        ['x-signature' => 123],
        'X-Signature',
    ))->toBeNull();
});
