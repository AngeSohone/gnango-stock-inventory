<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\Sealer;

/** Authenticated encryption with a key derived from the shared state key; the seal carries its time, so it expires. */
final readonly class SodiumSealer implements Sealer
{
    private string $key;

    public function __construct(string $stateKey, private Clock $clock)
    {
        $this->key = sodium_crypto_generichash('gnango-seal|'.$stateKey, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public function seal(string $secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($this->clock->now()->getTimestamp().'|'.$secret, $nonce, $this->key);

        return rtrim(strtr(base64_encode($nonce.$box), '+/', '-_'), '=');
    }

    public function open(string $sealed, int $ttlSeconds): ?string
    {
        $raw = base64_decode(strtr($sealed, '-_', '+/'), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
        if ($plain === false || !str_contains($plain, '|')) {
            return null;
        }
        [$at, $secret] = explode('|', $plain, 2);

        return ctype_digit($at) && $this->clock->now()->getTimestamp() - (int) $at <= $ttlSeconds ? $secret : null;
    }
}
