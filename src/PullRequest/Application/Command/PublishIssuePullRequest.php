<?php

declare(strict_types=1);

namespace App\PullRequest\Application\Command;

final readonly class PublishIssuePullRequest
{
    public function __construct(public int $pullRequestId, public ?string $actingLogin = null, public bool $draft = true)
    {
    }
}
