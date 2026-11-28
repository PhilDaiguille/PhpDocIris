<?php

declare(strict_types=1);

namespace App\Controller;

use App\Synchronization\Domain\Entity\SynchronizationIssue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Review queue: issues whose AI proposal waits for a human decision, oldest first. */
final class ReviewController extends AbstractController
{
    #[Route('/review', name: 'app_review', methods: ['GET'])]
    public function __invoke(EntityManagerInterface $entityManager): Response
    {
        return $this->render('review/index.html.twig', [
            'issues' => $entityManager->getRepository(SynchronizationIssue::class)
                ->findBy(['status' => 'review_required', 'closedAt' => null], ['detectedAt' => 'ASC']),
        ]);
    }
}
