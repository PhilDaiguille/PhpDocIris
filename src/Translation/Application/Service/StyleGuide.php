<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Translation\Domain\Service\StyleChecker;

/** The target repo's own style rules (php/doc-fr: TRADUCTIONS.txt, checked by its CI) applied to a proposal. */
final readonly class StyleGuide
{
    public function __construct(
        private GitHubClient $github,
        private StyleChecker $checker,
    ) {
    }

    /** @return list<string> */
    public function errors(Project $project, string $path, string $content): array
    {
        if (!str_ends_with($path, '.xml')) {
            return [];
        }
        $rules = $this->github->rawFile($project->getTargetRepository(), $project->getDefaultBranch(), 'TRADUCTIONS.txt');

        return null === $rules ? [] : $this->checker->check($rules, $content);
    }
}
