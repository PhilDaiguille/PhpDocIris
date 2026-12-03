<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Service;

use App\Synchronization\Domain\ValueObject\UpdateRegion;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\DiffOnlyOutputBuilder;

/**
 * Finds which blocks of a translated php/doc file must change, given an EN change.
 *
 * Translations don't keep EN line breaks, but they keep the markup: lines made only of tags
 * (<simpara>, </para>, <example>…) are "anchors". Anchors are matched (LCS) between EN-old,
 * EN-new and the translation; every EN change is widened to the nearest anchors present in all
 * three files, which gives the same block (paragraph, row, note…) in each of them.
 */
final class UpdateRegionFinder
{
    /** @return list<UpdateRegion> */
    public function find(string $enOld, string $enNew, string $es): array
    {
        [$old, $new, $tr] = [explode("\n", $enOld), explode("\n", $enNew), explode("\n", $es)];

        $toTranslation = $this->matchAnchors($old, $tr);
        // EN-old → EN-new: the full line diff, not anchors only. Two changelog rows have the same anchors
        // (<row><entry>8.0.0</entry>…): matched on markup alone, a new row got paired with an old one.
        $toNew = $this->unchangedLines($old, $new);
        // usable anchors: present in the three files
        $anchors = array_values(array_filter(array_keys($toTranslation), static fn (int $i): bool => isset($toNew[$i])));

        $regions = [];
        foreach ($this->changedBlocks($old, $new) as [$start, $end]) {
            $before = -1;
            $after = \count($old);
            foreach ($anchors as $a) {
                if ($a < $start) {
                    $before = $a;
                } elseif ($a >= $end) {
                    $after = $a;
                    break;
                }
            }
            // merge with the previous region when they overlap or share anchors
            if ($regions && $before < array_last($regions)[1]) {
                $regions[array_key_last($regions)][1] = max($after, array_last($regions)[1]);
            } else {
                $regions[] = [$before, $after];
            }
        }

        $map = static fn (array $to, int $i, int $count): int => -1 === $i ? -1 : ($to[$i] ?? $count);
        $slice = static fn (array $lines, int $from, int $to): string => implode("\n", \array_slice($lines, $from + 1, max(0, $to - $from - 1)));

        return array_map(static function (array $r) use ($old, $new, $tr, $toTranslation, $toNew, $map, $slice): UpdateRegion {
            [$a, $b] = $r;
            $esA = $map($toTranslation, $a, \count($tr));
            $esB = $b === \count($old) ? \count($tr) : $toTranslation[$b];
            $newA = $map($toNew, $a, \count($new));
            $newB = $b === \count($old) ? \count($new) : $toNew[$b];

            return new UpdateRegion($esA + 1, $esB, $slice($old, $a, $b), $slice($new, $newA, $newB), $slice($tr, $esA, $esB));
        }, $regions);
    }

    /** Lines with markup only, e.g. "  <simpara>" or "</para>" (no translatable text). */
    public static function isAnchor(string $line): bool
    {
        $line = trim($line);

        return '' !== $line && '' === trim((string) preg_replace('/<[^<>]*>|&[\w.:-]+;/', '', $line));
    }

