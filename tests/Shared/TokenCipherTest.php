<?php

declare(strict_types=1);

namespace App\Tests\Shared;

use App\Shared\Domain\Entity\GitHubAccount;
use App\Shared\Infrastructure\Security\GitHubCredentials;
use App\Shared\Infrastructure\Security\TokenCipher;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TokenCipherTest extends KernelTestCase
{
    private const string KEY = 'a-random-secret-of-at-least-32-characters!!';

    public function testRoundTripAndEveryCiphertextIsDifferent(): void
    {
        $cipher = new TokenCipher(self::KEY);

        $a = $cipher->encrypt('gho_secret');
        $b = $cipher->encrypt('gho_secret');

        self::assertNotSame($a, $b, 'random nonce');
        self::assertStringNotContainsString('gho_secret', $a);
        self::assertSame('gho_secret', $cipher->decrypt($a));
    }

    public function testTamperedValueOrOtherKeyGivesNull(): void
    {
        $encrypted = new TokenCipher(self::KEY)->encrypt('gho_secret');

        self::assertNull(new TokenCipher(self::KEY.'-other')->decrypt($encrypted));
        self::assertNull(new TokenCipher(self::KEY)->decrypt(substr($encrypted, 0, -4).'AAAA'));
        self::assertNull(new TokenCipher(self::KEY)->decrypt('not base64 !'));
    }

    public function testAWeakKeyIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        new TokenCipher('short');
    }

    public function testTokensAreStoredEncryptedAndRefreshedPerUser(): void
    {
        $credentials = self::getContainer()->get(GitHubCredentials::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $credentials->store('octocat', 'gho_first', 'read:user,user:email');
        self::assertFalse($credentials->canPublish('octocat'), 'No public_repo scope yet');

        $credentials->store('octocat', 'gho_second', 'read:user,user:email,public_repo');
        self::assertTrue($credentials->canPublish('octocat'));
        self::assertSame('gho_second', $credentials->tokenFor('octocat'));
        self::assertNull($credentials->tokenFor('someone-else'));
        self::assertNull($credentials->tokenFor(null));

        $rows = $em->getRepository(GitHubAccount::class)->findAll();
        self::assertCount(1, $rows);
        self::assertStringNotContainsString('gho_second', $rows[0]->getEncryptedToken(), 'Never stored in clear');
    }
}
