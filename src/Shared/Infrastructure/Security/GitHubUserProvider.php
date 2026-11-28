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
    /**
     * @param list<string> $allowedLogins
     * @param list<string> $adminLogins   may also manage projects, glossary, autonomous mode and failed jobs
     */
    public function __construct(
        #[Autowire(env: 'csv:ALLOWED_GITHUB_LOGINS')]
        private array $allowedLogins,
        #[Autowire(env: 'csv:ADMIN_GITHUB_LOGINS')]
        private array $adminLogins = [],
    ) {
    }

    public function loadUserByIdentifier(string $identifier): User
    {
        // Allowlist: empty lists let nobody in (safe default). Read on every request: a removed login is out at once.
        $admin = $this->listed($identifier, $this->adminLogins);
        if (!$admin && !$this->listed($identifier, $this->allowedLogins)) {
            throw new UserNotFoundException(\sprintf('GitHub user "%s" is not allowed.', $identifier));
        }

        return new User($identifier, $admin);
    }

    public function refreshUser(UserInterface $user): User
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    /** @param list<string> $logins */
    private function listed(string $login, array $logins): bool
    {
        return \in_array(strtolower($login), array_map(static fn (string $l): string => strtolower(trim($l)), $logins), true);
    }

    public function supportsClass(string $class): bool
    {
        return User::class === $class;
    }
}
