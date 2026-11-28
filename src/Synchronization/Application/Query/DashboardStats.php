<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Query;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Synchronization\Domain\Entity\IssueKind;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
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
            'issues' => $issues->count(['closedAt' => null]),
            'newFiles' => $kinds[IssueKind::NewFile->value] + $kinds[IssueKind::Mixed->value],
            'updates' => $kinds[IssueKind::Update->value] + $kinds[IssueKind::Mixed->value],
            'toReview' => $issues->count(['status' => 'review_required', 'closedAt' => null]),
            'pullRequests' => $this->entityManager->getRepository(PullRequest::class)->count([]),
        ];
    }
}
