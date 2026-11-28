<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\ValueObject;

use App\Synchronization\Domain\Entity\FileRevisionStatus;

final readonly class RevisionCheck
{
    public function __construct(
        public FileRevisionStatus $status,
        public ?string $enRevision = null,     // EN commit the translation is based on (from its header)
        public ?string $enHeadRevision = null, // last EN commit touching the file
        public ?string $maintainer = null,
        public int $linesAdded = 0,
        public int $linesRemoved = 0,
    ) {
    }
}
