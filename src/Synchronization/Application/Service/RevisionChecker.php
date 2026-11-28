<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Service;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Synchronization\Domain\ValueObject\FileDiff;
use App\Synchronization\Domain\ValueObject\RevisionCheck;
use App\Synchronization\Infrastructure\Diff\LineDiffer;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * revcheck-like comparison of one file: which EN revision the translation is based on,
 * the latest EN revision, and the EN diff between the two.
 */
final readonly class RevisionChecker
{
    public function __construct(
        private GitHubClient $github,
        private RevisionHeaderParser $headers,
        private LineDiffer $differ,
        private CacheInterface $cache,
    ) {
    }

    public function check(Project $project, string $path): RevisionCheck
    {
        $branch = $project->getDefaultBranch();
        $enHead = $this->github->lastCommitSha($project->getSourceRepository(), $path, $branch);
        if (null === $enHead) {
            return new RevisionCheck(FileRevisionStatus::SourceMissing);
        }

        $translated = $this->github->rawFile($project->getTargetRepository(), $branch, $path);
        if (null === $translated) {
            $source = (string) $this->github->rawFile($project->getSourceRepository(), $enHead, $path);
            if (str_contains($source, '<?do-not-translate?>')) {
                return new RevisionCheck(FileRevisionStatus::DoNotTranslate, enHeadRevision: $enHead);
            }

            // linesAdded = size of the work, like revcheck's kB column
            return new RevisionCheck(FileRevisionStatus::Untranslated, enHeadRevision: $enHead, linesAdded: substr_count($source, "\n"));
        }

        $header = $this->headers->parse($translated);
        if (null === $header || null === $header['enRevision']) {
            return new RevisionCheck(FileRevisionStatus::NoRevision, enHeadRevision: $enHead, maintainer: $header['maintainer'] ?? null);
        }

        if (str_starts_with($enHead, $header['enRevision'])) {
            return new RevisionCheck(FileRevisionStatus::UpToDate, $header['enRevision'], $enHead, $header['maintainer']);
        }

        $diff = $this->diff($project, $path, $header['enRevision'], $enHead);

        return new RevisionCheck(FileRevisionStatus::Outdated, $header['enRevision'], $enHead, $header['maintainer'], $diff->added, $diff->removed);
    }

    /** EN changes since the revision the translation is based on. Immutable for a sha pair, so cached for long. */
    public function diff(Project $project, string $path, string $fromSha, string $toSha): FileDiff
    {
        $key = 'en_diff_'.sha1($project->getSourceRepository().$path.$fromSha.$toSha);

        return $this->cache->get($key, function () use ($project, $path, $fromSha, $toSha): FileDiff {
            $repository = $project->getSourceRepository();

            return $this->differ->diff(
                $this->github->rawFile($repository, $fromSha, $path) ?? '',
                $this->github->rawFile($repository, $toSha, $path) ?? '',
            );
        });
    }
}
