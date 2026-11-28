<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure\GitHub;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which token GitHub calls use: the acting reviewer's (set by a handler for the duration of a job),
 * else the optional GITHUB_TOKEN fallback (scheduled jobs), else anonymous.
 */
final class GitHubTokenContext implements ResetInterface
{
    private ?string $acting = null;

    public function __construct(
        #[Autowire(env: 'default::GITHUB_TOKEN')]
        private readonly ?string $fallback = null,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $job
     *
     * @return T
     */
    public function actAs(?string $token, callable $job): mixed
    {
        $previous = $this->acting;
        $this->acting = $token;
        try {
            return $job();
        } finally {
            $this->acting = $previous;
        }
    }

    public function token(): string
    {
        return $this->acting ?? $this->fallback ?? '';
    }

    public function reset(): void
    {
        $this->acting = null;
    }
}
