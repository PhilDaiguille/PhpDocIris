<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Query;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Synchronization\Domain\Entity\IssueKind;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\ProposalStatus;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DashboardStats
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @return array{issues: int, newFiles: int, updates: int, toReview: int, pullRequests: int} */
    public function __invoke(): array
    {
        $issues = $this->entityManager->getRepository(SynchronizationIssue::class);
        $kinds = ['new_file' => 0, 'update' => 0, 'mixed' => 0, 'nothing' => 0];
        // shortcut: kind is derived in PHP, fine for hundreds of issues; store it if it ever gets slow
        foreach ($issues->findBy(['status' => ['detected', 'analyzed', 'translated', 'review_required', 'rejected', 'approved'], 'closedAt' => null]) as $issue) {
            ++$kinds[$issue->getKind()->value];
        }

        return [
            'issues' => $issues->count(['closedAt' => null]) - $issues->count(['closedAt' => null, 'status' => 'merged']), // merged = done
            'newFiles' => $kinds[IssueKind::NewFile->value] + $kinds[IssueKind::Mixed->value],
            'updates' => $kinds[IssueKind::Update->value] + $kinds[IssueKind::Mixed->value],
            'toReview' => $issues->count(['status' => 'review_required', 'closedAt' => null]),
            'pullRequests' => $this->entityManager->getRepository(PullRequest::class)->count([]),
        ];
    }

    /**
     * Approved proposals per model and how many a reviewer had to correct by hand: the real-world score of a model.
     *
     * @return list<array{model: string, approved: int, edited: int}>
     */
    public function modelQuality(): array
    {
        $rows = $this->entityManager->createQuery(\sprintf(
            'SELECT p.model AS model, COUNT(p.id) AS approved, SUM(CASE WHEN p.proposedContent <> p.generatedContent THEN 1 ELSE 0 END) AS edited
             FROM %s p WHERE p.status = :approved AND p.generatedContent IS NOT NULL GROUP BY p.model ORDER BY approved DESC',
            FileTranslationProposal::class,
        ))->setParameter('approved', ProposalStatus::Approved)->getArrayResult();

        return array_map(static fn (array $r): array => ['model' => (string) $r['model'], 'approved' => (int) $r['approved'], 'edited' => (int) $r['edited']], $rows);
    }
}
