<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Entity;

use App\Synchronization\Domain\ValueObject\RevisionCheck;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class FileChange
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** null = not analyzed yet */
    #[ORM\Column(nullable: true)]
    private ?bool $needsTranslation = null;

    #[ORM\Column(length: 20, nullable: true, enumType: FileRevisionStatus::class)]
    private ?FileRevisionStatus $revisionStatus = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $enRevision = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $enHeadRevision = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $maintainer = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $linesAdded = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $linesRemoved = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $checkedAt = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'fileChanges'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private SynchronizationIssue $issue,
        #[ORM\Column(length: 500)]
        private string $path,
        #[ORM\Column(length: 20, enumType: FileChangeType::class)]
        private FileChangeType $type,
    ) {
    }

    public function recordRevisionCheck(RevisionCheck $check): void
    {
        $this->revisionStatus = $check->status;
        $this->enRevision = $check->enRevision;
        $this->enHeadRevision = $check->enHeadRevision;
        $this->maintainer = $check->maintainer;
        $this->linesAdded = $check->linesAdded;
        $this->linesRemoved = $check->linesRemoved;
        $this->needsTranslation = $check->status->needsWork();
        $this->checkedAt = new \DateTimeImmutable();
    }

    public function getRevisionStatus(): ?FileRevisionStatus
    {
        return $this->revisionStatus;
    }

    public function getEnRevision(): ?string
    {
        return $this->enRevision;
    }

    public function getEnHeadRevision(): ?string
    {
        return $this->enHeadRevision;
    }

    public function getMaintainer(): ?string
    {
        return $this->maintainer;
    }

    public function getLinesAdded(): int
    {
        return $this->linesAdded;
    }

    public function getLinesRemoved(): int
    {
        return $this->linesRemoved;
    }

    public function getCheckedAt(): ?\DateTimeImmutable
    {
        return $this->checkedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIssue(): SynchronizationIssue
    {
        return $this->issue;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getType(): FileChangeType
    {
        return $this->type;
    }

    public function needsTranslation(): ?bool
    {
        return $this->needsTranslation;
    }

    public function markNeedsTranslation(bool $needs): void
    {
        $this->needsTranslation = $needs;
    }
}