    /**
     * LCS on anchor lines.
     *
     * @param list<string> $from
     * @param list<string> $to
     *
     * @return array<int, int> line index in $from => line index in $to
     */
    private function matchAnchors(array $from, array $to): array
    {
        $anchors = static function (array $lines): array {
            $result = [];
            foreach ($lines as $i => $line) {
                if (self::isAnchor($line)) {
                    $result[$i] = (string) preg_replace('/\s+/', ' ', trim($line));
                } elseif (preg_match('/^\s*<!ENTITY\s+(%\s*)?([\w.:-]+)/', $line, $m)) {
                    // .ent files: the only markup-only lines are repeated <entry> lines, the unique entity names align far better
                    $result[$i] = '<!ENTITY '.$m[2];
                }
            }

            return $result;
        };
        [$a, $b] = [$anchors($from), $anchors($to)];
        [$aIdx, $bIdx] = [array_keys($a), array_keys($b)];

        $map = [];
        $i = 0;
        $j = 0;
        foreach (new Differ(new DiffOnlyOutputBuilder())->diffToArray(array_values($a), array_values($b)) as [, $type]) {
            match ($type) {
                Differ::OLD => $map[$aIdx[$i++]] = $bIdx[$j++],
                Differ::REMOVED => ++$i,
                Differ::ADDED => ++$j,
                default => null,
            };
        }

        return $map;
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return array<int, int> line index in $old => same line in $new
     */
    private function unchangedLines(array $old, array $new): array
    {
        $map = [];
        $i = 0;
        $j = 0;
        foreach ($this->lineDiff($old, $new) as [, $type]) {
            match ($type) {
                Differ::OLD => $map[$i++] = $j++,
                Differ::REMOVED => ++$i,
                Differ::ADDED => ++$j,
                default => null,
            };
        }

        return $map;
    }

    /**
     * Line diff where an inserted block may slide (same diff, the lines around it repeat) to its XML boundaries:
     * the LCS puts a new changelog row as "<entry>…</row><row>" after a "<row>"; the block that starts with the
     * least indented opening tag is the whole "<row>…</row>".
     *
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return list<array{mixed, int}>
     */
    private function lineDiff(array $old, array $new): array
    {
        $ops = new Differ(new DiffOnlyOutputBuilder())->diffToArray($old, $new);
        $count = \count($ops);
        for ($start = 0; $start < $count; ++$start) {
            if (Differ::ADDED !== $ops[$start][1] || ($start > 0 && Differ::REMOVED === $ops[$start - 1][1])) {
                continue;
            }
            $end = $start;
            while ($end < $count && Differ::ADDED === $ops[$end][1]) {
                ++$end;
            }
            if ($end < $count && Differ::REMOVED === $ops[$end][1]) {
                $start = $end;
                continue; // a replacement, not a pure insertion
            }
            [$up, $down] = [0, 0];
            while ($start - $up > 0 && Differ::OLD === $ops[$start - $up - 1][1] && $ops[$start - $up - 1][0] === $ops[$end - $up - 1][0]) {
                ++$up;
            }
            while ($end + $down < $count && Differ::OLD === $ops[$end + $down][1] && $ops[$end + $down][0] === $ops[$start + $down][0]) {
                ++$down;
            }
            $best = 0;
            $bestScore = null;
            for ($shift = -$up; $shift <= $down; ++$shift) {
                $first = (string) $ops[$start + $shift][0];
                $score = [\strlen($first) - \strlen(ltrim($first)), str_starts_with(ltrim($first), '</') ? 1 : 0, abs($shift)];
                if (null === $bestScore || $score < $bestScore) {
                    [$best, $bestScore] = [$shift, $score];
                }
            }
            for ($k = $start - $up; $k < $end + $down; ++$k) {
                $ops[$k][1] = $k >= $start + $best && $k < $end + $best ? Differ::ADDED : Differ::OLD;
            }
            $start = $end + $down - 1;
        }

        return $ops;
    }

    /**
     * Changed line ranges [start, end) in EN-old (end == start for a pure insertion).
     *
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return list<array{int, int}>
     */
    private function changedBlocks(array $old, array $new): array
    {
        $blocks = [];
        $i = 0;
        $current = null;
        foreach ($this->lineDiff($old, $new) as [, $type]) {
            if (Differ::OLD === $type) {
                if (null !== $current) {
                    $blocks[] = $current;
                    $current = null;
                }
                ++$i;
            } elseif (Differ::REMOVED === $type) {
                $current = null === $current ? [$i, $i + 1] : [$current[0], $i + 1];
                ++$i;
            } elseif (Differ::ADDED === $type) {
                $current ??= [$i, $i];
            }
        }
        if (null !== $current) {
            $blocks[] = $current;
        }

        return $blocks;
    }
}
