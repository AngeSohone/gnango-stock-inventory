<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Clock\Clock;
use Gnango\Marketing\Application\Signer;

/** `payload.signature`, signature = HMAC-SHA256(key, payload). Expiry is part of the payload. */
final readonly class HmacSigner implements Signer
{
    public function __construct(private string $key, private Clock $clock)
    {
    }

    public function sign(array $payload, int $ttlSeconds): string
    {
        $payload['exp'] = $this->clock->now()->getTimestamp() + $ttlSeconds;
        ksort($payload);
        $body = self::b64(json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        return $body.'.'.$this->mac($body);
    }

    public function verify(string $token): ?array
    {
        [$body, , $mac] = array_pad(explode('.', $token, 2), 3, '');
        $mac = explode('.', $token, 2)[1] ?? '';
        if ($body === '' || $mac === '' || !hash_equals($this->mac($body), $mac)) {
            return null;
        }
        $payload = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
        if (!is_array($payload) || (int) ($payload['exp'] ?? 0) < $this->clock->now()->getTimestamp()) {
            return null;
        }

        return $payload;
    }

    private function mac(string $body): string
    {
        return self::b64(hash_hmac('sha256', $body, $this->key, true));
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
