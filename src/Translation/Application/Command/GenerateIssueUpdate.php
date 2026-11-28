<?php

declare(strict_types=1);

namespace App\Translation\Application\Command;

/** Async: let the engine update the outdated files of an issue (proposals created by IssueUpdateStarter). */
final readonly class GenerateIssueUpdate
{
    public function __construct(public int $issueId, public string $maintainer)
    {
    }
}
