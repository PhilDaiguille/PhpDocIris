<?php

declare(strict_types=1);

namespace App\Synchronization\Domain\Entity;

use App\Repository\Domain\Entity\Project;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** A GitHub issue asking to sync the translation with source commits. Status is driven by the "synchronization_issue" workflow. */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['project_id', 'github_number'])]
class SynchronizationIssue
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 30)]
    private string $status = 'detected';

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $sourceCommit = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $sourcePullRequestUrl = null;

    /**
     * PRs on GitHub that already reference this issue (refreshed at each import).
     *
     * @var list<array{number: int, url: string, state: string, repository: string, reason?: string}>
     */
    #[ORM\Column(type: 'json')]
    private array $linkedPullRequests = [];

    #[ORM\Column]
    private \DateTimeImmutable $detectedAt;

    /** Set when the GitHub issue is no longer open (closed by our merged PR or by hand); hidden from the lists. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    // EAGER: lists call getKind() on every issue; Doctrine loads all their files in one batched IN query instead of one per issue
    /** @var Collection<int, FileChange> */
    #[ORM\OneToMany(targetEntity: FileChange::class, mappedBy: 'issue', cascade: ['persist'], fetch: 'EAGER', orphanRemoval: true)]
    private Collection $fileChanges;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private Project $project,
        /** null = manual work started from a revcheck file, no GitHub issue */
        #[ORM\Column(nullable: true)]
        private ?int $githubNumber,
        #[ORM\Column(length: 255)]
        private string $title,
        #[ORM\Column(length: 255)]
        private string $url,
    ) {
        $this->detectedAt = new \DateTimeImmutable();
        $this->fileChanges = new ArrayCollection();
    }

    public function addFileChange(string $path, FileChangeType $type): FileChange
    {
        $change = new FileChange($this, $path, $type);
        $this->fileChanges->add($change);

        return $change;
    }

    /** Derived from the files: revcheck status when checked, else the section of the bot's issue body. */
    public function getKind(): IssueKind
    {
        $new = false;
        $update = false;
        foreach ($this->fileChanges as $file) {
            match ($file->getRevisionStatus()) {
                FileRevisionStatus::Untranslated => $new = true,
                FileRevisionStatus::Outdated, FileRevisionStatus::NoRevision => $update = true,
                FileRevisionStatus::UpToDate, FileRevisionStatus::SourceMissing, FileRevisionStatus::DoNotTranslate => null,
                null => FileChangeType::Added === $file->getType() ? $new = true : $update = true,
            };
        }

        return match (true) {
            $new && $update => IssueKind::Mixed,
            $new => IssueKind::NewFile,
            $update => IssueKind::Update,
            default => IssueKind::Nothing,
        };
    }

    /** Follows GitHub: closed when missing from the open issues, reopened when it shows up again. */
    public function markOpen(bool $open): void
    {
        $this->closedAt = $open ? null : ($this->closedAt ?? new \DateTimeImmutable());
    }

    public function isClosed(): bool
    {
        return $this->closedAt instanceof \DateTimeImmutable;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function rename(string $title): void
    {
        $this->title = $title;
    }

    /** @param list<array{number: int, url: string, state: string, repository: string, reason?: string}> $pullRequests */
    public function linkPullRequests(array $pullRequests): void
    {
        $this->linkedPullRequests = $pullRequests;
    }

    /** @return list<array{number: int, url: string, state: string, repository: string, reason?: string}> */
    public function getLinkedPullRequests(): array
    {
        return $this->linkedPullRequests;
    }

    public function updateLinkedPullRequestState(string $url, string $state): void
    {
        foreach ($this->linkedPullRequests as $i => $pr) {
            if ($pr['url'] === $url) {
                $this->linkedPullRequests[$i]['state'] = $state;
            }
        }
    }

    /** An open or merged PR already handles this issue: don't start another one. */
    public function hasActivePullRequest(): bool
    {
        return array_any($this->linkedPullRequests, fn (array $pr): bool => \in_array($pr['state'], ['open', 'merged'], true));
    }

    public function getSourcePullRequestUrl(): ?string
    {
        return $this->sourcePullRequestUrl;
    }

    public function setSourcePullRequestUrl(?string $url): void
    {
        $this->sourcePullRequestUrl = $url;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProject(): Project
    {
        return $this->project;
    }

    public function getGithubNumber(): ?int
    {
        return $this->githubNumber;
    }

    public function isManual(): bool
    {
        return null === $this->githubNumber;
    }

    /** "#1647", or "manuel" for work started from a revcheck file. */
    public function getReference(): string
    {
        return null === $this->githubNumber ? 'manuel' : '#'.$this->githubNumber;
    }

    /** sync/es-1647, or sync/es-features-http-auth for manual work. Never the default branch. */
    public function getPullRequestBranch(): string
    {
        $suffix = (string) $this->githubNumber;
        if ($this->isManual()) {
            $first = $this->fileChanges->first();
            $path = false === $first ? '' : (string) preg_replace('/\.xml$/', '', $first->getPath());
            $suffix = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-');
        }

        return \sprintf('sync/%s-%s', strtolower($this->project->getTargetLanguage()), '' === $suffix ? 'manual' : $suffix);
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    /** @internal used by the workflow marking store */
    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getSourceCommit(): ?string
    {
        return $this->sourceCommit;
    }

    public function setSourceCommit(?string $sourceCommit): void
    {
        $this->sourceCommit = $sourceCommit;
    }

    public function getDetectedAt(): \DateTimeImmutable
    {
        return $this->detectedAt;
    }

    /** @return Collection<int, FileChange> */
    public function getFileChanges(): Collection
    {
        return $this->fileChanges;
    }
}
