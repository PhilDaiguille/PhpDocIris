<?php

declare(strict_types=1);

namespace App\Shared\Domain\Entity;

use Doctrine\ORM\Mapping as ORM;

/** OAuth token of a reviewer, encrypted at rest (see TokenCipher). Refreshed at every login. */
#[ORM\Entity]
class GitHubAccount
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Column(length: 100, unique: true)]
        private string $login,
        #[ORM\Column(type: 'text')]
        private string $encryptedToken,
        #[ORM\Column(length: 255)]
        private string $scopes,
    ) {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function refresh(string $encryptedToken, string $scopes): void
    {
        $this->encryptedToken = $encryptedToken;
        $this->scopes = $scopes;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getLogin(): string
    {
        return $this->login;
    }

    public function getEncryptedToken(): string
    {
        return $this->encryptedToken;
    }

    /** @return list<string> */
    public function getScopes(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $this->scopes))));
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
