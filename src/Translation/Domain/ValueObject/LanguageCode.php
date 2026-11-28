<?php

declare(strict_types=1);

namespace App\Translation\Domain\ValueObject;

final readonly class LanguageCode implements \Stringable
{
    public string $value;

    public function __construct(string $value)
    {
        $value = strtolower(trim($value));
        // BCP 47 subset: "es", "pt_br", "pt-br", "zh"
        if (!preg_match('/^[a-z]{2,3}([_-][a-z]{2,4})?$/', $value)) {
            throw new \InvalidArgumentException(\sprintf('Invalid language code "%s".', $value));
        }
        $this->value = $value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
