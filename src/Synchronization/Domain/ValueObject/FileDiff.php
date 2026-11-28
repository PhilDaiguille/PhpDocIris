<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\ValueObject;

/**
 * Line diff of the EN file between two revisions, grouped in hunks (like `git diff -U3`).
 *
 * @phpstan-type Line array{old: ?int, new: ?int, type: 'context'|'add'|'del', text: string}
 * @phpstan-type Hunk array{header: string, lines: list<Line>}
 */
final readonly class FileDiff
{
    /** @param list<Hunk> $hunks */
    public function __construct(
        public int $added,
        public int $removed,
        public array $hunks,
    ) {
    }
}
