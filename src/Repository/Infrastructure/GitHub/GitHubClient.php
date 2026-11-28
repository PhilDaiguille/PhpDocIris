<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure\GitHub;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Thin read-only wrapper over the GitHub REST API. */
final readonly class GitHubClient
{
    private const int MAX_PAGES = 10; // shortcut: 1000 open issues max, raise if a repo ever has more

    public function __construct(
        #[Autowire(service: 'github.client')]
        private HttpClientInterface $client,
        private GitHubTokenContext $tokens,
        private ?CacheInterface $cache = null,
    ) {
    }

    /**
     * Open issues (pull requests excluded), optionally filtered by label.
     *
     * @return list<array{number: int, title: string, html_url: string, body: ?string}>
     */
    public function openIssues(string $repository, ?string $label = null): array
    {
        $issues = [];
        $url = "/repos/{$repository}/issues";
        $query = ['state' => 'open', 'per_page' => 100] + ($label ? ['labels' => $label] : []);

        for ($page = 0; null !== $url && $page < self::MAX_PAGES; ++$page) {
            $response = $this->client->request('GET', $url, $this->options($query));
            foreach ($response->toArray() as $item) {
                if (!isset($item['pull_request'])) { // the issues endpoint also returns PRs
                    $issues[] = $item;
                }
            }
            $url = $this->nextPage($response->getHeaders()['link'][0] ?? '');
            $query = []; // the "next" link already carries the query string
        }

        return $issues;
    }

    /**
     * Pull requests that reference this issue (GitHub "cross-referenced" timeline events).
     *
     * @return list<array{number: int, url: string, state: 'open'|'closed'|'merged', repository: string}>
     */
    public function linkedPullRequests(string $repository, int $issueNumber): array
    {
        $events = $this->client
            ->request('GET', "/repos/{$repository}/issues/{$issueNumber}/timeline", $this->options(['per_page' => 100]))
            ->toArray();

        $pullRequests = [];
        foreach ($events as $event) {
            $source = $event['source']['issue'] ?? null;
            if ('cross-referenced' !== ($event['event'] ?? null) || !isset($source['pull_request'])) {
                continue;
            }
            $pullRequests[$source['html_url']] = [
                'number' => $source['number'],
                'url' => $source['html_url'],
                'state' => null !== ($source['pull_request']['merged_at'] ?? null) ? 'merged' : $source['state'],
                'repository' => $source['repository']['full_name'] ?? $repository,
            ];
        }

        return array_values($pullRequests);
    }

    /** @return 'open'|'closed'|'merged' */
    public function pullRequestState(string $repository, int $number): string
    {
        $pr = $this->client->request('GET', "/repos/{$repository}/pulls/{$number}", $this->options([]))->toArray();

        return null !== ($pr['merged_at'] ?? null) ? 'merged' : $pr['state'];
    }

    /** Raw file content at a ref (branch or sha); null when the file does not exist there. */
    public function rawFile(string $repository, string $ref, string $path): ?string
    {
        $response = $this->client->request('GET', "https://raw.githubusercontent.com/{$repository}/{$ref}/{$path}", $this->options([]));

        return 404 === $response->getStatusCode() ? null : $response->getContent();
    }

    /** Sha of the last commit touching $path on $ref, null if the path has no history (deleted / never existed). */
    public function lastCommitSha(string $repository, string $path, string $ref): ?string
    {
        $commits = $this->client
            ->request('GET', "/repos/{$repository}/commits", $this->options(['path' => $path, 'sha' => $ref, 'per_page' => 1]))
            ->toArray();

        return $commits[0]['sha'] ?? null;
    }

    /**
     * Open pull requests with the files they touch.
     *
     * @return list<array{number: int, url: string, files: list<string>}>
     */
    public function openPullRequestsWithFiles(string $repository): array
    {
        $pullRequests = [];
        foreach ($this->client->request('GET', "/repos/{$repository}/pulls", $this->options(['state' => 'open', 'per_page' => 100]))->toArray() as $pr) {
            // A PR's files only change with its head: cache on the head sha (mass PRs list thousands of files).
            $load = fn (): array => $this->pullRequestFiles($repository, $pr['number']);
            $files = $this->cache?->get('pr_files_'.sha1($repository.$pr['number'].($pr['head']['sha'] ?? '')), $load) ?? $load();
            $pullRequests[] = ['number' => $pr['number'], 'url' => $pr['html_url'], 'files' => $files];
        }

        return $pullRequests;
    }

    /** @return list<string> */
    private function pullRequestFiles(string $repository, int $number): array
    {
        $files = [];
        $url = "/repos/{$repository}/pulls/{$number}/files";
        $query = ['per_page' => 100];
        for ($page = 0; null !== $url && $page < 10; ++$page) { // shortcut: 1000 files max, enough to spot a sync PR
            $response = $this->client->request('GET', $url, $this->options($query));
            $files = [...$files, ...array_column($response->toArray(), 'filename')];
            $url = $this->nextPage($response->getHeaders()['link'][0] ?? '');
            $query = [];
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function options(array $query): array
    {
        $token = $this->tokens->token();

        return ['query' => $query] + ('' !== $token ? ['auth_bearer' => $token] : []);
    }

    private function nextPage(string $link): ?string
    {
        return preg_match('#<([^>]+)>;\s*rel="next"#', $link, $m) ? $m[1] : null;
    }
}
