<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Application\Command\GenerateIssueUpdate;
use App\Translation\Domain\Entity\FileTranslationProposal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;

/** Creates "pending" proposals right away (so the UI shows progress) and queues the AI work. */
final readonly class IssueUpdateStarter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        #[Target('synchronization_issue')] private WorkflowInterface $workflow,
    ) {
    }

    /** @return string|null why it can't start, null when started */
    public function start(SynchronizationIssue $issue, string $maintainer): ?string
    {
        if ($issue->hasActivePullRequest()) {
            return 'Une PR traite déjà cette issue : pas de nouvelle mise à jour.';
        }
        $files = $issue->getFileChanges()->filter(static fn ($f): bool => self::isWorkable($f->getRevisionStatus()))->toArray();
        if ([] === $files) {
            return "Aucun fichier à traduire ou à mettre à jour (synchronise d'abord avec GitHub).";
        }
        foreach (['analyze', 'retry'] as $transition) {
            if ($this->workflow->can($issue, $transition)) {
                $this->workflow->apply($issue, $transition);
            }
        }
        if ('analyzed' !== $issue->getStatus()) {
            return \sprintf("Impossible de relancer depuis le statut « %s » : refuse d'abord la proposition actuelle.", $issue->getStatus());
        }

        // Only the latest proposal per file matters.
        $this->entityManager->createQuery('DELETE FROM '.FileTranslationProposal::class.' p WHERE p.file IN (:files)')
            ->setParameter('files', array_values($files))
            ->execute();
        foreach ($files as $file) {
            $this->entityManager->persist(new FileTranslationProposal($file));
        }
        $this->entityManager->flush();
        $this->bus->dispatch(new GenerateIssueUpdate((int) $issue->getId(), $maintainer));

        return null;
    }

    public static function isWorkable(?FileRevisionStatus $status): bool
    {
        return \in_array($status, [FileRevisionStatus::Outdated, FileRevisionStatus::Untranslated], true);
    }
}
