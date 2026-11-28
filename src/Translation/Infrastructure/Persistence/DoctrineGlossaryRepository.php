<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\Persistence;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\Entity\GlossaryEntry;
use App\Translation\Domain\Entity\GlossaryKind;
use App\Translation\Domain\Repository\GlossaryRepositoryInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** @extends ServiceEntityRepository<GlossaryEntry> */
#[AsAlias(GlossaryRepositoryInterface::class)]
final class DoctrineGlossaryRepository extends ServiceEntityRepository implements GlossaryRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GlossaryEntry::class);
    }

    public function glossaryFor(Project $project, LanguageCode $targetLanguage): array
    {
        return $this->map($project, $targetLanguage, GlossaryKind::Term);
    }

    public function forbiddenFor(Project $project, LanguageCode $targetLanguage): array
    {
        return $this->map($project, $targetLanguage, GlossaryKind::Forbidden);
    }

    /** @return array<string, string> */
    private function map(Project $project, LanguageCode $targetLanguage, GlossaryKind $kind): array
    {
        $map = [];
        foreach ($this->findBy(['project' => $project, 'targetLanguage' => $targetLanguage->value, 'kind' => $kind], ['term' => 'ASC']) as $entry) {
            $map[$entry->getTerm()] = $entry->getTranslation();
        }

        return $map;
    }
}
