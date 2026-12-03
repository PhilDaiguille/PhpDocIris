<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\Domain\Entity\Project;
use App\Synchronization\Application\Query\DashboardStats;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Infrastructure\PhpNet\RevcheckClient;
use App\Translation\Infrastructure\TranslationEngine\SymfonyAi\OllamaHealth;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function __invoke(DashboardStats $stats, EntityManagerInterface $entityManager, RevcheckClient $revcheck, OllamaHealth $ollama): Response
    {
        // revcheck only knows the official php/doc-* translations
        $phpDocProjects = array_filter(
            $entityManager->getRepository(Project::class)->findAll(),
            static fn (Project $p): bool => 'php/doc-en' === $p->getSourceRepository(),
        );

        return $this->render('dashboard/index.html.twig', [
            'aiProblem' => $ollama->problem(),
            'stats' => $stats(),
            'modelQuality' => $stats->modelQuality(),
            'toReview' => $entityManager->getRepository(SynchronizationIssue::class)->findBy(['closedAt' => null, 'status' => 'review_required'], ['detectedAt' => 'DESC'], 5),
            'recentIssues' => $entityManager->getRepository(SynchronizationIssue::class)->findBy(['closedAt' => null, 'status' => ['detected', 'analyzed', 'no_change_needed', 'translated', 'review_required', 'approved', 'rejected', 'published']], ['detectedAt' => 'DESC'], 5),
            'statusImageUrl' => RevcheckClient::STATUS_IMAGE_URL,
            'summaries' => array_map(
                static fn (Project $p): array => ['project' => $p, 'rows' => $revcheck->fileSummary($p->getTargetLanguage())],
                array_values($phpDocProjects),
            ),
        ]);
    }
}
