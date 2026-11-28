<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Translation\Domain\Entity\Translation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/** Side-by-side source/target with accept/reject, re-rendered in place. */
#[AsLiveComponent]
final class TranslationReview
{
    use DefaultActionTrait;

    #[LiveProp]
    public Translation $translation;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    #[LiveAction]
    public function approve(): void
    {
        $this->translation->approve();
        $this->entityManager->flush();
    }

    #[LiveAction]
    public function reject(): void
    {
        $this->translation->reject();
        $this->entityManager->flush();
    }
}
