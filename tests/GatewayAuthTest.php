<?php

declare(strict_types=1);

namespace Gnango\Tests;

use Gnango\Catalog\Kernel as CatalogKernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;
use Gnango\Kernel\Tests\TestTokens;

/**
 * A service trusts the Keycloak token it checks itself, and the shop and role only as the gateway sets them: the same
 * rules as the Python services (see gateway/Caddyfile for the other half).
 */
final class GatewayAuthTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const USER = '0192e3a0-0000-7000-8000-000000000001';

    protected function createKernel(): ServiceKernel
    {
        return new CatalogKernel('test', true);
    }

    /** @param array<string, mixed> $claims */
    private function products(array $claims = [], ?string $token = null): array
    {
        $token ??= TestTokens::for(self::USER, $claims);

        return $this->call('GET', '/api/v1/products', null, ['Authorization' => 'Bearer '.$token, 'X-Gnango-Shop-Id' => self::SHOP, 'X-Gnango-Role' => 'owner']);
    }

    public function testAValidTokenWithTheGatewaysShopContextIsAccepted(): void
    {
        [$status] = $this->products();
        self::assertSame(200, $status);
    }

    public function testHeadersWithoutATokenAreNotAnIdentity(): void
    {
        [$status, $error] = $this->call('GET', '/api/v1/products', null, ['X-Gnango-User-Id' => self::USER, 'X-Gnango-Shop-Id' => self::SHOP, 'X-Gnango-Role' => 'owner']);
        self::assertSame([401, 'UNAUTHENTICATED'], [$status, $error['code']]);
    }

    public function testExpiredForeignAndTamperedTokensAreRefused(): void
    {
        $past = time() - 3600;
        foreach ([
            'expired' => [['iat' => $past - 300, 'exp' => $past], null],
            'other issuer' => [['iss' => 'https://evil.example/realms/gnango'], null],
            'other audience' => [['aud' => 'another-api'], null],
            'not a user id' => [['sub' => 'service-account-x'], null],
            'garbage' => [[], 'not.a.token'],
        ] as $case => [$claims, $token]) {
            [$status, $error] = $this->products($claims, $token);
            self::assertSame([401, 'UNAUTHENTICATED'], [$status, $error['code'] ?? null], $case);
        }
        $parts = explode('.', TestTokens::for(self::USER));
        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
        $payload['sub'] = '0192e3a0-0000-7000-8000-0000000000ff'; // someone else, same signature
        $parts[1] = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        [$status] = $this->products([], implode('.', $parts));
        self::assertSame(401, $status, 'tampered');
    }

    public function testAShopRouteNeedsTheShopContextAndAdminComesFromTheTokenOnly(): void
    {
        [$status, $error] = $this->call('GET', '/api/v1/products', null, $this->signedIn(self::USER));
        self::assertSame([403, 'SHOP_CONTEXT_REQUIRED'], [$status, $error['code']]);

        [$status, $error] = $this->call('GET', '/api/v1/products', null, $this->signedIn(self::USER) + ['X-Gnango-Role' => 'admin']);
        self::assertSame([403, 'SHOP_CONTEXT_REQUIRED'], [$status, $error['code']], 'a role header does not make an administrator');
    }
}
