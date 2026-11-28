<?php

declare(strict_types=1);

namespace App\Controller;

use App\PullRequest\Application\Command\PublishIssuePullRequest;
use App\PullRequest\Application\Service\PullRequestStateRefresher;
use App\PullRequest\Domain\Entity\PullRequest;
use App\Repository\Domain\Entity\Project;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Synchronization\Application\Command\ImportIssues;
use App\Synchronization\Application\Service\RevisionChecker;
use App\Synchronization\Domain\Entity\FileChange;
use App\Synchronization\Domain\Entity\IssueKind;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Translation\Application\Service\IssueUpdateStarter;
use App\Translation\Application\Service\StyleGuide;
use App\Translation\Domain\Entity\FileTranslationProposal;
use App\Translation\Domain\Entity\ProposalStatus;
use App\Translation\Domain\Service\MarkupValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Workflow\WorkflowInterface;

#[Route('/issues')]
final class IssueController extends AbstractController
{
    #[Route('', name: 'app_issue_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager, #[MapQueryParameter] ?IssueKind $kind = null, #[MapQueryParameter] bool $done = false): Response
    {
        // Merged work is done: kept out of the way, one click away ("Terminées").
        [$sections, $doneCount] = [[], 0];
        foreach ($entityManager->getRepository(SynchronizationIssue::class)->findBy(['closedAt' => null], ['detectedAt' => 'DESC']) as $issue) {
            $isDone = 'merged' === $issue->getStatus();
            $doneCount += (int) $isDone;
            if ($isDone === $done) {
                $sections[$issue->getKind()->value][] = $issue;
            }
        }

        return $this->render('issue/index.html.twig', [
            'kinds' => IssueKind::cases(),
            'sections' => $sections,
            'done' => $done,
            'doneCount' => $doneCount,
            'current' => $kind,
            'projects' => $entityManager->getRepository(Project::class)->findAll(),
        ]);
    }

    /** Re-import every project from GitHub: new issues, titles, linked PR states. */
    #[Route('/sync', name: 'app_issue_sync', methods: ['POST'], priority: 1)]
    public function sync(Request $request, EntityManagerInterface $entityManager, MessageBusInterface $bus): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        if (!$this->isCsrfTokenValid('issue-sync', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $projects = $entityManager->getRepository(Project::class)->findAll();
        foreach ($projects as $project) {
            $bus->dispatch(new ImportIssues((int) $project->getId(), $this->getUser()?->getUserIdentifier()));
        }

        $this->addFlash(
            [] === $projects ? 'error' : 'success',
            [] === $projects ? 'Aucun projet à synchroniser : ajoute-en un dans Projets.' : \sprintf('Synchronisation lancée pour %d projet(s) : rafraîchis la page dans quelques secondes.', \count($projects)),
        );

        return $this->redirectToRoute('app_issue_index');
    }

    #[Route('/{id}', name: 'app_issue_show', methods: ['GET'])]
    public function show(SynchronizationIssue $issue, PullRequestStateRefresher $refresher): Response
    {
        $refresher->refresh($issue);

        return $this->render('issue/show.html.twig', ['issue' => $issue]);
    }

    /** EN changes since the revision the translation was based on (like revcheck "diff"). */
    #[Route('/{id}/files/{fileId}/diff', name: 'app_issue_file_diff', methods: ['GET'])]
    public function diff(
        SynchronizationIssue $issue,
        #[MapEntity(id: 'fileId')] FileChange $file,
        RevisionChecker $revisions,
    ): Response {
        if ($file->getIssue() !== $issue) {
            throw $this->createNotFoundException();
        }
        if (null === $file->getEnRevision() || null === $file->getEnHeadRevision()) {
            $this->addFlash('error', "Pas de diff : le fichier n'a pas de révision EN à comparer (non traduit, à jour ou pas encore vérifié).");

            return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
        }

        return $this->render('issue/diff.html.twig', [
            'issue' => $issue,
            'file' => $file,
            'diff' => $revisions->diff($issue->getProject(), $file->getPath(), $file->getEnRevision(), $file->getEnHeadRevision()),
        ]);
    }

    #[Route('/{id}/generate', name: 'app_issue_generate', methods: ['POST'])]
    public function generate(SynchronizationIssue $issue, Request $request, IssueUpdateStarter $starter): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $this->assertCsrf('issue-generate', $request);

        $error = $starter->start($issue, (string) $this->getUser()?->getUserIdentifier());
        $this->addFlash(null === $error ? 'success' : 'error', $error ?? "Mise à jour lancée : l'IA travaille, la page se met à jour toute seule.");

        return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
    }

