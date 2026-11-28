<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\Persistence;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\Entity\GlossaryEntry;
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
        $glossary = [];
        foreach ($this->findBy(['project' => $project, 'targetLanguage' => $targetLanguage->value], ['term' => 'ASC']) as $entry) {
            $glossary[$entry->getTerm()] = $entry->getTranslation();
        }

        return $glossary;
    }
}
