<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Service\SyncIssueBodyParser;
use PHPUnit\Framework\TestCase;

final class SyncIssueBodyParserTest extends TestCase
{
    public function testItParsesARealSyncIssueBody(): void
    {
        // Body of php/doc-es#1647
        $body = "Commit: `https://github.com/php/doc-en/commit/9dced3f1c003674afe3342b51e8ca23fde0dddb0`\r\nPR: `https://github.com/php/doc-en/pull/6117`\r\n\r\n**Archivos ES a actualizar**\r\n- `reference/image/functions/imagebmp.xml`\r\n";

        $parsed = new SyncIssueBodyParser()->parse($body);

        self::assertSame('9dced3f1c003674afe3342b51e8ca23fde0dddb0', $parsed['commit']);
        self::assertSame('https://github.com/php/doc-en/pull/6117', $parsed['sourcePullRequest']);
        self::assertEquals([['path' => 'reference/image/functions/imagebmp.xml', 'type' => FileChangeType::Modified]], $parsed['files']);
    }

    public function testNewFilesSectionMeansAddedAndDuplicatesAreMerged(): void
    {
        $body = "**Nuevos archivos EN (aún no traducidos)**\n- `redirects.xml`\n- `redirects.xml`\n\n**Archivos ES a actualizar**\n- `language/types.xml`";

        $files = new SyncIssueBodyParser()->parse($body)['files'];

        self::assertEquals([
            ['path' => 'redirects.xml', 'type' => FileChangeType::Added],
            ['path' => 'language/types.xml', 'type' => FileChangeType::Modified],
        ], $files);
    }

    public function testFreeTextBodyGivesNothing(): void
    {
        self::assertSame(['commit' => null, 'sourcePullRequest' => null, 'files' => []], new SyncIssueBodyParser()->parse('Please translate the FAQ.'));
    }
}
