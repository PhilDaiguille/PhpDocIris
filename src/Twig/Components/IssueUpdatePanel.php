<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\ValueObject\FileDiff;
use App\Synchronization\Infrastructure\Diff\LineDiffer;
use App\Translation\Application\Service\IssueUpdateStarter;
use App\Translation\Domain\Entity\FileTranslationProposal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/** AI update + review + PR for one issue; polls while the worker is busy. */
#[AsLiveComponent]
final class IssueUpdatePanel
{
    use DefaultActionTrait;

    #[LiveProp]
    public SynchronizationIssue $issue;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LineDiffer $differ,
        #[Autowire(env: 'AI_MODEL')] public readonly string $model,
    ) {
    }

    /** @var list<FileTranslationProposal>|null memoized: the template and isBusy() both read it during one render */
    private ?array $proposals = null;

    /** @var array{0: ?PullRequest}|null memoized (wrapped, since null is a valid answer) */
    private ?array $pullRequest = null;

    /** @return list<FileTranslationProposal> */
    public function getProposals(): array
    {
        return $this->proposals ??= $this->entityManager->getRepository(FileTranslationProposal::class)
            ->findBy(['file' => $this->issue->getFileChanges()->toArray()], ['id' => 'ASC']);
    }

    public function getPullRequest(): ?PullRequest
    {
        return ($this->pullRequest ??= [$this->entityManager->getRepository(PullRequest::class)->findOneBy(['issue' => $this->issue], ['id' => 'DESC'])])[0];
    }

    /** First URL of an error message, to offer it as a link (e.g. "Sync fork"). */
    public function errorLink(?string $error): ?string
    {
        return null !== $error && preg_match('#https://github\.com/[\w.-]+/[\w.-]+#', $error, $m) ? $m[0] : null;
    }

    public function isBusy(): bool
    {
        foreach ($this->getProposals() as $proposal) {
            if ($proposal->getStatus()->isInProgress()) {
                return true;
            }
        }

        return 'publishing' === $this->getPullRequest()?->getState();
    }

    public function hasWorkableFiles(): bool
    {
        return !$this->issue->getFileChanges()->filter(static fn ($f): bool => IssueUpdateStarter::isWorkable($f->getRevisionStatus()))->isEmpty();
    }

    /** New file: EN → proposed translation (same structure, line by line). Update: current → proposed translation. */
    public function diff(FileTranslationProposal $proposal): FileDiff
    {
        return $this->differ->diff((string) ($proposal->getSourceContent() ?? $proposal->getOriginalContent()), (string) $proposal->getProposedContent());
    }
}
