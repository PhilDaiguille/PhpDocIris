<?php

declare(strict_types=1);

namespace App\PullRequest\Application\Service;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Re-reads on GitHub the PRs we still believe "open" for an issue. When our own PR was closed
 * without merge, the issue goes back to "analyzed" so a new proposal (and PR) can be made; merged ⇒ "merged".
 */
final readonly class PullRequestStateRefresher
{
    public function __construct(
        private GitHubClient $github,
        private EntityManagerInterface $entityManager,
        #[Target('synchronization_issue')] private WorkflowInterface $workflow,
        private LoggerInterface $logger,
    ) {
    }

    public function refresh(SynchronizationIssue $issue): void
    {
        $ours = $this->entityManager->getRepository(PullRequest::class)->findOneBy(['issue' => $issue], ['id' => 'DESC']);
        $changed = false;

        $toCheck = []; // url => [repository, number]
        foreach ($issue->getLinkedPullRequests() as $linked) {
            if ('open' === $linked['state']) {
                $toCheck[$linked['url']] = [$linked['repository'], $linked['number']];
            }
        }
        // Ours may be missing from the linked list (manual revcheck work) or already updated there by an import.
        if ('open' === $ours?->getState() && null !== $ours->getUrl() && null !== $ours->getGithubNumber()) {
            $toCheck[$ours->getUrl()] ??= [$issue->getProject()->getTargetRepository(), $ours->getGithubNumber()];
        }

        foreach ($toCheck as $url => [$repository, $number]) {
            try {
                $state = $this->github->pullRequestState($repository, $number);
            } catch (ExceptionInterface $e) {
                // GitHub unreachable: keep the stored state, it only blocks a duplicate PR.
                $this->logger->warning('PR state refresh failed: {error}', ['error' => $e->getMessage()]);

                return;
            }
            if ('open' === $state) {
                continue;
            }
            $issue->updateLinkedPullRequestState($url, $state);
            if ($ours?->getUrl() === $url) {
                $ours->syncState($state);
            }
            $changed = true;
        }

        if ('closed' === $ours?->getState() && !$issue->hasActivePullRequest() && $this->workflow->can($issue, 'reopen')) {
            $this->workflow->apply($issue, 'reopen');
            $changed = true;
        }
        if ('merged' === $ours?->getState() && $this->workflow->can($issue, 'merge')) {
            $this->workflow->apply($issue, 'merge');
            $changed = true;
        }
        if ($changed) {
            $this->entityManager->flush();
        }
    }
}