    #[Route('/{id}/publish', name: 'app_issue_publish', methods: ['POST'])]
    public function publish(
        SynchronizationIssue $issue,
        Request $request,
        EntityManagerInterface $entityManager,
        MessageBusInterface $bus,
        GitHubCredentials $credentials,
    ): \Symfony\Component\HttpFoundation\RedirectResponse {
        $this->assertCsrf('issue-publish', $request);

        $pullRequest = $entityManager->getRepository(PullRequest::class)->findOneBy(['issue' => $issue], ['id' => 'DESC']);
        $error = match (true) {
            'approved' !== $issue->getStatus() => "Il faut d'abord valider la proposition.",
            !$credentials->canPublish($this->getUser()?->getUserIdentifier()) => "L'app n'a pas encore le droit de publier pour toi : déconnecte-toi puis reconnecte-toi et accepte l'accès « public_repo ».",
            \in_array($pullRequest?->getState(), ['publishing', 'open'], true) => 'Une PR est déjà en cours pour cette issue.',
            default => null,
        };
        if (null !== $error) {
            $this->addFlash('error', $error);

            return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
        }

        $pullRequest ??= new PullRequest($issue, $issue->getPullRequestBranch());
        $pullRequest->markPublishing();
        $entityManager->persist($pullRequest);
        $entityManager->flush();

        $bus->dispatch(new PublishIssuePullRequest((int) $pullRequest->getId(), $this->getUser()?->getUserIdentifier(), $request->getPayload()->getBoolean('draft')));

        $this->addFlash('success', 'Création de la PR lancée.');

        return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
    }

    /** The reviewer fixes the AI translation by hand before approving it. */
    #[Route('/{id}/proposals/{proposalId}/edit', name: 'app_issue_proposal_edit', methods: ['POST'])]
    public function editProposal(
        SynchronizationIssue $issue,
        #[MapEntity(id: 'proposalId')] FileTranslationProposal $proposal,
        Request $request,
        MarkupValidator $validator,
        StyleGuide $style,
        EntityManagerInterface $entityManager,
    ): \Symfony\Component\HttpFoundation\RedirectResponse {
        $this->assertCsrf('proposal-edit', $request);
        if ($proposal->getFile()->getIssue() !== $issue) {
            throw $this->createNotFoundException();
        }

        if ('review_required' !== $issue->getStatus() || ProposalStatus::Ready !== $proposal->getStatus()) {
            $this->addFlash('error', 'La proposition ne peut plus être modifiée.');

            return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
        }

        $content = str_replace("\r\n", "\n", $request->getPayload()->getString('content'));
        $errors = str_ends_with($proposal->getFile()->getPath(), '.xml') ? $validator->validateDocument($content) : [];
        $warnings = $style->errors($issue->getProject(), $proposal->getFile()->getPath(), $content);
        $proposal->edit($content, [...$errors, ...$warnings]); // always saved: the reviewer's work is never lost
        $entityManager->flush();

        match (true) {
            [] !== $errors => $this->addFlash('error', 'Enregistré, mais le XML est invalide : corrige-le avant de valider.'),
            [] !== $warnings => $this->addFlash('error', 'Enregistré, mais la CI du dépôt refusera ces règles de style : corrige-les avant de valider.'),
            default => $this->addFlash('success', 'Traduction modifiée.'),
        };

        return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
    }

    private function assertCsrf(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }

    #[Route('/{id}/{transition}', name: 'app_issue_transition', requirements: ['transition' => 'approve|reject'], methods: ['POST'])]
    public function transition(
        SynchronizationIssue $issue,
        string $transition,
        Request $request,
        #[Target('synchronization_issue')] WorkflowInterface $workflow,
        EntityManagerInterface $entityManager,
    ): \Symfony\Component\HttpFoundation\RedirectResponse {
        if (!$this->isCsrfTokenValid('issue-transition', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (!$workflow->can($issue, $transition)) {
            $this->addFlash('error', \sprintf('Transition "%s" is not allowed from "%s".', $transition, $issue->getStatus()));
        } else {
            $workflow->apply($issue, $transition);
            $entityManager->flush();
            $this->addFlash('success', \sprintf('Issue %s : %s.', $issue->getReference(), $transition));
        }

        return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
    }
}
