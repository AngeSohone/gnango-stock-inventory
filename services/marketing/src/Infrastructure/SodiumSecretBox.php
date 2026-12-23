<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\SecretBox;

/**
 * libsodium secretbox (XSalsa20-Poly1305). Several keys can be configured, newest first: new tokens are sealed with the first,
 * stored ones open with any, so keys rotate without downtime. Keys are base64 of at least 16 random bytes.
 */
final class SodiumSecretBox implements SecretBox
{
    /** Development only: the container refuses it in production. */
    public const DEV_KEY = 'bWFya2V0aW5nLWRldi1vbmx5LW5vdC1hLXNlY3JldCE=';

    /** @var list<string> */
    private array $keys = [];

    /** @param list<string> $base64Keys */
    public function __construct(array $base64Keys)
    {
        foreach ($base64Keys as $encoded) {
            $key = base64_decode(trim($encoded), true);
            if ($key === false || strlen($key) < 16) {
                throw new \InvalidArgumentException('an encryption key is base64 of at least 16 bytes');
            }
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

    public function open(string $sealed): ?string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        foreach ($this->keys as $key) {
            $plain = sodium_crypto_secretbox_open($box, $nonce, $key);
            if ($plain !== false) {
                return $plain;
            }
        }

        return null;
    }
}
