<?php

declare(strict_types=1);

namespace App\Tests\Translation;

use App\Repository\Domain\Entity\Project;
use App\Translation\Application\Command\TranslateSegment;
use App\Translation\Domain\Entity\GlossaryEntry;
use App\Translation\Domain\Entity\Translation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/** Runs with TRANSLATION_ENGINE=fake and the async transport set to sync:// (see .env.test, messenger.yaml). */
final class TranslateSegmentHandlerTest extends KernelTestCase
{
    public function testItTranslatesOnceAndReusesTheSameSourceText(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $em->persist($project);
        $em->persist(new GlossaryEntry($project, 'es', 'function', 'función'));
        $em->flush();

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $dispatch = fn (): Translation => $bus->dispatch(new TranslateSegment((int) $project->getId(), 'reference/strings/functions/strlen.xml', 'Get string length of a function'))
            ->last(HandledStamp::class)->getResult();

        $first = $dispatch();
        $second = $dispatch();

        self::assertSame('[es] Get string length of a función', $first->getTargetText());
        self::assertSame('fake', $first->getModel());
        self::assertTrue($first->isUpToDateWith('Get string length of a function'));
        self::assertSame($first->getId(), $second->getId(), 'Same source hash must not be translated twice.');
        self::assertSame(1, $em->getRepository(Translation::class)->count([]));
    }
}
