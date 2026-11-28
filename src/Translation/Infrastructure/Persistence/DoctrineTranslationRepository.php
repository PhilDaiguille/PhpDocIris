<?php

declare(strict_types=1);

namespace App\Translation\Infrastructure\Persistence;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\Entity\GlossaryEntry;
use App\Translation\Domain\Entity\Translation;
use App\Translation\Domain\Entity\TranslationStatus;
use App\Translation\Domain\Repository\TranslationRepositoryInterface;
use App\Translation\Domain\ValueObject\LanguageCode;
use App\Translation\Domain\ValueObject\SourceHash;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** @extends ServiceEntityRepository<Translation> */
#[AsAlias(TranslationRepositoryInterface::class)]
final class DoctrineTranslationRepository extends ServiceEntityRepository implements TranslationRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Translation::class);
    }

    public function findReusable(Project $project, LanguageCode $targetLanguage, SourceHash $hash): ?Translation
    {
        return $this->createQueryBuilder('t')
            ->where('t.project = :project AND t.targetLanguage = :lang AND t.sourceHash = :hash AND t.status != :rejected')
            ->setParameter('project', $project)
            ->setParameter('lang', $targetLanguage->value)
            ->setParameter('hash', $hash->value)
            ->setParameter('rejected', TranslationStatus::Rejected)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function glossaryFor(Project $project, LanguageCode $targetLanguage): array
    {
        $entries = $this->getEntityManager()->getRepository(GlossaryEntry::class)
            ->findBy(['project' => $project, 'targetLanguage' => $targetLanguage->value]);

        $glossary = [];
        foreach ($entries as $entry) {
            $glossary[$entry->getTerm()] = $entry->getTranslation();
        }

        return $glossary;
    }

    public function save(Translation $translation): void
    {
        $this->getEntityManager()->persist($translation);
        $this->getEntityManager()->flush();
    }
}
