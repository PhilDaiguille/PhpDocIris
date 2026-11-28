<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\PullRequest\Application\Service\PullRequestStateRefresher;
use App\PullRequest\Domain\Entity\PullRequest;
use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Synchronization\Application\Command\ImportIssues;
use App\Synchronization\Application\Command\ImportIssuesHandler;
use App\Synchronization\Application\Service\RelatedPullRequestFinder;
use App\Synchronization\Application\Service\RevisionChecker;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Synchronization\Domain\Service\SyncIssueBodyParser;
use App\Synchronization\Infrastructure\Diff\LineDiffer;
use App\Translation\Application\Service\IssueUpdateStarter;
use App\Translation\Domain\Entity\FileTranslationProposal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class ImportIssuesHandlerTest extends KernelTestCase
{
    /** @var list<string> */
    private array $requested = [];

    /** @var list<string> */
    private array $auth = [];

    private bool $withPullRequests = true;

    public function testIssuesNoLongerOpenOnGitHubAreMarkedClosedAndReopenedWhenTheyComeBack(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $gone = new SynchronizationIssue($project, 1500, 'Closed meanwhile', 'https://github.com/php/doc-es/issues/1500');
        $manual = new SynchronizationIssue($project, null, '[Sync EN] features/http-auth.xml', 'https://github.com/php/doc-en/blob/master/features/http-auth.xml');
        $back = new SynchronizationIssue($project, 1647, 'Reopened', 'https://github.com/php/doc-es/issues/1647');
        $back->markOpen(false);

        $published = new SynchronizationIssue($project, null, '[Sync EN] features/http-auth.xml', 'https://github.com/php/doc-en/blob/master/features/http-auth.xml');
        $published->setStatus('published');

        $ours = new PullRequest($published, 'sync/es-features-http-auth');
        $ours->markOpened(1698, 'https://github.com/php/doc-es/pull/1698');
        array_map($em->persist(...), [$project, $gone, $manual, $back, $published, $ours]);
        $em->flush();

        $tokens = new GitHubTokenContext();
        $github = new GitHubClient($this->fakeGitHub(), $tokens);
        $handler = new ImportIssuesHandler($em, $github, new SyncIssueBodyParser(), new RevisionChecker($github, new RevisionHeaderParser(), new LineDiffer(), new ArrayAdapter()), new RelatedPullRequestFinder($github), new LockFactory(new InMemoryStore()), $tokens, self::getContainer()->get(GitHubCredentials::class), $this->refresher($em, $github), self::getContainer()->get(IssueUpdateStarter::class));
        $handler(new ImportIssues((int) $project->getId()));

        $em->clear();
        $repository = $em->getRepository(SynchronizationIssue::class);
        self::assertTrue($repository->find($gone->getId())?->isClosed(), 'Missing from the open issues ⇒ closed on GitHub.');
        self::assertFalse($repository->find($manual->getId())?->isClosed(), 'Manual work has no GitHub issue to follow.');
        self::assertFalse($repository->find($back->getId())?->isClosed(), 'Open again on GitHub ⇒ open again here.');
        self::assertSame('merged', $repository->find($published->getId())?->getStatus(), 'Our PR merged on GitHub ⇒ the work is done.');
    }

    public function testItImportsSyncIssuesWithFilesAndLinkedPullRequestsWithoutDuplicates(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $em->persist($project);
        $em->flush();

        self::getContainer()->get(GitHubCredentials::class)->store('octocat', 'user-token', 'read:user,public_repo');
        $tokens = new GitHubTokenContext('fallback-token');
        $github = new GitHubClient($this->fakeGitHub(), $tokens);
        $handler = new ImportIssuesHandler($em, $github, new SyncIssueBodyParser(), new RevisionChecker($github, new RevisionHeaderParser(), new LineDiffer(), new ArrayAdapter()), new RelatedPullRequestFinder($github), new LockFactory(new InMemoryStore()), $tokens, self::getContainer()->get(GitHubCredentials::class), $this->refresher($em, $github), self::getContainer()->get(IssueUpdateStarter::class));

        self::assertSame(['created' => 2, 'updated' => 0], $handler(new ImportIssues((int) $project->getId(), 'octocat')));
        self::assertSame(['Authorization: Bearer user-token'], array_values(array_unique($this->auth)), "Every call made with the clicking reviewer's token");
        self::assertSame('fallback-token', $tokens->token(), 'Acting token cleared after the job');
        self::assertSame(['created' => 0, 'updated' => 2], $handler(new ImportIssues((int) $project->getId())), 'Re-import must not duplicate issues.');

        $em->clear();
        $issues = $em->getRepository(SynchronizationIssue::class)->findBy([], ['githubNumber' => 'ASC']);
        self::assertCount(2, $issues, 'The pull request returned by the issues endpoint must be ignored.');

        [$covered, $free] = $issues;
        self::assertSame(1647, $covered->getGithubNumber());
        self::assertSame('9dced3f1c003674afe3342b51e8ca23fde0dddb0', $covered->getSourceCommit());
        self::assertSame('reference/image/functions/imagebmp.xml', $covered->getFileChanges()->first()->getPath());
        self::assertTrue($covered->hasActivePullRequest());
        self::assertSame([['number' => 1648, 'url' => 'https://github.com/php/doc-es/pull/1648', 'state' => 'open', 'repository' => 'php/doc-es', 'reason' => 'mention']], $covered->getLinkedPullRequests());
        $file = $covered->getFileChanges()->first();
        self::assertSame(FileRevisionStatus::Outdated, $file->getRevisionStatus());
        self::assertSame('aaaaaaa', $file->getEnRevision());
        self::assertSame('PhilDaiguille', $file->getMaintainer());
        self::assertSame([1, 1], [$file->getLinesAdded(), $file->getLinesRemoved()]);
        self::assertTrue($file->needsTranslation());

        self::assertSame(1657, $free->getGithubNumber());
        self::assertSame('closed', $free->getLinkedPullRequests()[0]['state']);
        self::assertSame(['number' => 1491, 'url' => 'https://github.com/php/doc-es/pull/1491', 'state' => 'open', 'repository' => 'php/doc-es', 'reason' => 'same_file'], $free->getLinkedPullRequests()[1], 'An open PR touching the same file is related even without mentioning the issue.');
        self::assertTrue($free->hasActivePullRequest());
        self::assertSame(FileRevisionStatus::Untranslated, $free->getFileChanges()->first()->getRevisionStatus());

        self::assertContains('GET https://api.github.com/repos/php/doc-es/issues?state=open&per_page=100&labels=sync-en', $this->requested);
    }

    public function testAutonomousModeGeneratesOnlyNewUpdateIssues(): void
    {
        $this->withPullRequests = false;
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $project->setAutoGenerate(true);

        $em->persist($project);
        $em->flush();

        $tokens = new GitHubTokenContext('fallback-token');
        $github = new GitHubClient($this->fakeGitHub(), $tokens);
        $handler = new ImportIssuesHandler($em, $github, new SyncIssueBodyParser(), new RevisionChecker($github, new RevisionHeaderParser(), new LineDiffer(), new ArrayAdapter()), new RelatedPullRequestFinder($github), new LockFactory(new InMemoryStore()), $tokens, self::getContainer()->get(GitHubCredentials::class), $this->refresher($em, $github), self::getContainer()->get(IssueUpdateStarter::class));

        $handler(new ImportIssues((int) $project->getId()));

        $proposals = $em->getRepository(FileTranslationProposal::class)->findAll();
        self::assertCount(1, $proposals, 'Only the update issue is generated, the new file waits for a human Maintainer');
        self::assertSame('reference/image/functions/imagebmp.xml', $proposals[0]->getFile()->getPath());

        $handler(new ImportIssues((int) $project->getId()));
        self::assertCount(1, $em->getRepository(FileTranslationProposal::class)->findAll(), 'Not regenerated at the next sync');
    }

    public function testAMessageQueuedBeforeActingLoginExistedStillRuns(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $em->persist($project);
        $em->flush();

        $tokens = new GitHubTokenContext('fallback-token');
        $github = new GitHubClient($this->fakeGitHub(), $tokens);
        $handler = new ImportIssuesHandler($em, $github, new SyncIssueBodyParser(), new RevisionChecker($github, new RevisionHeaderParser(), new LineDiffer(), new ArrayAdapter()), new RelatedPullRequestFinder($github), new LockFactory(new InMemoryStore()), $tokens, self::getContainer()->get(GitHubCredentials::class), $this->refresher($em, $github), self::getContainer()->get(IssueUpdateStarter::class));
        // what the Doctrine transport gives back for a message serialized by the old class (projectId only)
        $old = unserialize(\sprintf('O:%d:"%s":1:{s:9:"projectId";i:%d;}', \strlen(ImportIssues::class), ImportIssues::class, $project->getId()));

        self::assertSame(['created' => 2, 'updated' => 0], $handler($old));
    }

    public function testAnExhaustedQuotaIsRecordedOnTheProjectAndNotRetried(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $em->persist($project);
        $em->flush();

        $http = new MockHttpClient(new MockResponse('{"message":"API rate limit exceeded"}', [
            'http_code' => 403,
            'response_headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => (string) mktime(13, 37, 0)],
        ]), 'https://api.github.com');
        $github = new GitHubClient($http, new GitHubTokenContext(''));
        $handler = new ImportIssuesHandler($em, $github, new SyncIssueBodyParser(), new RevisionChecker($github, new RevisionHeaderParser(), new LineDiffer(), new ArrayAdapter()), new RelatedPullRequestFinder($github), new LockFactory(new InMemoryStore()), new GitHubTokenContext(), self::getContainer()->get(GitHubCredentials::class), $this->refresher($em, $github), self::getContainer()->get(IssueUpdateStarter::class));

        try {
            $handler(new ImportIssues((int) $project->getId()));
            self::fail('Expected an unrecoverable error');
        } catch (UnrecoverableMessageHandlingException $unrecoverableMessageHandlingException) {
            self::assertStringContainsString('Quota GitHub épuisé (réinitialisé à 13:37)', $unrecoverableMessageHandlingException->getMessage());
        }

        $project = $em->find(Project::class, $project->getId());
        self::assertStringContainsString('GITHUB_TOKEN', (string) $project->getLastSyncError());
        self::assertNotNull($project->getLastSyncAt());
    }

    private function refresher(EntityManagerInterface $em, GitHubClient $github): PullRequestStateRefresher
    {
        return new PullRequestStateRefresher($github, $em, self::getContainer()->get('state_machine.synchronization_issue'), new NullLogger());
    }

    private function fakeGitHub(): MockHttpClient
    {
        $issues = [
            ['number' => 1648, 'title' => '[Sync-En] several files', 'html_url' => 'https://github.com/php/doc-es/pull/1648', 'body' => '', 'pull_request' => ['url' => 'x']],
            ['number' => 1647, 'title' => '[Sync EN] imagebmp()', 'html_url' => 'https://github.com/php/doc-es/issues/1647',
                'body' => "Commit: `https://github.com/php/doc-en/commit/9dced3f1c003674afe3342b51e8ca23fde0dddb0`\nPR: `https://github.com/php/doc-en/pull/6117`\n\n**Archivos ES a actualizar**\n- `reference/image/functions/imagebmp.xml`\n"],
            ['number' => 1657, 'title' => '[Sync EN] redirects', 'html_url' => 'https://github.com/php/doc-es/issues/1657',
                'body' => "**Nuevos archivos EN (aún no traducidos)**\n- `redirects.xml`\n"],
        ];
        $pr = static fn (int $n, string $state, ?string $mergedAt): array => ['event' => 'cross-referenced', 'source' => ['issue' => [
            'number' => $n, 'html_url' => "https://github.com/php/doc-es/pull/{$n}", 'state' => $state,
            'pull_request' => ['merged_at' => $mergedAt], 'repository' => ['full_name' => 'php/doc-es'],
        ]]];

        return new MockHttpClient(function (string $method, string $url, array $options) use ($issues, $pr): JsonMockResponse|MockResponse {
            $this->requested[] = "{$method} {$url}";
            foreach ($options['headers'] ?? [] as $header) {
                if (str_starts_with($header, 'Authorization:')) {
                    $this->auth[] = $header;
                }
            }

            return match (true) {
                !$this->withPullRequests && (str_contains($url, '/timeline') || str_contains($url, '/repos/php/doc-es/pulls')) => new JsonMockResponse([]),
                str_ends_with($url, '/pulls/1698') => new JsonMockResponse(['state' => 'closed', 'merged_at' => '2026-11-28T17:00:00Z']),
                str_contains($url, '/pulls/1491/files') => new JsonMockResponse([['filename' => 'redirects.xml'], ['filename' => 'other.xml']]),
                str_contains($url, '/repos/php/doc-es/pulls') => new JsonMockResponse([['number' => 1491, 'html_url' => 'https://github.com/php/doc-es/pull/1491']]),
                str_contains($url, '/repos/php/doc-en/commits') => new JsonMockResponse([['sha' => 'bbbbbbbbbb']]),
                str_contains($url, 'raw.githubusercontent.com/php/doc-es/master/redirects.xml') => new MockResponse('', ['http_code' => 404]),
                str_contains($url, 'raw.githubusercontent.com/php/doc-es/master/') => new MockResponse("<!-- EN-Revision: aaaaaaa Maintainer: PhilDaiguille Status: ready -->\n"),
                str_contains($url, 'raw.githubusercontent.com/php/doc-en/aaaaaaa/') => new MockResponse("bit depth\n"),
                str_contains($url, 'raw.githubusercontent.com/php/doc-en/bbbbbbbbbb/') => new MockResponse("bit depth (1, 4, 8, 24)\n"),
                str_contains($url, '/issues/1647/timeline') => new JsonMockResponse([['event' => 'labeled'], $pr(1648, 'open', null)]),
                str_contains($url, '/issues/1657/timeline') => new JsonMockResponse([$pr(1660, 'closed', null)]),
                str_contains($url, '/repos/php/doc-es/issues') => new JsonMockResponse($issues),
                default => throw new \LogicException("Unexpected request {$url}"),
            };
        }, 'https://api.github.com');
    }
}
