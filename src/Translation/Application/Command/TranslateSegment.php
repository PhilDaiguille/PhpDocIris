<?php

declare(strict_types=1);

namespace App\Translation\Application\Command;

/** Async message: translate one extracted segment of a file for a project. */
final readonly class TranslateSegment
{
    public function __construct(
        public int $projectId,
        public string $filePath,
        public string $text,
        public ?string $format = null,
    ) {
    }
}
