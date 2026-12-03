<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Repository\Domain\Entity\Project;
use App\Synchronization\Domain\Entity\FileChangeType;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use App\Synchronization\Infrastructure\Mercure\IssueChangePublisher;
use App\Translation\Domain\Entity\FileTranslationProposal;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;

final class IssueChangePublisherTest extends KernelTestCase
{
    public function testWorkerProgressOnAProposalRefreshesItsIssuePage(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        /** @var \ArrayObject<int, array{string[], ?string}> $published */
        $published = new \ArrayObject();
        $hub = new MockHub('https://hub.test/.well-known/mercure', new StaticTokenProvider('jwt'), static function (Update $update) use ($published): string {
            $published->append([$update->getTopics(), $update->getData()]);

            return 'id';
        });
        $em->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], new IssueChangePublisher($hub, new NullLogger()));

        $project = new Project('php/doc-es', 'php/doc-en', 'php/doc-es', 'en', 'es');
        $issue = new SynchronizationIssue($project, 1706, 'Sync sodium', 'https://github.com/php/doc-es/issues/1706');
        $issue->addFileChange('reference/sodium/functions/sodium-crypto-scalarmult.xml', FileChangeType::Modified);

        $em->persist($project);
        $em->persist($issue);
        $em->flush();

        $published->exchangeArray([]); // a brand-new issue has no page open yet

        $proposal = new FileTranslationProposal($issue->getFileChanges()->first());
        $em->persist($proposal);
        $em->flush();

        $proposal->progress(1, 3);
        $em->flush();
        $em->flush(); // nothing changed: nothing sent

        $refresh = [[['issue/'.$issue->getId()], 'refresh']];
        self::assertSame([...$refresh, ...$refresh], $published->getArrayCopy());
    }
}
