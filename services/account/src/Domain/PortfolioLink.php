<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/**
 * Signed, expiring links to the private portfolio. A link carries its own expiry and an HMAC-SHA256 signature made with a server
 * secret: nothing is stored, nothing can be forged, and a link stops working by itself. Format: `v1.<expires epoch>.<nonce>.<signature>`.
 */
final class PortfolioLink
{
    public const TTL = '+24 hours';
    public const VALID = 'valid';
    public const EXPIRED = 'expired';
    public const INVALID = 'invalid';

    /** @return array{string, \DateTimeImmutable} the token and when it stops working */
    public static function issue(string $secret, \DateTimeImmutable $now): array
    {
        $expires = new \DateTimeImmutable('@'.$now->modify(self::TTL)->getTimestamp()); // whole seconds, in UTC
        $payload = 'v1.'.$expires->getTimestamp().'.'.bin2hex(random_bytes(8));

        return [$payload.'.'.self::sign($secret, $payload), $expires];
    }

    /** The signature is checked first, so an unsigned or altered token never learns anything about expiry. */
    public static function check(string $secret, string $token, \DateTimeImmutable $now): string
    {
        $parts = explode('.', $token);
        if ($secret === '' || count($parts) !== 4 || $parts[0] !== 'v1' || preg_match('/^\d{1,12}$/', $parts[1]) !== 1) {
            return self::INVALID;
        }
        if (!hash_equals(self::sign($secret, implode('.', array_slice($parts, 0, 3))), $parts[3])) {
            return self::INVALID;
        }

        return $now->getTimestamp() < (int) $parts[1] ? self::VALID : self::EXPIRED;
    }

    private static function sign(string $secret, string $payload): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $secret, true)), '+/', '-_'), '=');
    }
}
