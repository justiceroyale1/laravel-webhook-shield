<?php

declare(strict_types=1);

namespace WebhookShield\Domain\ValueObjects;

final readonly class Payload
{
    private function __construct(private string $raw) {}

    public static function fromRaw(string $raw): self
    {
        return new self($raw);
    }

    public function raw(): string
    {
        return $this->raw;
    }

    public function decoded(): mixed
    {
        return json_decode($this->raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function fromDecoded(mixed $value): self
    {
        return new self(json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }
}
