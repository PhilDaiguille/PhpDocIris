<?php

declare(strict_types=1);

namespace App\Translation\Application\Service;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Translation\Domain\Entity\GlossaryEntry;
use App\Translation\Domain\Entity\GlossaryKind;
use App\Translation\Domain\Repository\GlossaryRepositoryInterface;
use App\Translation\Domain\Service\StyleChecker;
use App\Translation\Domain\ValueObject\LanguageCode;
use Doctrine\ORM\EntityManagerInterface;

/** The project's style rules (glossary, edited on the site) and their import from the target repo's guide. */
final readonly class StyleGuide
{
    /** Known guide files: php/doc-fr (checked by its CI), php/doc-es. */
    public const array FILES = ['TRADUCTIONS.txt', 'diccionario.md'];

    public function __construct(
        private GitHubClient $github,
        private StyleChecker $checker,
        private GlossaryRepositoryInterface $glossary,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<string> */
    public function errors(Project $project, string $path, string $content): array
    {
        return str_ends_with($path, '.xml')
            ? $this->checker->check($this->glossary->forbiddenFor($project, new LanguageCode($project->getTargetLanguage())), $content)
            : [];
    }

    /** Adds the guide's entries the project doesn't have yet (site edits are never overwritten); returns how many. */
    public function import(Project $project): int
    {
        $language = new LanguageCode($project->getTargetLanguage());
        $guide = implode("\n", array_map(
            fn (string $file): string => $this->github->rawFile($project->getTargetRepository(), $project->getDefaultBranch(), $file) ?? '',
            self::FILES,
        ));
        $parsed = $this->checker->parse($guide);

        $added = 0;
        foreach ([GlossaryKind::Term->value => $parsed['terms'], GlossaryKind::Forbidden->value => $parsed['forbidden']] as $kind => $entries) {
            $kind = GlossaryKind::from($kind);
            $existing = GlossaryKind::Term === $kind ? $this->glossary->glossaryFor($project, $language) : $this->glossary->forbiddenFor($project, $language);
            foreach (array_diff_key($entries, $existing) as $term => $translation) {
                $this->entityManager->persist(new GlossaryEntry($project, $language->value, mb_substr((string) $term, 0, 200), mb_substr($translation, 0, 200), $kind));
                ++$added;
            }
        }
        $this->entityManager->flush();

        return $added;
    }
}
