<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Authenticated encryption (libsodium secretbox) for tokens stored in the database.
 * The key comes from the Symfony secrets vault (GITHUB_TOKEN_ENCRYPTION_KEY): encrypted in the repo,
 * readable only where the vault decryption key is (the prod one never leaves the server).
 */
final readonly class TokenCipher
{
    private string $key;

    public function __construct(#[Autowire(env: 'GITHUB_TOKEN_ENCRYPTION_KEY')] string $secret)
    {
        if (\strlen($secret) < 32) {
            throw new \LogicException('GITHUB_TOKEN_ENCRYPTION_KEY must be a random secret (bin/console secrets:set GITHUB_TOKEN_ENCRYPTION_KEY --random).');
        }
        // Any secret string → a 32-byte key, domain-separated from other uses of the secret.
        $this->key = sodium_crypto_generichash('phpdociris-github-token-v1', $secret, \SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return sodium_bin2base64($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key), \SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    /** null when the value was tampered with or encrypted with another key (the user just logs in again). */
    public function decrypt(string $encrypted): ?string
    {
        try {
            $raw = sodium_base642bin($encrypted, \SODIUM_BASE64_VARIANT_ORIGINAL);
        } catch (\SodiumException) {
            return null;
        }
        if (\strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);

        return false === $plain ? null : $plain;
    }
}
