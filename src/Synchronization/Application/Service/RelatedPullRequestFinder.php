<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Service;

use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Synchronization\Domain\Entity\SynchronizationIssue;

/** PRs mentioning the issue, plus open PRs touching one of its files (they would conflict or already cover it). */
final readonly class RelatedPullRequestFinder
{
    public function __construct(private GitHubClient $github)
    {
    }

    /**
     * @param list<array{number: int, url: string, files: list<string>}>|null $openPullRequests pass it when checking many issues
     *
     * @return list<array{number: int, url: string, state: string, repository: string, reason: string}>
     */
    public function find(SynchronizationIssue $issue, ?array $openPullRequests = null): array
    {
        $repository = $issue->getProject()->getTargetRepository();
        $related = [];
        if (!$issue->isManual()) {
            foreach ($this->github->linkedPullRequests($repository, (int) $issue->getGithubNumber()) as $pr) {
                $related[$pr['url']] = $pr + ['reason' => 'mention'];
            }
        }

        $paths = $issue->getFileChanges()->map(static fn ($f): string => $f->getPath())->toArray();
        foreach ($openPullRequests ?? $this->github->openPullRequestsWithFiles($repository) as $pr) {
            if (!isset($related[$pr['url']]) && array_intersect($paths, $pr['files'])) {
                $related[$pr['url']] = ['number' => $pr['number'], 'url' => $pr['url'], 'state' => 'open', 'repository' => $repository, 'reason' => 'same_file'];
            }
        }

        return array_values($related);
    }
}
