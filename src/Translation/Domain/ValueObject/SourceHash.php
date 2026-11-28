<?php

declare(strict_types=1);

namespace App\Translation\Domain\ValueObject;

/** Identifies a source text: same hash ⇒ no need to translate again. */
final readonly class SourceHash implements \Stringable
{
    private function __construct(public string $value)
    {
    }

    public static function fromText(string $text): self
    {
        return new self(hash('sha256', $text));
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
