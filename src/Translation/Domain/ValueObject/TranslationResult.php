<?php

declare(strict_types=1);

namespace App\Translation\Domain\ValueObject;

final readonly class TranslationResult
{
    public function __construct(
        public string $text,
        public string $engine,
        public string $model,
    ) {
    }
}
