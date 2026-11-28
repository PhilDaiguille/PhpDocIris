<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\ValueObject;

/**
 * A block of the translated file to update, delimited by markup lines found in EN-old, EN-new and the translation.
 * Lines [esStart, esEnd) of the translation must be replaced by the translation of $enNew.
 */
final readonly class UpdateRegion
{
    public function __construct(
        public int $esStart,
        public int $esEnd,
        public string $enOld,
        public string $enNew,
        public string $esOld,
    ) {
    }

    public function lineCount(): int
    {
        return max(substr_count($this->enNew, "\n"), substr_count($this->esOld, "\n")) + 1;
    }
}
