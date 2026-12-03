<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Repository\Domain\Entity\Project;
use App\Synchronization\Domain\Entity\FileChange;
use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Synchronization\Domain\ValueObject\RevisionCheck;
use App\Translation\Application\Service\IssueAutopilot;
use App\Translation\Application\Service\IssueUpdateStarter;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\TranslationRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class IssueAutopilotTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnIssueTranslatedElsewhereIsSetAsideThenResumedWhenWorkComesBack(): void
    {
        [$project, $issue, $file] = $this->issue(FileRevisionStatus::Outdated);
        $this->em->persist(new FileTranslationProposal($file));
        $this->move($issue, ['analyze', 'translate', 'request_review']);

        $file->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::UpToDate, 'bbbbbbb', 'bbbbbbb'));
        $this->autopilot()->run($project, '');
        self::assertSame('no_change_needed', $issue->getStatus());
        self::assertSame(0, $this->em->getRepository(FileTranslationProposal::class)->count([]), 'Moot proposals are dropped');

        $file->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, 'bbbbbbb', 'ccccccc'));
        $this->autopilot()->run($project, '');
        self::assertSame('detected', $issue->getStatus());
    }

    public function testAnIssueHandledBySomeoneElsesPullRequestIsSetAside(): void
    {
        [$project, $issue] = $this->issue(FileRevisionStatus::Outdated);
        $issue->linkPullRequests([['number' => 9, 'url' => 'https://github.com/php/doc-es/pull/9', 'state' => 'open', 'repository' => 'php/doc-es']]);

        $this->autopilot()->run($project, '');

        self::assertSame('no_change_needed', $issue->getStatus());
    }

    public function testAStaleProposalIsFlaggedOnceWhenNotAutonomous(): void
    {
        [$project, $issue, $file] = $this->issue(FileRevisionStatus::Outdated);
        $proposal = new FileTranslationProposal($file); // made for EN aaaaaaa
        $this->em->persist($proposal);
        $this->move($issue, ['analyze', 'translate', 'request_review']);

        $file->recordRevisionCheck(new RevisionCheck(FileRevisionStatus::Outdated, '1111111', 'bbbbbbbbbb'));
        $this->autopilot()->run($project, '');
        $this->autopilot()->run($project, '');

        self::assertSame("Périmée : l'EN a encore changé (aaaaaaa → bbbbbbbbbb), regénère avant de publier.", implode(' | ', $proposal->getErrors()));
        self::assertSame('review_required', $issue->getStatus(), 'Not autonomous: a human decides');
    }

    public function testAutonomousModeRetriesAFailedGenerationOnlyOnce(): void
    {
        [$project, $issue] = $this->issue(FileRevisionStatus::Outdated);
        $project->setAutoGenerate(true);
        $runs = fn (): int => $this->em->getRepository(TranslationRun::class)->count(['issue' => $issue]);

        $this->autopilot()->run($project, ''); // no network in tests: the generation fails
        self::assertSame([1, 'analyzed'], [$runs(), $issue->getStatus()]);
        $this->autopilot()->run($project, '');
        $this->autopilot()->run($project, '');
        self::assertSame(2, $runs(), 'One automatic retry, not one per sync');
    }

    public function testANewFileWaitsWhenNoAdminCanSignItAsMaintainer(): void
    {
        [$project, $issue] = $this->issue(FileRevisionStatus::Untranslated);
        $project->setAutoGenerate(true);
        $container = self::getContainer();

        new IssueAutopilot($this->em, $container->get('state_machine.synchronization_issue'), $container->get(IssueUpdateStarter::class), new RevisionHeaderParser(), [])
            ->run($project, '');

        self::assertSame('detected', $issue->getStatus());
    }

    private function autopilot(): IssueAutopilot
    {
        return self::getContainer()->get(IssueAutopilot::class);
    }

    /** @return array{Project, SynchronizationIssue, FileChange} */
    private function issue(FileRevisionStatus $status): array
    {
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1706, 'Sync sodium', 'https://github.com/php/doc-es/issues/1706');
        $file = $issue->addFileChange('reference/sodium/functions/sodium-crypto-scalarmult.xml', FileChangeType::Modified);
        $file->recordRevisionCheck(new RevisionCheck($status, '1111111', 'aaaaaaa'));

        $this->em->persist($project);
        $this->em->persist($issue);
        $this->em->flush();

        return [$project, $issue, $file];
    }

    /** @param list<string> $transitions */
    private function move(SynchronizationIssue $issue, array $transitions): void
    {
        foreach ($transitions as $transition) {
            self::getContainer()->get('state_machine.synchronization_issue')->apply($issue, $transition);
        }
        $this->em->flush();
    }
}
