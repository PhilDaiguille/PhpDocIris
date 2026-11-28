<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Repository\Domain\Entity\Project;
use App\Repository\Infrastructure\GitHub\GitHubTokenContext;
use App\Schedule;
use App\Synchronization\Application\Command\ImportIssues;
use App\Synchronization\Application\Command\SyncAllProjects;
use App\Synchronization\Application\Command\SyncAllProjectsHandler;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class SyncAllProjectsHandlerTest extends KernelTestCase
{
    public function testEveryProjectIsQueuedWithTheServiceToken(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $em->persist($project);
        $em->flush();

        $bus = $this->spyBus();

        self::assertSame(1, new SyncAllProjectsHandler($em, $bus, new GitHubTokenContext('service-token'), new NullLogger(), self::getContainer()->get(\App\Translation\Application\Service\StyleGuide::class))(new SyncAllProjects()));
        self::assertEquals([new ImportIssues((int) $project->getId())], $bus->sent);
    }

    public function testNothingRunsWithoutAServiceToken(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es'));
        $em->flush();

        $bus = $this->spyBus();

        self::assertSame(0, new SyncAllProjectsHandler($em, $bus, new GitHubTokenContext(), new NullLogger(), self::getContainer()->get(\App\Translation\Application\Service\StyleGuide::class))(new SyncAllProjects()));
        self::assertSame([], $bus->sent);
    }

    public function testTheSyncIsScheduled(): void
    {
        $messages = self::getContainer()->get(Schedule::class)->getSchedule()->getRecurringMessages();

        self::assertCount(1, $messages);
        self::assertInstanceOf(SyncAllProjects::class, iterator_to_array($messages[0]->getMessages(new \Symfony\Component\Scheduler\Generator\MessageContext('default', '1', $messages[0]->getTrigger(), new \DateTimeImmutable())))[0]);
    }

    private function spyBus(): SpyBus
    {
        return new SpyBus();
    }
}

final class SpyBus implements MessageBusInterface
{
    /** @var list<object> */
    public array $sent = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->sent[] = $message;

        return new Envelope($message);
    }
}
