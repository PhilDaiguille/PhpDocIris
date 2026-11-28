<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Synchronization\Application\Service\RevisionChecker;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Synchronization\Infrastructure\Diff\LineDiffer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RevisionCheckerTest extends TestCase
{
    private const string OLD = 'cd4180557a185469a64a7eb26f7be98d0a5f1ebb';

    private const string HEAD = '5e6ca803fc284739a7b1e7fba58b6b8466d5006f';

    /** @return iterable<string, array{?string, ?string, FileRevisionStatus, int, int}> */
    public static function cases(): iterable
    {
        $header = static fn (string $sha): string => "<?xml version=\"1.0\"?>\n<!-- EN-Revision: {$sha} Maintainer: PhilDaiguille Status: ready -->\n<sect1/>";

        yield 'outdated' => [$header(self::OLD), self::HEAD, FileRevisionStatus::Outdated, 1, 1];
        yield 'up to date' => [$header(self::HEAD), self::HEAD, FileRevisionStatus::UpToDate, 0, 0];
        yield 'untranslated' => [null, self::HEAD, FileRevisionStatus::Untranslated, 3, 0];
        yield 'no header' => ['<sect1/>', self::HEAD, FileRevisionStatus::NoRevision, 0, 0];
        yield 'marked do not translate' => [null, 'dnt', FileRevisionStatus::DoNotTranslate, 0, 0];
        yield 'deleted in EN' => [$header(self::OLD), null, FileRevisionStatus::SourceMissing, 0, 0];
    }

    #[DataProvider('cases')]
    public function testItComparesTheTranslationRevisionWithTheLatestEnCommit(?string $esFile, ?string $enHead, FileRevisionStatus $expected, int $added, int $removed): void
    {
        $http = new MockHttpClient(static fn (string $method, string $url): JsonMockResponse|\Symfony\Component\HttpClient\Response\MockResponse => match (true) {
            str_contains($url, '/repos/php/doc-en/commits') => new JsonMockResponse(null === $enHead ? [] : [['sha' => $enHead]]),
            str_contains($url, 'raw.githubusercontent.com/php/doc-es/master/') => null === $esFile ? new MockResponse('', ['http_code' => 404]) : new MockResponse($esFile),
            str_contains($url, 'raw.githubusercontent.com/php/doc-en/'.self::OLD) => new MockResponse("a\nuser name\nb\n"),
            str_contains($url, 'raw.githubusercontent.com/php/doc-en/'.self::HEAD) => new MockResponse("a\nusername\nb\n"),
            str_contains($url, 'raw.githubusercontent.com/php/doc-en/dnt') => new MockResponse("<?xml version=\"1.0\"?>\n<?do-not-translate?>\n<redirects/>\n"),
            default => throw new \LogicException("Unexpected {$url}"),
        }, 'https://api.github.com');
        $checker = new RevisionChecker(new GitHubClient($http, new GitHubTokenContext('')), new RevisionHeaderParser(), new LineDiffer(), new ArrayAdapter());

        $check = $checker->check(new Project('p', 'php/doc-en', 'php/doc-es', 'en', 'es'), 'features/http-auth.xml');

        self::assertSame($expected, $check->status);
        self::assertSame([$added, $removed], [$check->linesAdded, $check->linesRemoved]);
        self::assertSame($expected->needsWork(), \in_array($expected, [FileRevisionStatus::Outdated, FileRevisionStatus::Untranslated, FileRevisionStatus::NoRevision], true));
    }
}
