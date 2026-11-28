<?php

declare(strict_types=1);

namespace App\Translation\Application\EventListener;

use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Domain\Entity\FileTranslationProposal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;
use Symfony\Component\Workflow\Event\CompletedEvent;

/** The human decision on the issue applies to its AI proposals. */
final readonly class ProposalReviewListener
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[AsCompletedListener('synchronization_issue', 'approve')]
    public function onApprove(CompletedEvent $event): void
    {
        foreach ($this->proposals($event) as $proposal) {
            $proposal->approve();
        }
    }

    #[AsCompletedListener('synchronization_issue', 'reject')]
    public function onReject(CompletedEvent $event): void
    {
        foreach ($this->proposals($event) as $proposal) {
            $proposal->reject();
        }
    }

    /** @return list<FileTranslationProposal> */
    private function proposals(CompletedEvent $event): array
    {
        /** @var SynchronizationIssue $issue */
        $issue = $event->getSubject();

        return $this->entityManager->getRepository(FileTranslationProposal::class)->findBy(['file' => $issue->getFileChanges()->toArray()]);
    }
}
