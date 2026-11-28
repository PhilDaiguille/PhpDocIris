<?php

declare(strict_types=1);

namespace App\PullRequest\Domain\Entity;

use App\Synchronization\Domain\Entity\SynchronizationIssue;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'pull_request')]
class PullRequest
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?int $githubNumber = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $url = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $error = null;

    /** draft | publishing | open | failed | merged | closed */
    #[ORM\Column(length: 20)]
    private string $state = 'draft';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
        private SynchronizationIssue $issue,
        #[ORM\Column(length: 255)]
        private string $branch,
    ) {
        if (\in_array($branch, ['main', 'master'], true)) {
            throw new \DomainException('Never work on the default branch: use a dedicated branch.');
        }
        $this->createdAt = new \DateTimeImmutable();
    }

    public function markPublishing(): void
    {
        $this->state = 'publishing';
        $this->error = null;
    }

    public function markOpened(int $githubNumber, string $url): void
    {
        $this->githubNumber = $githubNumber;
        $this->url = $url;
        $this->state = 'open';
        $this->error = null;
    }

    /** State seen on GitHub after publication (a reviewer closed or merged it). */
    public function syncState(string $state): void
    {
        if ('open' === $this->state && \in_array($state, ['closed', 'merged'], true)) {
            $this->state = $state;
        }
    }

    public function markFailed(string $error): void
    {
        $this->state = 'failed';
        $this->error = $error;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIssue(): SynchronizationIssue
    {
        return $this->issue;
    }

    public function getBranch(): string
    {
        return $this->branch;
    }

    public function getGithubNumber(): ?int
    {
        return $this->githubNumber;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
