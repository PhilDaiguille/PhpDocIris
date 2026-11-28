<?php

declare(strict_types=1);

namespace App\Synchronization\Application\Command;

/** Async: import open sync issues of a project from GitHub and refresh their linked PRs. */
final readonly class ImportIssues
{
    public function __construct(public int $projectId, public ?string $actingLogin = null)
    {
    }
}
