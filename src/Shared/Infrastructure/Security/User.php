<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/** GitHub-authenticated reviewer. Not persisted: identity lives on GitHub. */
final readonly class User implements UserInterface
{
    public function __construct(public string $login, public bool $admin = false)
    {
    }

    public function getUserIdentifier(): string
    {
        return $this->login;
    }

    public function getRoles(): array
    {
        return $this->admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }
}
