<?php

declare(strict_types=1);

namespace App\Translation\Application\Command;

use App\Repository\Infrastructure\GitHub\GitHubClient;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Synchronization\Domain\Entity\FileRevisionStatus;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Domain\Service\RevisionHeaderParser;
use App\Translation\Application\Service\FileUpdater;
use App\Translation\Application\Service\NewFileTranslator;
use App\Translation\Application\Service\StyleGuide;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\ProposalStatus;
use App\Translation\Domain\Entity\TranslationRun;
use App\Translation\Domain\Repository\GlossaryRepositoryInterface;
use App\Translation\Domain\ValueObject\FileUpdateResult;
use App\Translation\Domain\ValueObject\LanguageCode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Workflow\WorkflowInterface;

#[AsMessageHandler]
final readonly class GenerateIssueUpdateHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GitHubClient $github,
        private FileUpdater $updater,
        private NewFileTranslator $newFiles,
        private GlossaryRepositoryInterface $glossary,
        private LockFactory $locks,
        private LoggerInterface $logger,
        #[Target('synchronization_issue')] private WorkflowInterface $workflow,
        private GitHubTokenContext $tokens,
        private GitHubCredentials $credentials,
        private StyleGuide $style,
        private RevisionHeaderParser $headers,
    ) {
    }

    public function __invoke(GenerateIssueUpdate $command): void
    {
        $issue = $this->entityManager->find(SynchronizationIssue::class, $command->issueId);
        if (null === $issue) {
            return;
        }
        $lock = $this->locks->createLock('generate-issue-'.$command->issueId, 3600);
        if (!$lock->acquire()) {
            return;
        }

        try {
            $proposals = $this->entityManager->getRepository(FileTranslationProposal::class)->findBy(['file' => $issue->getFileChanges()->toArray()]);
            $this->tokens->actAs($this->credentials->tokenFor($command->maintainer), function () use ($proposals, $issue, $command): void {
                foreach ($proposals as $proposal) {
                    if (ProposalStatus::Pending === $proposal->getStatus()) {
                        $this->generate($issue, $proposal, $command->maintainer);
                    }
                }
            });
            $this->finish($issue, $proposals);
        } finally {
            $lock->release();
        }
    }

    private function generate(SynchronizationIssue $issue, FileTranslationProposal $proposal, string $maintainer): void
    {
        $project = $issue->getProject();
        $file = $proposal->getFile();
        $branch = $project->getDefaultBranch();
        $target = new LanguageCode($project->getTargetLanguage());
        $glossary = $this->glossary->glossaryFor($project, $target);
        $progress = function (int $done, int $total) use ($proposal): void {
            $proposal->progress($done, $total);
            $this->entityManager->flush(); // the UI polls this
        };

        try {
            if (FileRevisionStatus::Untranslated === $file->getRevisionStatus()) {
                $source = $this->github->rawFile($project->getSourceRepository(), (string) $file->getEnHeadRevision(), $file->getPath())
                    ?? throw new \RuntimeException('Fichier EN introuvable sur GitHub.');
                $proposal->start('', $source);
                $this->entityManager->flush();
                $proposal->complete($this->withStyle($issue, $file->getPath(), $this->newFiles->translate(
                    $source,
                    (string) $file->getEnHeadRevision(),
                    $maintainer,
                    new LanguageCode($project->getSourceLanguage()),
                    $target,
                    $glossary,
                    $progress,
                    $file->getPath(),
                )));
                $this->entityManager->flush();

                return;
            }

            $translation = $this->github->rawFile($project->getTargetRepository(), $branch, $file->getPath())
                ?? throw new \RuntimeException('Fichier traduit introuvable sur GitHub.');
            $proposal->start($translation);
            $this->entityManager->flush();

            // The file's own header is the truth: someone may have updated it on GitHub since our last sync.
            $enRevision = $this->headers->parse($translation)['enRevision'] ?? (string) $file->getEnRevision();
            $head = (string) $file->getEnHeadRevision();
            if ('' !== $enRevision && (str_starts_with($head, $enRevision) || str_starts_with($enRevision, $head))) {
                throw new \RuntimeException("Déjà à jour sur GitHub (EN-Revision {$enRevision}) : rien à faire, synchronise pour rafraîchir le statut.");
            }

            $result = $this->updater->update(
                $this->github->rawFile($project->getSourceRepository(), $enRevision, $file->getPath()) ?? '',
                $this->github->rawFile($project->getSourceRepository(), (string) $file->getEnHeadRevision(), $file->getPath()) ?? '',
                $translation,
                (string) $file->getEnHeadRevision(),
                new LanguageCode($project->getSourceLanguage()),
                $target,
                $glossary,
                $progress,
                $file->getPath(),
            );
            $proposal->complete($this->withStyle($issue, $file->getPath(), $result));
        } catch (\Throwable $throwable) {
            $this->logger->error('AI update failed for {path}: {error}', ['path' => $file->getPath(), 'error' => $throwable->getMessage(), 'exception' => $throwable]);
            $proposal->fail('Échec : '.$throwable->getMessage());
        }
        $this->entityManager->flush();
    }

    private function withStyle(SynchronizationIssue $issue, string $path, FileUpdateResult $result): FileUpdateResult
    {
        $style = $this->style->errors($issue->getProject(), $path, $result->content);

        return [] === $style ? $result : new FileUpdateResult(
            $result->content, $result->regions, $result->appliedRegions, [...$result->errors, ...$style], $result->engine, $result->model,
        );
    }

    /** @param list<FileTranslationProposal> $proposals */
    private function finish(SynchronizationIssue $issue, array $proposals): void
    {
        $ready = array_filter($proposals, static fn (FileTranslationProposal $p): bool => ProposalStatus::Ready === $p->getStatus());
        $first = reset($ready) ?: null;

        $run = new TranslationRun($issue, $first?->getEngine() ?? 'none', $first?->getModel() ?? 'none');
        $failed = \count($proposals) - \count($ready);
        $failed > 0 ? $run->fail(\sprintf('%d fichier(s) en échec', $failed)) : $run->succeed();
        $this->entityManager->persist($run);

        // Something to review ⇒ hand over to a human. Nothing usable ⇒ stays "analyzed" for a retry.
        if ([] !== $ready && $this->workflow->can($issue, 'translate')) {
            $this->workflow->apply($issue, 'translate');
            $this->workflow->apply($issue, 'request_review');
        }
        $this->entityManager->flush();
    }
}
