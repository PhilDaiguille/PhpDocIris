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

/** The project's style rules (glossary) and their sync with the target repo's guide files. */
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

    /**
     * Mirrors the guide files into the glossary: repo entries are added, updated and removed with the repo;
     * entries added on the site win and are never touched. Returns the number of changes.
     */
    public function sync(Project $project): int
    {
        $language = $project->getTargetLanguage();
        $wanted = []; // "kind|term" => [kind, term, translation, file]
        foreach (self::FILES as $file) {
            $guide = $this->github->rawFile($project->getTargetRepository(), $project->getDefaultBranch(), $file);
            if (null === $guide) {
                continue;
            }
            $parsed = $this->checker->parse($guide);
            foreach ([[GlossaryKind::Term, $parsed['terms']], [GlossaryKind::Forbidden, $parsed['forbidden']]] as [$kind, $entries]) {
                foreach ($entries as $term => $translation) {
                    $term = mb_substr((string) $term, 0, 200);
                    $wanted[$kind->value.'|'.$term] ??= [$kind, $term, mb_substr($translation, 0, 200), $file];
                }
            }
        }

        $changes = 0;
        foreach ($this->entityManager->getRepository(GlossaryEntry::class)->findBy(['project' => $project, 'targetLanguage' => $language]) as $entry) {
            $key = $entry->getKind()->value.'|'.$entry->getTerm();
            $guide = $wanted[$key] ?? null;
            unset($wanted[$key]);
            if (null === $guide) {
                if (null !== $entry->getSource()) { // gone from the repo
                    $this->entityManager->remove($entry);
                    ++$changes;
                }
            } elseif (null !== $entry->getSource() || $entry->getTranslation() === $guide[2]) {
                // repo entry, or a site entry identical to the repo (first manual import): follow the repo
                if ($entry->getSource() !== $guide[3] || $entry->getTranslation() !== $guide[2]) {
                    $entry->syncFrom($guide[3], $guide[2]);
                    ++$changes;
                }
            }
        }
        foreach ($wanted as [$kind, $term, $translation, $file]) {
            $this->entityManager->persist(new GlossaryEntry($project, $language, $term, $translation, $kind, $file));
            ++$changes;
        }
        $this->entityManager->flush();

        return $changes;
    }
}
