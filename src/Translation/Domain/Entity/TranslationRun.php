<?php

declare(strict_types=1);

namespace App\Translation\Domain\Entity;

use App\Synchronization\Domain\Entity\SynchronizationIssue;
use Doctrine\ORM\Mapping as ORM;

/** History of one processing run (which engine/model, when, outcome). */
#[ORM\Entity]
class TranslationRun
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $error = null;

    public function __construct(
        // EAGER: /runs shows the issue of each run (joined, not one query per run)
        #[ORM\ManyToOne(fetch: 'EAGER'), ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?SynchronizationIssue $issue,
        #[ORM\Column(length: 100)]
        private string $engine,
        #[ORM\Column(length: 100)]
        private string $model,
    ) {
        $this->startedAt = new \DateTimeImmutable();
    }

    public function succeed(): void
    {
        $this->finishedAt = new \DateTimeImmutable();
    }

    public function fail(string $error): void
    {
        $this->finishedAt = new \DateTimeImmutable();
        $this->error = $error;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIssue(): ?SynchronizationIssue
    {
        return $this->issue;
    }

    public function getEngine(): string
    {
        return $this->engine;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }
}
