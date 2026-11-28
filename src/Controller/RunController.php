<?php

declare(strict_types=1);

namespace App\Controller;

use App\Translation\Domain\Entity\TranslationRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Processing history (one row per AI generation) and the async jobs that failed for good. */
#[Route('/runs')]
final class RunController extends AbstractController
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.failed')]
        private readonly ListableReceiverInterface $failed,
    ) {
    }

    #[Route('', name: 'app_run_index', methods: ['GET'])]
    public function index(EntityManagerInterface $entityManager): Response
    {
        return $this->render('run/index.html.twig', [
            'runs' => $entityManager->getRepository(TranslationRun::class)->findBy([], ['startedAt' => 'DESC'], 100),
            'failed' => array_map(static fn (Envelope $e): array => [
                'id' => $e->last(TransportMessageIdStamp::class)?->getId(),
                'message' => new \ReflectionClass($e->getMessage())->getShortName(),
                'error' => $e->last(ErrorDetailsStamp::class)?->getExceptionMessage(),
                'failedAt' => $e->last(RedeliveryStamp::class)?->getRedeliveredAt(),
            ], iterator_to_array($this->failed->all(50), false)),
        ]);
    }

    #[Route('/failed/{id}/{action}', name: 'app_run_failed', requirements: ['action' => 'retry|delete'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function failed(string $id, string $action, Request $request, MessageBusInterface $bus): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        if (!$this->isCsrfTokenValid('failed-'.$id, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $envelope = $this->failed->find($id) ?? throw $this->createNotFoundException();
        if ('retry' === $action) {
            $bus->dispatch($envelope->getMessage()); // routed to async again, like messenger:failed:retry
        }
        $this->failed->reject($envelope);
        $this->addFlash('success', 'retry' === $action ? 'Message relancé.' : 'Message supprimé.');

        return $this->redirectToRoute('app_run_index');
    }
}
