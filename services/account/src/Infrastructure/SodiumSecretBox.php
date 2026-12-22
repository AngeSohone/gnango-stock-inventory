<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\SecretBox;

/**
 * libsodium secretbox (XSalsa20-Poly1305). Several keys can be configured, newest first: new secrets are sealed with the first,
 * stored ones open with any, so keys rotate without downtime. Keys are 32 random bytes, base64-encoded.
 */
final class SodiumSecretBox implements SecretBox
{
    /** Development only: the container refuses it outside the dev and test environments. */
    public const DEV_KEY = 'Z25hbmdvLWRldi1vbmx5LW5vdC1hLXNlY3JldC1rZXk=';

    /** @var list<string> raw keys */
    private array $keys = [];

    /** @param list<string> $base64Keys */
    public function __construct(array $base64Keys)
    {
        foreach ($base64Keys as $encoded) {
            $key = base64_decode(trim($encoded), true);
            if ($key === false || strlen($key) < 16) {
                throw new \InvalidArgumentException('an encryption key is base64 of at least 16 bytes');
            }
            // any length is accepted and stretched to the 32 bytes secretbox needs
            $this->keys[] = sodium_crypto_generichash($key, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        }
        if ($this->keys === []) {
            throw new \InvalidArgumentException('at least one encryption key is required');
        }
    }

    public function seal(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($plaintext, $nonce, $this->keys[0]));
    }

    public function open(string $ciphertext): string
    {
        $raw = base64_decode($ciphertext, true);
        if ($raw !== false && strlen($raw) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            foreach ($this->keys as $key) {
                $plain = sodium_crypto_secretbox_open($box, $nonce, $key);
                if ($plain !== false) {
                    return $plain;
                }
            }
        }

        throw new \RuntimeException('an integration secret cannot be decrypted with the configured keys');
    }
}
