<?php

declare(strict_types=1);

namespace App\Translation\Application\EventListener;

use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\ProposalStatus;
use App\Translation\Domain\Service\MarkupValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Workflow\Attribute\AsCompletedListener;
use Symfony\Component\Workflow\Attribute\AsGuardListener;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Event\Event;
use Symfony\Component\Workflow\Event\GuardEvent;

/** The human decision on the issue applies to its AI proposals. */
final readonly class ProposalReviewListener
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MarkupValidator $validator,
    ) {
    }

    /** Never approve a file that is no longer well-formed XML (e.g. after a hand edit). */
    #[AsGuardListener('synchronization_issue', 'approve')]
    public function guardApprove(GuardEvent $event): void
    {
        foreach ($this->proposals($event) as $proposal) {
            if (ProposalStatus::Ready === $proposal->getStatus() && str_ends_with($proposal->getFile()->getPath(), '.xml') && [] !== $this->validator->validateDocument((string) $proposal->getProposedContent())) {
                $event->setBlocked(true, \sprintf('%s : XML invalide.', $proposal->getFile()->getPath()));
            }
        }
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
    private function proposals(Event $event): array
    {
        /** @var SynchronizationIssue $issue */
        $issue = $event->getSubject();

        return $this->entityManager->getRepository(FileTranslationProposal::class)->findBy(['file' => $issue->getFileChanges()->toArray()]);
    }
}
