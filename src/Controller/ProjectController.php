<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\Domain\Entity\Project;
use App\Repository\Domain\ValueObject\GitHubRepository;
use App\Repository\UI\Form\NewProjectInput;
use App\Repository\UI\Form\NewProjectType;
use App\Synchronization\Application\Command\ImportIssues;
use App\Synchronization\Application\Service\ManualFileStarter;
use App\Synchronization\Infrastructure\PhpNet\RevcheckClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/projects')]
final class ProjectController extends AbstractController
{
    #[Route('', name: 'app_project_index', methods: ['GET', 'POST'])]
    public function index(Request $request, EntityManagerInterface $entityManager, ValidatorInterface $validator): Response
    {
        $form = $this->createForm(NewProjectType::class, new NewProjectInput());
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN'); // before the form touches the submitted data
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var NewProjectInput $input */
            $input = $form->getData();
            $target = (string) new GitHubRepository($input->targetRepository);
            $project = new Project($target, (string) new GitHubRepository($input->sourceRepository), $target, $input->sourceLanguage, $input->targetLanguage, issueLabel: $input->issueLabel ?: null);

            $violations = $validator->validate($project); // e.g. target repository already registered
            if (0 === \count($violations)) {
                $entityManager->persist($project);
                $entityManager->flush();
                $this->addFlash('success', \sprintf('Projet %s ajouté.', $target));

                return $this->redirectToRoute('app_project_index');
            }
            $this->addFlash('error', (string) $violations->get(0)->getMessage());
        }

        return $this->render('project/index.html.twig', [
            'form' => $form,
            'projects' => $entityManager->getRepository(Project::class)->findBy([], ['createdAt' => 'ASC']),
        ]);
    }

    /** The revcheck lists of a project, loaded lazily by a turbo-frame: doc.php.net must not hold the page back. */
    #[Route('/{id}/revcheck', name: 'app_project_revcheck', methods: ['GET'])]
    public function revcheck(Project $project, RevcheckClient $revcheck): Response
    {
        return $this->render('project/_revcheck.html.twig', [
            'project' => $project,
            // revcheck only knows the official php/doc-* translations
            'lists' => 'php/doc-en' === $project->getSourceRepository() ? $revcheck->fileLists($project->getTargetLanguage()) : null,
            'image' => RevcheckClient::languageStatusImageUrl($project->getTargetLanguage()),
        ]);
    }

    /** Start on a file revcheck reports as outdated, without a GitHub issue. */
    #[Route('/{id}/files', name: 'app_project_start_file', methods: ['POST'])]
    public function startFile(Project $project, Request $request, ManualFileStarter $starter): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        if (!$this->isCsrfTokenValid('project-start-file', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        try {
            $issue = $starter->start($project, $request->getPayload()->getString('path'), $this->getUser()?->getUserIdentifier());
        } catch (\InvalidArgumentException $invalidArgumentException) {
            $this->addFlash('error', $invalidArgumentException->getMessage());

            return $this->redirectToRoute('app_project_index');
        }

        return $this->redirectToRoute('app_issue_show', ['id' => $issue->getId()]);
    }

    #[Route('/{id}/import', name: 'app_project_import', methods: ['POST'])]
    public function import(Project $project, Request $request, MessageBusInterface $bus): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        if (!$this->isCsrfTokenValid('project-import', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $bus->dispatch(new ImportIssues((int) $project->getId(), $this->getUser()?->getUserIdentifier()));
        $this->addFlash('success', \sprintf('Import des issues de %s lancé : rafraîchis la liste des issues dans quelques secondes.', $project->getTargetRepository()));

        return $this->redirectToRoute('app_issue_index');
    }

    #[Route('/{id}/auto', name: 'app_project_auto', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function toggleAutoGenerate(Project $project, Request $request, EntityManagerInterface $entityManager): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        if (!$this->isCsrfTokenValid('project-auto', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $project->setAutoGenerate(!$project->isAutoGenerate());
        $entityManager->flush();
        $this->addFlash('success', $project->isAutoGenerate()
            ? 'Mode autonome activé : chaque synchro génère les traductions (nouveaux fichiers avec le premier admin comme Maintainer), relance une fois les échecs et regénère les propositions périmées. Validation humaine toujours requise.'
            : 'Mode autonome désactivé.');

        return $this->redirectToRoute('app_project_index');
    }
}
