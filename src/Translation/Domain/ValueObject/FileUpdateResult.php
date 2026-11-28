<?php

declare(strict_types=1);

namespace App\Translation\Domain\ValueObject;

final readonly class FileUpdateResult
{
    /** @param list<string> $errors validation problems left for the human reviewer */
    public function __construct(
        public string $content,
        public int $regions,
        public int $appliedRegions,
        public array $errors,
        public string $engine,
        public string $model,
    ) {
    }
}
