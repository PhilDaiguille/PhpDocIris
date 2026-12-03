<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Repository\Domain\Entity\Project;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\TranslationRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Runs after each sync of a project: tidies issues that no longer need us, flags (or, in autonomous mode,
 * regenerates) stale proposals, and in autonomous mode starts the work. Never publishes: a human still approves.
 */
final readonly class IssueAutopilot
{
    private const array OPEN_WORK = ['detected', 'analyzed', 'review_required', 'rejected'];

    /** Without a usable revision check we know nothing: only these say "nothing left to do". */
    private const array NOTHING_TO_DO = [FileRevisionStatus::UpToDate, FileRevisionStatus::SourceMissing, FileRevisionStatus::DoNotTranslate];

    private const int AUTO_RUNS = 2; // first generation + one automatic retry

    /** @param list<string> $admins */
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Target('synchronization_issue')] private WorkflowInterface $workflow,
        private IssueUpdateStarter $starter,
        private RevisionHeaderParser $headers,
        #[Autowire(env: 'csv:ADMIN_GITHUB_LOGINS')] private array $admins = [],
    ) {
    }

    public function run(Project $project, string $actingLogin): void
    {
        // New files need a human Maintainer in their header: the one who clicked, else the first admin.
        $maintainer = '' !== $actingLogin ? $actingLogin : trim($this->admins[0] ?? '');
        foreach ($this->entityManager->getRepository(SynchronizationIssue::class)->findBy(['project' => $project, 'closedAt' => null]) as $issue) {
            $status = $issue->getStatus();
            $moot = $this->isMoot($issue);
            if ($moot && \in_array($status, self::OPEN_WORK, true)) {
                $this->setAside($issue);
            } elseif (!$moot && 'no_change_needed' === $status && $this->workflow->can($issue, 'resume')) {
                $this->workflow->apply($issue, 'resume');
            } elseif (\in_array($status, ['review_required', 'approved'], true)) {
                $this->checkFreshness($issue, $project->isAutoGenerate() && 'review_required' === $status, $maintainer);
            }
            if ($project->isAutoGenerate()) {
                $this->autoStart($issue, $maintainer);
            }
        }
        $this->entityManager->flush();
    }

    /** Every file up to date (translated by hand), or someone else's PR handles it. */
    private function isMoot(SynchronizationIssue $issue): bool
    {
        if ($issue->hasActivePullRequest()) {
            return true;
        }
        foreach ($issue->getFileChanges() as $file) {
            if (!\in_array($file->getRevisionStatus(), self::NOTHING_TO_DO, true)) {
                return false;
            }
        }

        return !$issue->getFileChanges()->isEmpty();
    }

    private function setAside(SynchronizationIssue $issue): void
    {
        foreach (['analyze', 'reject', 'retry', 'skip'] as $transition) {
            if ($this->workflow->can($issue, $transition)) {
                $this->workflow->apply($issue, $transition);
            }
        }
        $this->entityManager->createQuery('DELETE FROM '.FileTranslationProposal::class.' p WHERE p.file IN (:files)')
            ->setParameter('files', $issue->getFileChanges()->toArray())
            ->execute();
    }

    private function checkFreshness(SynchronizationIssue $issue, bool $regenerate, string $maintainer): void
    {
        $proposals = $this->entityManager->getRepository(FileTranslationProposal::class)->findBy(['file' => $issue->getFileChanges()->toArray()]);
        $stale = [];
        foreach ($proposals as $proposal) {
            if (null !== $reason = $this->staleReason($proposal)) {
                $stale[] = [$proposal, $reason];
            }
        }
        if ([] === $stale) {
            return;
        }
        // A reviewer's hand corrections are never thrown away by a robot.
        $edited = array_filter($proposals, static fn (FileTranslationProposal $p): bool => $p->isEditedByReviewer());
        if ($regenerate && [] === $edited && $this->workflow->can($issue, 'reject')) {
            $this->workflow->apply($issue, 'reject');
            $this->starter->start($issue, $maintainer);

            return;
        }
        foreach ($stale as [$proposal, $reason]) {
            $proposal->warn("Périmée : {$reason}, regénère avant de publier.");
        }
    }

    private function staleReason(FileTranslationProposal $proposal): ?string
    {
        $file = $proposal->getFile();
        $then = $proposal->getEnHeadRevision();
        $now = $file->getEnHeadRevision();
        if (null !== $then && null !== $now && !$this->sameCommit($then, $now)) {
            return \sprintf("l'EN a encore changé (%s → %s)", substr($then, 0, 10), substr($now, 0, 10));
        }
        if ($proposal->isNewFile()) {
            return \in_array($file->getRevisionStatus(), [null, FileRevisionStatus::Untranslated], true) ? null : 'le fichier a été créé sur GitHub entre-temps';
        }
        $was = $this->headers->parse((string) $proposal->getOriginalContent())['enRevision'] ?? null;
        $is = $file->getEnRevision();

        return null !== $was && null !== $is && !$this->sameCommit($was, $is) ? 'la traduction a été modifiée sur GitHub entre-temps' : null;
    }

    private function autoStart(SynchronizationIssue $issue, string $maintainer): void
    {
        $status = $issue->getStatus();
        if ('detected' !== $status && 'analyzed' !== $status) {
            return;
        }
        $hasNewFile = $issue->getFileChanges()->exists(static fn ($i, $f): bool => FileRevisionStatus::Untranslated === $f->getRevisionStatus());
        if ($hasNewFile && '' === $maintainer) {
            return;
        }
        if ('analyzed' === $status) {
            // Failed generation (e.g. Ollama was down): retried once, not every sync.
            $busy = $this->entityManager->getRepository(FileTranslationProposal::class)->findBy(['file' => $issue->getFileChanges()->toArray()]);
            if (array_filter($busy, static fn (FileTranslationProposal $p): bool => $p->getStatus()->isInProgress())
                || $this->entityManager->getRepository(TranslationRun::class)->count(['issue' => $issue]) >= self::AUTO_RUNS) {
                return;
            }
        }
        $this->starter->start($issue, $maintainer);
    }

    /** Headers often hold a short sha. */
    private function sameCommit(string $a, string $b): bool
    {
        return str_starts_with($a, $b) || str_starts_with($b, $a);
    }
}
