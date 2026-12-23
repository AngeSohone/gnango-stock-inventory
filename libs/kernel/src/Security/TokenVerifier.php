<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

use Firebase\JWT\JWT;
use Gnango\Kernel\Error\Unauthenticated;
use Gnango\Kernel\Id\Ids;

/**
 * Checks a Keycloak access token the way the Python services do: RS256 signature by one of the realm's keys, issuer,
 * audience (`gnango-api`), expiry with 30 s of leeway, `sub` a UUID. Every service checks it itself, even behind the
 * gateway (defense in depth).
 */
final readonly class TokenVerifier
{
    private const LEEWAY = 30;

    public function __construct(
        private SigningKeys $keys,
        private string $issuer,
        private string $audience,
    ) {
    }

    public function verify(#[\SensitiveParameter] string $token): Claims
    {
        $payload = $this->decode($token);
        if (($payload['iss'] ?? null) !== $this->issuer) {
            throw new Unauthenticated('invalid token: wrong issuer');
        }
        $audience = $payload['aud'] ?? [];
        if (!in_array($this->audience, is_array($audience) ? $audience : [$audience], true)) {
            throw new Unauthenticated('invalid token: not issued for this API');
        }
        foreach (['exp', 'iat', 'sub'] as $claim) {
            if (!isset($payload[$claim])) {
                throw new Unauthenticated("invalid token: no {$claim}");
            }
        }
        $subject = (string) $payload['sub'];
        if (!Ids::isValid($subject)) {
            throw new Unauthenticated('invalid token: the subject is not a user id');
        }
        $realm = $payload['realm_access'] ?? [];
        $roles = is_array($realm) && is_array($realm['roles'] ?? null) ? array_values(array_map('strval', $realm['roles'])) : [];

        return new Claims(
            strtolower($subject),
            is_string($payload['email'] ?? null) ? $payload['email'] : null,
            is_string($payload['name'] ?? null) ? $payload['name'] : null,
            $roles,
            ($payload['email_verified'] ?? false) === true,
        );
    }

    /** @return array<string, mixed> */
    private function decode(string $token): array
    {
        JWT::$leeway = self::LEEWAY;
        $keys = $this->keys->keys();
        try {
            return (array) json_decode((string) json_encode(JWT::decode($token, $keys)), true);
        } catch (\UnexpectedValueException $e) {
            if (is_array($keys) && str_contains($e->getMessage(), '"kid"')) {
                try { // a key Keycloak added since the set was cached
                    return (array) json_decode((string) json_encode(JWT::decode($token, $this->keys->keys(refresh: true))), true);
                } catch (\Throwable $again) {
                    throw new Unauthenticated('invalid token: '.$again->getMessage());
                }
            }
            throw new Unauthenticated('invalid token: '.$e->getMessage());
        } catch (\Throwable $e) {
            throw new Unauthenticated('invalid token: '.$e->getMessage());
        }
    }
}
