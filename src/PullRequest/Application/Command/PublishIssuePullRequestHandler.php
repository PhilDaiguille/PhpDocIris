<?php

declare(strict_types=1);

namespace App\PullRequest\Application\Command;

use App\PullRequest\Domain\Entity\PullRequest;
use App\PullRequest\Infrastructure\GitHub\GitHubPullRequestPublisher;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\ProposalStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsMessageHandler]
final readonly class PublishIssuePullRequestHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GitHubPullRequestPublisher $publisher,
        private LockFactory $locks,
        private LoggerInterface $logger,
        #[Target('synchronization_issue')] private WorkflowInterface $workflow,
        private GitHubTokenContext $tokens,
        private GitHubCredentials $credentials,
    ) {
    }

    public function __invoke(PublishIssuePullRequest $command): void
    {
        $pullRequest = $this->entityManager->find(PullRequest::class, $command->pullRequestId);
        if (null === $pullRequest) {
            return;
        }
        $issue = $pullRequest->getIssue();
        $lock = $this->locks->createLock('publish-issue-'.$issue->getId(), 600);
        if (!$lock->acquire()) {
            return;
        }

        try {
            [$files, $expected] = [[], []];
            foreach ($this->entityManager->getRepository(FileTranslationProposal::class)->findBy(['file' => $issue->getFileChanges()->toArray(), 'status' => ProposalStatus::Approved]) as $proposal) {
                if ($proposal->hasChanges()) {
                    $files[$proposal->getFile()->getPath()] = (string) $proposal->getProposedContent();
                    $expected[$proposal->getFile()->getPath()] = $proposal->isNewFile() ? null : $proposal->getOriginalContent();
                }
            }
            if ([] === $files) {
                throw new \DomainException('Aucune modification approuvée à publier.');
            }

            $project = $issue->getProject();
            // Published from the clicking reviewer's fork, in their name.
            $pr = $this->tokens->actAs($this->credentials->tokenFor($command->actingLogin), fn (): array => $this->publisher->publish(
                $project->getTargetRepository(),
                $project->getDefaultBranch(),
                $pullRequest->getBranch(),
                $files,
                $this->title($issue),
                $this->title($issue),
                $this->body($issue, array_keys($files)),
                $command->draft,
                $expected,
            ));

            $pullRequest->markOpened($pr['number'], $pr['url']);
            $issue->linkPullRequests([...$issue->getLinkedPullRequests(), [
                'number' => $pr['number'], 'url' => $pr['url'], 'state' => 'open', 'repository' => $project->getTargetRepository(), 'reason' => 'ours',
            ]]);
            if ($this->workflow->can($issue, 'publish')) {
                $this->workflow->apply($issue, 'publish');
            }
        } catch (\Throwable $throwable) {
            $this->logger->error('PR publication failed: {error}', ['error' => $throwable->getMessage(), 'exception' => $throwable]);
            $pullRequest->markFailed($throwable->getMessage());
        } finally {
            $this->entityManager->flush();
            $lock->release();
        }
    }

    /** Manual work: "[Sync EN] features/http-auth.xml" like the bot's issues; else the issue title. */
    private function title(\App\Synchronization\Domain\Entity\SynchronizationIssue $issue): string
    {
        return $issue->isManual()
            ? '[Sync EN] '.implode(', ', $issue->getFileChanges()->map(static fn ($f): string => $f->getPath())->toArray())
            : $issue->getTitle();
    }

    /** @param list<string> $paths */
    private function body(\App\Synchronization\Domain\Entity\SynchronizationIssue $issue, array $paths): string
    {
        $lines = $issue->isManual() ? [] : ["Closes #{$issue->getGithubNumber()}", ''];
        if ($issue->isManual()) {
            foreach ($issue->getFileChanges() as $file) {
                $lines[] = \sprintf('Sync `%s` with %s@%s (revcheck: outdated).', $file->getPath(), $issue->getProject()->getSourceRepository(), $file->getEnHeadRevision());
            }
        }
        if ($issue->getSourceCommit()) {
            $lines[] = \sprintf('Sync with %s@%s', $issue->getProject()->getSourceRepository(), $issue->getSourceCommit());
        }
        if ($issue->getSourcePullRequestUrl()) {
            $lines[] = 'EN PR: '.$issue->getSourcePullRequestUrl();
        }
        $lines[] = '';
        $lines[] = 'Updated files:';
        foreach ($paths as $path) {
            $lines[] = "- `{$path}`";
        }
        $lines[] = '';
        $lines[] = '_Prepared with PhpDocIris (AI-assisted, human-reviewed)._';

        return implode("\n", $lines);
    }
}
