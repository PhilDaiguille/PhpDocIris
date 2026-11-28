<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Repository\Domain\Entity\Project;
use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\IssueKind;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\ValueObject\RevisionCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IssueKindTest extends TestCase
{
    /** @return iterable<string, array{list<array{FileChangeType, ?FileRevisionStatus}>, IssueKind}> */
    public static function files(): iterable
    {
        yield 'untranslated file' => [[[FileChangeType::Modified, FileRevisionStatus::Untranslated]], IssueKind::NewFile];
        yield 'outdated file' => [[[FileChangeType::Modified, FileRevisionStatus::Outdated]], IssueKind::Update];
        yield 'not checked yet, bot said new' => [[[FileChangeType::Added, null]], IssueKind::NewFile];
        yield 'not checked yet, bot said update' => [[[FileChangeType::Modified, null]], IssueKind::Update];
        yield 'both' => [[[FileChangeType::Added, FileRevisionStatus::Untranslated], [FileChangeType::Modified, FileRevisionStatus::Outdated]], IssueKind::Mixed];
        yield 'already up to date' => [[[FileChangeType::Modified, FileRevisionStatus::UpToDate]], IssueKind::Nothing];
        yield 'redirects.xml, do not translate' => [[[FileChangeType::Added, FileRevisionStatus::DoNotTranslate]], IssueKind::Nothing];
        yield 'no file' => [[], IssueKind::Nothing];
    }

    /** @param list<array{FileChangeType, ?FileRevisionStatus}> $files */
    #[DataProvider('files')]
    public function testKindFollowsTheFilesLikeRevcheckSections(array $files, IssueKind $expected): void
    {
        $issue = new SynchronizationIssue(new Project('p', 'php/doc-en', 'php/doc-es', 'en', 'es'), 1, 't', 'u');
        foreach ($files as $i => [$type, $status]) {
            $file = $issue->addFileChange("f{$i}.xml", $type);
            if (null !== $status) {
                $file->recordRevisionCheck(new RevisionCheck($status));
            }
        }

        self::assertSame($expected, $issue->getKind());
    }
}
