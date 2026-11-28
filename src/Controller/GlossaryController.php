<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\Domain\Entity\Project;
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
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Terms the model must always translate the same way (sent with every request, see prompts/translator.md). */
#[Route('/projects/{id}/glossary')]
final class GlossaryController extends AbstractController
{
    #[Route('', name: 'app_glossary', methods: ['GET', 'POST'])]
    public function index(Project $project, Request $request, EntityManagerInterface $entityManager, ValidatorInterface $validator): Response
    {
        $form = $this->createForm(GlossaryEntryType::class, new GlossaryEntryInput());
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var GlossaryEntryInput $input */
            $input = $form->getData();
            $entry = new GlossaryEntry($project, $project->getTargetLanguage(), trim($input->term), trim($input->translation));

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
                ->findBy(['project' => $project, 'targetLanguage' => $project->getTargetLanguage()], ['term' => 'ASC']),
        ]);
    }

    #[Route('/{entry}/delete', name: 'app_glossary_delete', methods: ['POST'])]
    public function delete(Project $project, #[MapEntity(id: 'entry')] GlossaryEntry $entry, Request $request, EntityManagerInterface $entityManager): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('glossary-delete', $request->getPayload()->getString('_token')) || $entry->getProject() !== $project) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $entityManager->remove($entry);
        $entityManager->flush();
        $this->addFlash('success', \sprintf('« %s » retiré du glossaire.', $entry->getTerm()));

        return $this->redirectToRoute('app_glossary', ['id' => $project->getId()]);
    }
}
