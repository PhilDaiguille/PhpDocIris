<?php

declare(strict_types=1);

namespace App\Synchronization\Infrastructure\Diff;

use App\Synchronization\Domain\ValueObject\FileDiff;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\DiffOnlyOutputBuilder;

/** Deterministic line diff (sebastian/diff) turned into hunks with old/new line numbers. */
final class LineDiffer
{
    public function diff(string $from, string $to, int $context = 3): FileDiff
    {
        $lines = [];
        $old = 0;
        $new = 0;
        foreach (new Differ(new DiffOnlyOutputBuilder())->diffToArray($from, $to) as [$text, $type]) {
            $text = rtrim((string) $text, "\r\n");
            $lines[] = match ($type) {
                Differ::ADDED => ['old' => null, 'new' => ++$new, 'type' => 'add', 'text' => $text],
                Differ::REMOVED => ['old' => ++$old, 'new' => null, 'type' => 'del', 'text' => $text],
                Differ::OLD => ['old' => ++$old, 'new' => ++$new, 'type' => 'context', 'text' => $text],
                default => null, // end-of-line warnings
            };
        }
        $lines = array_values(array_filter($lines));

        $changed = array_keys(array_filter($lines, static fn (array $l): bool => 'context' !== $l['type']));
        $added = \count(array_filter($lines, static fn (array $l): bool => 'add' === $l['type']));

        return new FileDiff($added, \count($changed) - $added, $this->hunks($lines, $changed, $context));
    }

    /**
     * @param list<array{old: ?int, new: ?int, type: string, text: string}> $lines
     * @param list<int>                                                     $changed
     *
     * @return list<array{header: string, lines: list<array{old: ?int, new: ?int, type: string, text: string}>}>
     */
    private function hunks(array $lines, array $changed, int $context): array
    {
        // Merge change windows [i - context, i + context] that touch each other.
        $ranges = [];
        foreach ($changed as $i) {
            [$start, $end] = [max(0, $i - $context), min(\count($lines) - 1, $i + $context)];
            if ($ranges && $start <= array_last($ranges)[1] + 1) {
                $ranges[array_key_last($ranges)][1] = max($end, array_last($ranges)[1]);
            } else {
                $ranges[] = [$start, $end];
            }
        }

        $hunks = [];
        foreach ($ranges as [$start, $end]) {
            $slice = \array_slice($lines, $start, $end - $start + 1);
            $oldLines = array_filter(array_column($slice, 'old'));
            $newLines = array_filter(array_column($slice, 'new'));
            $hunks[] = [
                'header' => \sprintf('@@ -%d,%d +%d,%d @@', [] !== $oldLines ? min($oldLines) : 0, \count($oldLines), [] !== $newLines ? min($newLines) : 0, \count($newLines)),
                'lines' => $slice,
            ];
        }

        return $hunks;
    }
}
