<?php

declare(strict_types=1);

namespace App\Tests\Synchronization;

use App\Repository\Domain\Entity\Project;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\WorkflowInterface;

final class IssueWorkflowTest extends KernelTestCase
{
    private function workflow(): WorkflowInterface
    {
        return self::getContainer()->get('state_machine.synchronization_issue');
    }

    private function issue(): SynchronizationIssue
    {
        return new SynchronizationIssue(new Project('p', 'php/doc-en', 'php/doc-es', 'en', 'es'), 1657, 'Sync', 'https://github.com/php/doc-es/issues/1657');
    }

    public function testHappyPathRequiresHumanApprovalBeforePublishing(): void
    {
        $issue = $this->issue();
        $workflow = $this->workflow();

        foreach (['analyze', 'translate', 'request_review'] as $transition) {
            $workflow->apply($issue, $transition);
        }
        self::assertFalse($workflow->can($issue, 'publish'), 'Publishing without approval must be impossible.');

        $workflow->apply($issue, 'approve');
        $workflow->apply($issue, 'publish');
        self::assertSame('published', $issue->getStatus());
    }

    public function testAnIssueCannotSkipAnalysis(): void
    {
        $issue = $this->issue();

        self::assertSame('detected', $issue->getStatus());
        self::assertFalse($this->workflow()->can($issue, 'translate'));
    }
}
