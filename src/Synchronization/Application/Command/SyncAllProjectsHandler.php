<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Command;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class SyncAllProjectsHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private GitHubTokenContext $tokens,
        private LoggerInterface $logger,
    ) {
    }

    /** @return int number of projects queued */
    public function __invoke(SyncAllProjects $command): int
    {
        // Nobody clicked: only the service GITHUB_TOKEN can pay for it (anonymous = 60 calls/h, one import eats that).
        if ('' === $this->tokens->token()) {
            $this->logger->info('Scheduled sync skipped: GITHUB_TOKEN is not set.');

            return 0;
        }

        $projects = $this->entityManager->getRepository(Project::class)->findAll();
        foreach ($projects as $project) {
            $this->bus->dispatch(new ImportIssues((int) $project->getId()));
        }

        return \count($projects);
    }
}
