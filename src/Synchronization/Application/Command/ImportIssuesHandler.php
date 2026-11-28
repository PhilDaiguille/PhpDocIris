<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Command;

use App\PullRequest\Application\Service\PullRequestStateRefresher;
use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Synchronization\Application\Service\RelatedPullRequestFinder;
use App\Synchronization\Application\Service\RevisionChecker;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\Service\SyncIssueBodyParser;
use App\Translation\Application\Service\IssueUpdateStarter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

#[AsMessageHandler]
final readonly class ImportIssuesHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GitHubClient $github,
        private SyncIssueBodyParser $parser,
        private RevisionChecker $revisions,
        private RelatedPullRequestFinder $relatedPullRequests,
        private LockFactory $locks,
        private GitHubTokenContext $tokens,
        private GitHubCredentials $credentials,
        private PullRequestStateRefresher $pullRequests,
        private IssueUpdateStarter $starter,
    ) {
    }

    /** @return array{created: int, updated: int} */
    public function __invoke(ImportIssues $command): array
    {
        $project = $this->entityManager->find(Project::class, $command->projectId)
            ?? throw new UnrecoverableMessageHandlingException(\sprintf('Project %d not found.', $command->projectId));

        // Two imports of the same project at once would create duplicate issues.
        $lock = $this->locks->createLock('import-issues-'.$command->projectId, 600);
        if (!$lock->acquire()) {
            return ['created' => 0, 'updated' => 0];
        }

        try {
            // Calls use the token of the reviewer who clicked (their quota, their identity).
            // "??": messages queued before actingLogin existed come back with it uninitialized (unserialize skips the constructor)
            $login = $command->actingLogin ?? null;
            $result = $this->tokens->actAs($this->credentials->tokenFor($login), fn (): array => $this->import($project));
            $project->recordSync(null);
            $this->entityManager->flush();
            if ($project->isAutoGenerate()) {
                $this->autoGenerate($project, $login ?? '');
            }

            return $result;
        } catch (HttpExceptionInterface $httpException) {
            $response = $httpException->getResponse();
            $rateLimited = \in_array($response->getStatusCode(), [403, 429], true) && '0' === ($response->getHeaders(false)['x-ratelimit-remaining'][0] ?? null);
            $error = $rateLimited
                ? \sprintf('Quota GitHub épuisé (réinitialisé à %s). Ajoute un GITHUB_TOKEN : 5000 appels/h au lieu de 60.', date('H:i', (int) ($response->getHeaders(false)['x-ratelimit-reset'][0] ?? time())))
                : 'Erreur GitHub : '.$httpException->getMessage();
            $this->entityManager->clear(); // drop the half-done import
            $project = $this->entityManager->find(Project::class, $project->getId());
            $project?->recordSync($error);
            $this->entityManager->flush();

            // Retrying in seconds won't help a quota or a 4xx.
            throw new UnrecoverableMessageHandlingException($error, 0, $httpException);
        } finally {
            $lock->release();
        }
    }

    /** @return array{created: int, updated: int} */
    private function import(Project $project): array
    {
        $repository = $project->getTargetRepository();
        $existing = [];
        foreach ($this->entityManager->getRepository(SynchronizationIssue::class)->findBy(['project' => $project]) as $issue) {
            if ('published' === $issue->getStatus()) {
                $this->pullRequests->refresh($issue); // merged / closed without merge on GitHub
            }
            if (!$issue->isManual()) {
                $existing[$issue->getGithubNumber()] = $issue;
            }
        }

        $openPullRequests = $this->github->openPullRequestsWithFiles($repository);
        $created = 0;
        $updated = 0;
        foreach ($this->github->openIssues($repository, $project->getIssueLabel()) as $data) {
            $issue = $existing[$data['number']] ?? null;
            if (null === $issue) {
                $issue = new SynchronizationIssue($project, $data['number'], $data['title'], $data['html_url']);
                $parsed = $this->parser->parse($data['body'] ?? '');
                $issue->setSourceCommit($parsed['commit']);
                $issue->setSourcePullRequestUrl($parsed['sourcePullRequest']);
                foreach ($parsed['files'] as $file) {
                    $issue->addFileChange($file['path'], $file['type']);
                }
                $this->entityManager->persist($issue);
                ++$created;
            } else {
                $issue->rename($data['title']);
                $issue->markOpen(true);
                unset($existing[$data['number']]);
                ++$updated;
            }

            $issue->linkPullRequests($this->relatedPullRequests->find($issue, $openPullRequests));

            foreach ($issue->getFileChanges() as $file) {
                $file->recordRevisionCheck($this->revisions->check($project, $file->getPath()));
            }
        }

        // Not in the open list any more: closed on GitHub.
        foreach ($existing as $issue) {
            $issue->markOpen(false);
        }

        $this->entityManager->flush();

        return ['created' => $created, 'updated' => $updated];
    }

    /**
     * Autonomous mode, updates only: a new file needs a human Maintainer in its header.
     * Only never-generated issues ("detected"): a failed generation is not retried every hour.
     */
    private function autoGenerate(Project $project, string $actingLogin): void
    {
        foreach ($this->entityManager->getRepository(SynchronizationIssue::class)->findBy(['project' => $project, 'status' => 'detected', 'closedAt' => null]) as $issue) {
            $statuses = $issue->getFileChanges()->map(static fn ($f): ?FileRevisionStatus => $f->getRevisionStatus())->toArray();
            if (\in_array(FileRevisionStatus::Outdated, $statuses, true) && !\in_array(FileRevisionStatus::Untranslated, $statuses, true)) {
                $this->starter->start($issue, $actingLogin);
            }
        }
    }
}
