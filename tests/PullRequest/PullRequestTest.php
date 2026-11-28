<?php

declare(strict_types=1);

namespace App\Tests\PullRequest;

use App\PullRequest\Domain\Entity\PullRequest;
use App\Repository\Domain\Entity\Project;
use App\Synchronization\Domain\Entity\SynchronizationIssue;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PullRequestTest extends TestCase
{
    #[TestWith(['main'])]
    #[TestWith(['master'])]
    public function testItRefusesTheDefaultBranch(string $branch): void
    {
        $this->expectException(\DomainException::class);

        new PullRequest(new SynchronizationIssue(new Project('p', 'a/b', 'a/c', 'en', 'es'), 1, 't', 'u'), $branch);
    }
}
