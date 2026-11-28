<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** @implements UserProviderInterface<User> */
final readonly class GitHubUserProvider implements UserProviderInterface
{
    /** @param list<string> $allowedLogins */
    public function __construct(
        #[Autowire(env: 'csv:ALLOWED_GITHUB_LOGINS')]
        private array $allowedLogins,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): User
    {
        // Allowlist: an empty list lets nobody in (safe default).
        if (!\in_array(strtolower($identifier), array_map(strtolower(...), array_map(trim(...), $this->allowedLogins)), true)) {
            throw new UserNotFoundException(\sprintf('GitHub user "%s" is not allowed.', $identifier));
        }

        return new User($identifier);
    }

    public function refreshUser(UserInterface $user): User
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return User::class === $class;
    }
}
