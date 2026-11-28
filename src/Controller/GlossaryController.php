<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\Domain\Entity\Project;
use App\Translation\Application\Service\StyleGuide;
use App\Translation\Domain\Entity\GlossaryEntry;
use App\Translation\UI\Form\GlossaryEntryInput;
use App\Translation\UI\Form\GlossaryEntryType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Project style rules: terms the model must translate one way, wordings flagged on proposals (see StyleGuide). */
#[Route('/projects/{id}/glossary')]
final class GlossaryController extends AbstractController
{
    #[Route('', name: 'app_glossary', methods: ['GET', 'POST'])]
    public function index(Project $project, Request $request, EntityManagerInterface $entityManager, ValidatorInterface $validator): Response
    {
        $form = $this->createForm(GlossaryEntryType::class, new GlossaryEntryInput());
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted('ROLE_ADMIN'); // before the form touches the submitted data
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var GlossaryEntryInput $input */
            $input = $form->getData();
            $entry = new GlossaryEntry($project, $project->getTargetLanguage(), trim($input->term), trim($input->translation), $input->kind);

            $violations = $validator->validate($entry); // same term twice
            if (0 === \count($violations)) {
                $entityManager->persist($entry);
                $entityManager->flush();
                $this->addFlash('success', \sprintf('« %s » ajouté au glossaire.', $entry->getTerm()));

                return $this->redirectToRoute('app_glossary', ['id' => $project->getId()]);
            }
            $this->addFlash('error', (string) $violations->get(0)->getMessage());
        }

        return $this->render('glossary/index.html.twig', [
            'project' => $project,
            'form' => $form,
            'entries' => $entityManager->getRepository(GlossaryEntry::class)
                ->findBy(['project' => $project, 'targetLanguage' => $project->getTargetLanguage()], ['kind' => 'ASC', 'term' => 'ASC']),
            'guide_files' => StyleGuide::FILES,
        ]);
    }

    #[Route('/import', name: 'app_glossary_import', methods: ['POST'])]
    public function import(Project $project, Request $request, StyleGuide $styleGuide): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('glossary-import', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $changes = $styleGuide->sync($project);
        $this->addFlash('success', 0 === $changes ? 'Déjà à jour avec le dépôt.' : \sprintf('%d changement(s) depuis le dépôt.', $changes));

        return $this->redirectToRoute('app_glossary', ['id' => $project->getId()]);
    }

    #[Route('/{entry}/delete', name: 'app_glossary_delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(Project $project, #[MapEntity(id: 'entry')] GlossaryEntry $entry, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('glossary-delete', $request->getPayload()->getString('_token')) || $entry->getProject() !== $project) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (null !== $entry->getSource()) {
            throw $this->createAccessDeniedException('Synced from the repository: change it there.');
        }
        $entityManager->remove($entry);
        $entityManager->flush();
        $this->addFlash('success', \sprintf('« %s » retiré du glossaire.', $entry->getTerm()));

        return $this->redirectToRoute('app_glossary', ['id' => $project->getId()]);
    }
}
