<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use App\Shared\Domain\Entity\GitHubAccount;
use Doctrine\ORM\EntityManagerInterface;

/** Per-user GitHub tokens, so background jobs act as the reviewer who clicked. */
final readonly class GitHubCredentials
{
    public const string PUBLISH_SCOPE = 'public_repo';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TokenCipher $cipher,
    ) {
    }

    public function store(string $login, string $token, string $scopes): void
    {
        $account = $this->account($login);
        if (!$account instanceof GitHubAccount) {
            $this->entityManager->persist(new GitHubAccount($login, $this->cipher->encrypt($token), $scopes));
        } else {
            $account->refresh($this->cipher->encrypt($token), $scopes);
        }
        $this->entityManager->flush();
    }

    public function tokenFor(?string $login): ?string
    {
        $account = null === $login ? null : $this->account($login);

        return $account instanceof GitHubAccount ? $this->cipher->decrypt($account->getEncryptedToken()) : null;
    }

    public function canPublish(?string $login): bool
    {
        $account = null === $login ? null : $this->account($login);

        return $account instanceof GitHubAccount
            && \in_array(self::PUBLISH_SCOPE, $account->getScopes(), true)
            && null !== $this->cipher->decrypt($account->getEncryptedToken());
    }

    private function account(string $login): ?GitHubAccount
    {
        return $this->entityManager->getRepository(GitHubAccount::class)->findOneBy(['login' => $login]);
    }
}
