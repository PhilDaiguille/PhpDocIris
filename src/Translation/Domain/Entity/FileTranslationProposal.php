<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

use App\Synchronization\Domain\Entity\FileChange;
use App\Translation\Domain\ValueObject\FileUpdateResult;
use Doctrine\ORM\Mapping as ORM;

/** AI-assisted update of one translated file, waiting for human review before any PR. */
#[ORM\Entity]
class FileTranslationProposal
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: ProposalStatus::class)]
    private ProposalStatus $status = ProposalStatus::Pending;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $originalContent = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $proposedContent = null;

    /** EN file translated from scratch (new files only), shown next to the proposal for review. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $sourceContent = null;

    /** Untouched engine output, to measure how often reviewers have to correct a model. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $generatedContent = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $regionsTotal = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $regionsDone = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $regionsApplied = 0;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $errors = [];

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $engine = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $model = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /** Last EN commit when it was asked for: a later one at sync time makes the proposal stale. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $enHeadRevision;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private FileChange $file,
    ) {
        $this->createdAt = new \DateTimeImmutable();
        $this->enHeadRevision = $file->getEnHeadRevision();
    }

    public function getEnHeadRevision(): ?string
    {
        return $this->enHeadRevision;
    }

    /** A warning found after generation (e.g. stale), shown with the others, added once. */
    public function warn(string $warning): void
    {
        if (!\in_array($warning, $this->errors, true)) {
            $this->errors[] = $warning;
        }
    }

    public function start(string $originalContent, ?string $sourceContent = null): void
    {
        $this->status = ProposalStatus::Running;
        $this->originalContent = $originalContent;
        $this->sourceContent = $sourceContent;
    }

    public function isNewFile(): bool
    {
        return null !== $this->sourceContent;
    }

    public function getSourceContent(): ?string
    {
        return $this->sourceContent;
    }

    public function progress(int $done, int $total): void
    {
        [$this->regionsDone, $this->regionsTotal] = [$done, $total];
    }

    public function complete(FileUpdateResult $result): void
    {
        $this->status = ProposalStatus::Ready;
        $this->proposedContent = $result->content;
        $this->generatedContent = $result->content;
        $this->regionsTotal = $result->regions;
        $this->regionsDone = $result->regions;
        $this->regionsApplied = $result->appliedRegions;
        $this->errors = $result->errors;
        [$this->engine, $this->model] = [$result->engine, $result->model];
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function fail(string $error): void
    {
        $this->status = ProposalStatus::Failed;
        $this->errors[] = $error;
        $this->finishedAt = new \DateTimeImmutable();
    }

    /**
     * Reviewer's hand correction: the AI warnings no longer apply, the validation of the new text does.
     *
     * @param list<string> $errors
     */
    public function edit(string $content, array $errors): void
    {
        if (ProposalStatus::Ready === $this->status) {
            $this->proposedContent = $content;
            $this->errors = $errors;
        }
    }

    public function approve(): void
    {
        if (ProposalStatus::Ready === $this->status) {
            $this->status = ProposalStatus::Approved;
        }
    }

    public function reject(): void
    {
        if (\in_array($this->status, [ProposalStatus::Ready, ProposalStatus::Approved], true)) {
            $this->status = ProposalStatus::Rejected;
        }
    }

    public function isEditedByReviewer(): bool
    {
        return null !== $this->generatedContent && $this->generatedContent !== $this->proposedContent;
    }

    public function hasChanges(): bool
    {
        return null !== $this->proposedContent && $this->proposedContent !== $this->originalContent;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFile(): FileChange
    {
        return $this->file;
    }

    public function getStatus(): ProposalStatus
    {
        return $this->status;
    }

    public function getOriginalContent(): ?string
    {
        return $this->originalContent;
    }

    public function getProposedContent(): ?string
    {
        return $this->proposedContent;
    }

    public function getRegionsTotal(): int
    {
        return $this->regionsTotal;
    }

    public function getRegionsDone(): int
    {
        return $this->regionsDone;
    }

    public function getRegionsApplied(): int
    {
        return $this->regionsApplied;
    }

    /** @return list<string> */
    public function getErrors(): array
    {
        return $this->errors;
    }

    public function getEngine(): ?string
    {
        return $this->engine;
    }

    public function getModel(): ?string
    {
        return $this->model;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }
}
