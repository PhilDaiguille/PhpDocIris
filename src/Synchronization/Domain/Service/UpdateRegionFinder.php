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
        $toNew = $this->matchAnchors($old, $new);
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
        foreach (new Differ(new DiffOnlyOutputBuilder())->diffToArray($old, $new) as [, $type]) {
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
