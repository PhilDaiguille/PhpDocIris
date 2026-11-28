<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

use App\Repository\Domain\Entity\Project;
use App\Translation\Domain\ValueObject\SourceHash;
use App\Translation\Domain\ValueObject\TranslationRequest;
use App\Translation\Domain\ValueObject\TranslationResult;
use Doctrine\ORM\Mapping as ORM;

/** A translated segment. Same (project, target language, source hash) ⇒ reuse instead of calling the model again. */
#[ORM\Entity(repositoryClass: \App\Translation\Infrastructure\Persistence\DoctrineTranslationRepository::class)]
#[ORM\UniqueConstraint(columns: ['project_id', 'target_language', 'source_hash'])]
class Translation
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: TranslationStatus::class)]
    private TranslationStatus $status = TranslationStatus::Proposed;

    #[ORM\Column]
    private \DateTimeImmutable $generatedAt;

    private function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Project $project,
        #[ORM\Column(length: 500)]
        private string $filePath,
        #[ORM\Column(type: 'text')]
        private string $sourceText,
        #[ORM\Column(type: 'text')]
        private string $targetText,
        #[ORM\Column(length: 10)]
        private string $sourceLanguage,
        #[ORM\Column(length: 10)]
        private string $targetLanguage,
        #[ORM\Column(length: 64)]
        private string $sourceHash,
        #[ORM\Column(length: 100)]
        private string $engine,
        #[ORM\Column(length: 100)]
        private string $model,
    ) {
        $this->generatedAt = new \DateTimeImmutable();
    }

    public static function propose(Project $project, string $filePath, TranslationRequest $request, TranslationResult $result): self
    {
        return new self(
            $project,
            $filePath,
            $request->text,
            $result->text,
            (string) $request->sourceLanguage,
            (string) $request->targetLanguage,
            (string) $request->sourceHash(),
            $result->engine,
            $result->model,
        );
    }

    public function approve(): void
    {
        $this->status = TranslationStatus::Approved;
    }

    public function reject(): void
    {
        $this->status = TranslationStatus::Rejected;
    }

    public function isUpToDateWith(string $sourceText): bool
    {
        return $this->sourceHash === SourceHash::fromText($sourceText)->value;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getFilePath(): string
    {
        return $this->filePath;
    }

    public function getSourceText(): string
    {
        return $this->sourceText;
    }

    public function getTargetText(): string
    {
        return $this->targetText;
    }

    public function getSourceLanguage(): string
    {
        return $this->sourceLanguage;
    }

    public function getTargetLanguage(): string
    {
        return $this->targetLanguage;
    }

    public function getSourceHash(): string
    {
        return $this->sourceHash;
    }

    public function getEngine(): string
    {
        return $this->engine;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getStatus(): TranslationStatus
    {
        return $this->status;
    }

    public function getGeneratedAt(): \DateTimeImmutable
    {
        return $this->generatedAt;
    }
}
