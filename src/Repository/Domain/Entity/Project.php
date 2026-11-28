<?php

declare(strict_types=1);

namespace App\Repository\Domain\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/** A documentation pair: source repository (e.g. php/doc-en) → translated repository (e.g. php/doc-es). */
#[ORM\Entity]
#[UniqueEntity(fields: ['targetRepository'])]
class Project
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastSyncError = null;

    /** Generate AI updates at each sync for new "update" issues (a human still approves every PR). */
    #[ORM\Column(options: ['default' => false])]
    private bool $autoGenerate = false;

    public function __construct(
        #[ORM\Column(length: 100)]
        #[Assert\NotBlank]
        private string $name,
        #[ORM\Column(length: 200)]
        #[Assert\Regex('#^[\w.-]+/[\w.-]+$#')]
        private string $sourceRepository,
        #[ORM\Column(length: 200, unique: true)]
        #[Assert\Regex('#^[\w.-]+/[\w.-]+$#')]
        private string $targetRepository,
        #[ORM\Column(length: 10)]
        private string $sourceLanguage,
        #[ORM\Column(length: 10)]
        private string $targetLanguage,
        #[ORM\Column(length: 100)]
        private string $defaultBranch = 'master',
        /** Only issues with this label are imported (null = all open issues). */
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $issueLabel = 'sync-en',
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSourceRepository(): string
    {
        return $this->sourceRepository;
    }

    public function getTargetRepository(): string
    {
        return $this->targetRepository;
    }

    public function getSourceLanguage(): string
    {
        return $this->sourceLanguage;
    }

    public function getTargetLanguage(): string
    {
        return $this->targetLanguage;
    }

    public function recordSync(?string $error): void
    {
        $this->lastSyncAt = new \DateTimeImmutable();
        $this->lastSyncError = $error;
    }

    public function getLastSyncAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncAt;
    }

    public function getLastSyncError(): ?string
    {
        return $this->lastSyncError;
    }

    public function getIssueLabel(): ?string
    {
        return $this->issueLabel;
    }

    public function getDefaultBranch(): string
    {
        return $this->defaultBranch;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isAutoGenerate(): bool
    {
        return $this->autoGenerate;
    }

    public function setAutoGenerate(bool $autoGenerate): void
    {
        $this->autoGenerate = $autoGenerate;
    }
}
