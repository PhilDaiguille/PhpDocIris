<?php

declare(strict_types=1);

namespace App\Synchronization\Infrastructure\Mercure;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Synchronization\Domain\Entity\FileChange;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Domain\Entity\FileTranslationProposal;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Whatever changes an issue (worker progress, sync, review, PR) tells open issue pages to re-render:
 * a bare "refresh" on topic issue/{id}, no data, so anonymous subscribers learn nothing.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class IssueChangePublisher
{
    /** @var array<int, true> */
    private array $changed = [];

    public function __construct(
        private readonly HubInterface $hub,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function topic(int $issueId): string
    {
        return 'issue/'.$issueId;
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            $issue = match (true) {
                $entity instanceof SynchronizationIssue => $entity,
                $entity instanceof FileChange, $entity instanceof PullRequest => $entity->getIssue(),
                $entity instanceof FileTranslationProposal => $entity->getFile()->getIssue(),
                default => null,
            };
            if (null !== $id = $issue?->getId()) {
                $this->changed[$id] = true;
            }
        }
    }

    public function postFlush(): void
    {
        $changed = array_keys($this->changed);
        $this->changed = [];
        foreach ($changed as $id) {
            try {
                $this->hub->publish(new Update(self::topic($id), 'refresh'));
            } catch (\Throwable $throwable) {
                // Live refresh is a comfort: the page still polls, the data is saved anyway.
                $this->logger->warning('Mercure publish failed for issue {id}: {error}', ['id' => $id, 'error' => $throwable->getMessage()]);
            }
        }
    }
}
