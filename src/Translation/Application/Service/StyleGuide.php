<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Translation\Domain\Service\StyleChecker;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/** The target repo's own style guide (php/doc-fr TRADUCTIONS.txt, php/doc-es diccionario.md) applied to proposals. */
final readonly class StyleGuide
{
    private const array FILES = ['TRADUCTIONS.txt', 'diccionario.md'];

    public function __construct(
        private GitHubClient $github,
        private StyleChecker $checker,
        private CacheInterface $cache,
    ) {
    }

    /** @return list<string> */
    public function errors(Project $project, string $path, string $content): array
    {
        return str_ends_with($path, '.xml') ? $this->checker->check($this->guide($project), $content) : [];
    }

    /** @return array<string, string> source term => suggested translation */
    public function vocabulary(Project $project): array
    {
        return $this->checker->vocabulary($this->guide($project));
    }

    /** Every known guide file of the target repo, concatenated; cached 1 h ('' when there is none). */
    private function guide(Project $project): string
    {
        $repository = $project->getTargetRepository();
        $branch = $project->getDefaultBranch();

        return $this->cache->get('style_guide_'.hash('xxh128', $repository.'@'.$branch), function (ItemInterface $item) use ($repository, $branch): string {
            $item->expiresAfter(3600);

            return implode("\n", array_map(fn (string $file): string => $this->github->rawFile($repository, $branch, $file) ?? '', self::FILES));
        });
    }
}
