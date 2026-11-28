<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Synchronization\Infrastructure\Diff\LineDiffer;
use PHPUnit\Framework\TestCase;

final class LineDifferTest extends TestCase
{
    public function testItBuildsAHunkWithLineNumbersLikeRevcheck(): void
    {
        // features/http-auth.xml, cd41805 → 5e6ca80: one line changed at line 14
        $before = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 20)))."\n";
        $after = str_replace("line 14\n", "line 14 (username)\n", $before);

        $diff = new LineDiffer()->diff($before, $after);

        self::assertSame(1, $diff->added);
        self::assertSame(1, $diff->removed);
        self::assertCount(1, $diff->hunks);
        self::assertSame('@@ -11,7 +11,7 @@', $diff->hunks[0]['header']);

        $changed = array_values(array_filter($diff->hunks[0]['lines'], static fn (array $l): bool => 'context' !== $l['type']));
        self::assertSame(['old' => 14, 'new' => null, 'type' => 'del', 'text' => 'line 14'], $changed[0]);
        self::assertSame(['old' => null, 'new' => 14, 'type' => 'add', 'text' => 'line 14 (username)'], $changed[1]);
    }

    public function testFarApartChangesGiveSeparateHunksAndIdenticalFilesNone(): void
    {
        $before = implode("\n", range(1, 40))."\n";
        $after = str_replace(["\n5\n", "\n35\n"], ["\nfive\n", "\nthirty-five\n"], $before);

        self::assertCount(2, new LineDiffer()->diff($before, $after)->hunks);
        self::assertSame([], new LineDiffer()->diff($before, $before)->hunks);
    }
}
