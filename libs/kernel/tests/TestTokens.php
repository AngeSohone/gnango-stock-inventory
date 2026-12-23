<?php

declare(strict_types=1);

namespace Gnango\Kernel\Tests;

use Firebase\JWT\JWT;

/**
 * Access tokens for the tests, signed like Keycloak's (RS256, issuer, `gnango-api` audience) with a key pair made once per
 * test run: the services are given its public key through `JWT_PUBLIC_KEY_PEM`, so no Keycloak is needed.
 */
final class TestTokens
{
    public const ISSUER = 'http://localhost:8080/realms/gnango';

    private static ?string $private = null;
    private static ?string $public = null;

    public static function publicKey(): string
    {
        self::keys();

        return (string) self::$public;
    }

    /** Points the services (booted after this call) at the test key. */
    public static function install(): void
    {
        $_SERVER['JWT_PUBLIC_KEY_PEM'] = $_ENV['JWT_PUBLIC_KEY_PEM'] = self::publicKey();
    }

    /** @param array<string, mixed> $claims added to (or replacing) the usual ones */
    public static function for(string $user, array $claims = []): string
    {
        self::keys();
        $now = time();

        return JWT::encode($claims + [
            'iss' => self::ISSUER,
            'aud' => ['gnango-api', 'account'],
            'sub' => $user,
            'iat' => $now,
            'exp' => $now + 300,
            'realm_access' => ['roles' => ['default-roles-gnango']],
        ], (string) self::$private, 'RS256');
    }

    private static function keys(): void
    {
        if (self::$private !== null) {
            return;
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        \assert($key !== false);
        openssl_pkey_export($key, $private);
        $details = openssl_pkey_get_details($key);
        \assert(is_array($details));
        [self::$private, self::$public] = [(string) $private, (string) $details['key']];
    }
}
