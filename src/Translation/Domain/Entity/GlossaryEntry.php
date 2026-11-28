<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

use App\Repository\Domain\Entity\Project;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['project_id', 'target_language', 'kind', 'term'])]
#[UniqueEntity(fields: ['project', 'targetLanguage', 'kind', 'term'], message: 'Ce terme est déjà dans le glossaire.')]
class GlossaryEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Project $project,
        #[ORM\Column(length: 10)]
        private string $targetLanguage,
        #[ORM\Column(length: 200)]
        #[Assert\NotBlank]
        private string $term,
        #[ORM\Column(length: 200)]
        #[Assert\NotBlank]
        private string $translation,
        #[ORM\Column(length: 20, enumType: GlossaryKind::class, options: ['default' => 'term'])]
        private GlossaryKind $kind = GlossaryKind::Term,
        // Guide file of the target repo it is synced from (TRADUCTIONS.txt…); null = added on the site, never touched by the sync.
        #[ORM\Column(length: 50, nullable: true)]
        private ?string $source = null,
    ) {
    }

    public function syncFrom(string $source, string $translation): void
    {
        [$this->source, $this->translation] = [$source, $translation];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getTargetLanguage(): string
    {
        return $this->targetLanguage;
    }

    public function getTerm(): string
    {
        return $this->term;
    }

    public function getTranslation(): string
    {
        return $this->translation;
    }

    public function getKind(): GlossaryKind
    {
        return $this->kind;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }
}
