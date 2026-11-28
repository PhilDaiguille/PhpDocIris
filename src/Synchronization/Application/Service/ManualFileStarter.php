<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Service;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Work on a file revcheck reports as outdated, when no GitHub issue exists for it:
 * a local "manual" issue goes through the same generate → review → PR flow (no "Closes #n").
 */
final readonly class ManualFileStarter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RevisionChecker $revisions,
        private RelatedPullRequestFinder $relatedPullRequests,
        private GitHubTokenContext $tokens,
        private GitHubCredentials $credentials,
    ) {
    }

    public function start(Project $project, string $path, ?string $login): SynchronizationIssue
    {
        $path = (string) preg_replace('#^(\./|/)+#', '', trim($path)); // revcheck lists root files as "./language-snippets.ent"
        if (!preg_match('#^[\w./-]+\.(xml|ent)$#', $path) || str_contains($path, '..')) {
            throw new \InvalidArgumentException(\sprintf('Chemin invalide : « %s ».', $path));
        }
        if (($existing = $this->findOpen($project, $path)) instanceof SynchronizationIssue) {
            return $existing;
        }

        $issue = new SynchronizationIssue(
            $project,
            null,
            \sprintf('[Manuel] Mise à jour de %s', $path),
            \sprintf('https://doc.php.net/revcheck.php?p=files&lang=%s', strtolower($project->getTargetLanguage())),
        );
        $file = $issue->addFileChange($path, FileChangeType::Modified);

        // Synchronous: a handful of GitHub calls, with the reviewer's own token.
        $this->tokens->actAs($this->credentials->tokenFor($login), function () use ($project, $file, $issue): void {
            $file->recordRevisionCheck($this->revisions->check($project, $file->getPath()));
            if (FileRevisionStatus::Untranslated === $file->getRevisionStatus()) {
                $issue->rename(\sprintf('[Manuel] Traduction de %s', $file->getPath()));
            }
            $issue->linkPullRequests($this->relatedPullRequests->find($issue));
        });

        $this->entityManager->persist($issue);
        $this->entityManager->flush();

        return $issue;
    }

    private function findOpen(Project $project, string $path): ?SynchronizationIssue
    {
        foreach ($this->entityManager->getRepository(SynchronizationIssue::class)->findBy(['project' => $project, 'githubNumber' => null]) as $issue) {
            if (!\in_array($issue->getStatus(), ['published', 'merged'], true) && ($issue->getFileChanges()->first() ?: null)?->getPath() === $path) {
                return $issue;
            }
        }

        return null;
    }
}
