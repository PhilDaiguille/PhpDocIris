<?php

declare(strict_types=1);

namespace App\PullRequest\Infrastructure\GitHub;

use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Opens a PR from the token owner's fork, through the Git Data API (no clone of the big docs repo):
 * fork → one commit on top of upstream HEAD → branch on the fork → PR to upstream.
 * Uses the acting reviewer's OAuth token (scope public_repo), see GitHubTokenContext.
 */
final readonly class GitHubPullRequestPublisher
{
    public function __construct(
        #[Autowire(service: 'github.client')]
        private HttpClientInterface $client,
        private GitHubTokenContext $tokens,
        #[Autowire(param: 'app.github_fork_poll_delay')]
        private int $forkPollDelaySeconds = 2,
    ) {
    }

    /**
     * @param array<string, string>      $files    path => full new content
     * @param array<string, string|null> $expected path => content the proposal was built on (null = file must not exist yet)
     *
     * @return array{number: int, url: string, head: string}
     */
    public function publish(string $upstream, string $baseBranch, string $branch, array $files, string $commitMessage, string $title, string $body, bool $draft = true, array $expected = []): array
    {
        if ('' === $this->tokens->token()) {
            throw new \LogicException("Aucun jeton GitHub : reconnecte-toi pour autoriser l'app (scope public_repo).");
        }
        if (\in_array($branch, ['main', 'master', $baseBranch], true)) {
            throw new \DomainException('Refus de publier sur la branche par défaut.');
        }

        $login = $this->call('GET', '/user')['login'];
        $fork = $this->ensureFork($upstream);
        $this->syncFork($fork, $baseBranch);

        $baseSha = $this->call('GET', "/repos/{$upstream}/git/ref/heads/{$baseBranch}")['object']['sha'];
        $this->assertUnchanged($upstream, $baseSha, $expected);
        $baseTree = $this->call('GET', "/repos/{$upstream}/git/commits/{$baseSha}")['tree']['sha'];
        $tree = $this->call('POST', "/repos/{$fork}/git/trees", ['base_tree' => $baseTree, 'tree' => array_map(
            static fn (string $path, string $content): array => ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $content],
            array_keys($files), $files,
        )])['sha'];
        $commit = $this->call('POST', "/repos/{$fork}/git/commits", ['message' => $commitMessage, 'tree' => $tree, 'parents' => [$baseSha]])['sha'];

        // Create the branch, or move it if a previous attempt left it there.
        $response = $this->client->request('POST', "/repos/{$fork}/git/refs", $this->options(['ref' => "refs/heads/{$branch}", 'sha' => $commit]));
        if (422 === $response->getStatusCode()) {
            $this->call('PATCH', "/repos/{$fork}/git/refs/heads/{$branch}", ['sha' => $commit, 'force' => true]);
        } else {
            $response->toArray();
        }

        $head = "{$login}:{$branch}";
        $existing = $this->call('GET', "/repos/{$upstream}/pulls?state=open&head=".rawurlencode($head));
        $pr = $existing[0] ?? $this->call('POST', "/repos/{$upstream}/pulls", [
            'title' => $title, 'body' => $body, 'head' => $head, 'base' => $baseBranch, 'maintainer_can_modify' => true, 'draft' => $draft,
        ]);

        return ['number' => $pr['number'], 'url' => $pr['html_url'], 'head' => $head];
    }

    /**
     * We push whole files: if upstream edited one since the AI read it, publishing would silently erase that edit.
     * Read at the base sha (not the branch name: raw.githubusercontent.com caches branches for minutes).
     *
     * @param array<string, string|null> $expected
     */
    private function assertUnchanged(string $upstream, string $baseSha, array $expected): void
    {
        $changed = [];
        foreach ($expected as $path => $content) {
            $response = $this->client->request('GET', "https://raw.githubusercontent.com/{$upstream}/{$baseSha}/{$path}", $this->options());
            $current = 404 === $response->getStatusCode() ? null : $response->getContent();
            if ($current !== $content) {
                $changed[] = $path;
            }
        }
        if ([] !== $changed) {
            throw new \DomainException(\sprintf('Modifié sur %s depuis la génération : %s. Regénère la proposition pour ne pas écraser ces changements.', $upstream, implode(', ', $changed)));
        }
    }

    private function ensureFork(string $upstream): string
    {
        $fork = $this->call('POST', "/repos/{$upstream}/forks", ['default_branch_only' => true])['full_name'];
        // Forking is asynchronous on GitHub's side.
        for ($i = 0; $i < 15; ++$i) {
            if (200 === $this->client->request('GET', "/repos/{$fork}", $this->options())->getStatusCode()) {
                return $fork;
            }
            sleep($this->forkPollDelaySeconds);
        }

        throw new \RuntimeException("Le fork {$fork} n'est pas prêt, réessaie dans une minute.");
    }

    /**
     * The branch is built on upstream HEAD: if the fork lags behind and upstream changed .github/workflows,
     * GitHub refuses it to an OAuth App without the "workflow" scope (404 on git/refs). We don't ask for that
     * scope (it allows editing CI): sync the fork first, and when GitHub refuses that too, let the human click "Sync fork".
     */
    private function syncFork(string $fork, string $branch): void
    {
        $response = $this->client->request('POST', "/repos/{$fork}/merge-upstream", $this->options(['branch' => $branch]));
        $status = $response->getStatusCode();
        if ($status < 300) {
            return;
        }

        $message = (string) ($response->toArray(false)['message'] ?? '');
        throw new \RuntimeException(match (true) {
            str_contains($message, 'workflow') => \sprintf('Ton fork %1$s est en retard et l\'amont a modifié ses workflows GitHub Actions : GitHub interdit à l\'app de les copier. Clique « Sync fork » sur https://github.com/%1$s puis « Réessayer ».', $fork), 409 === $status => \sprintf('Ton fork %1$s a des commits qui divergent de l\'amont : synchronise-le à la main sur https://github.com/%1$s puis « Réessayer ».', $fork), default => \sprintf('Synchronisation du fork %s impossible (HTTP %d) : %s', $fork, $status, $message),
        });
    }

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array<mixed>
     */
    private function call(string $method, string $url, ?array $json = null): array
    {
        return $this->client->request($method, $url, $this->options($json))->toArray();
    }

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array<string, mixed>
     */
    private function options(?array $json = null): array
    {
        return ['auth_bearer' => $this->tokens->token()] + (null !== $json ? ['json' => $json] : []);
    }
}
