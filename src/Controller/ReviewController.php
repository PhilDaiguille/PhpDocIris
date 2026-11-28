<?php

declare(strict_types=1);

namespace App\Controller;

use App\Translation\Domain\Entity\Translation;
use App\Translation\Domain\Entity\TranslationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ReviewController extends AbstractController
{
    #[Route('/review', name: 'app_review', methods: ['GET'])]
    public function __invoke(EntityManagerInterface $entityManager): Response
    {
        return $this->render('review/index.html.twig', [
            'translations' => $entityManager->getRepository(Translation::class)
                ->findBy(['status' => TranslationStatus::Proposed], ['generatedAt' => 'ASC'], 50),
        ]);
    }
}
