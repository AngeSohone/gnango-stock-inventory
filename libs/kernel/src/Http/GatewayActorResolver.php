<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\ShopContextRequired;
use Gnango\Kernel\Error\Unauthenticated;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Claims;
use Gnango\Kernel\Security\Identity;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Security\TokenVerifier;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who is calling, as the Python services see it. The user comes from the Keycloak access token (`Authorization: Bearer`),
 * which every service checks itself. The shop and the role in it come from the gateway: it asks account's
 * `/api/v1/authz` about the client's `X-Shop-Id`, sets `X-Gnango-Shop-Id` / `X-Gnango-Role`, and drops any copy the
 * client sent. A service must therefore only be reachable through the gateway (private network).
 */
final readonly class GatewayActorResolver
{
    public const SHOP_HEADER = 'X-Gnango-Shop-Id';
    public const ROLE_HEADER = 'X-Gnango-Role';
    private const CLAIMS = '_gnango_claims';

    public function __construct(private TokenVerifier $tokens)
    {
    }

    /** The caller in a shop (owner, vendor); a platform administrator outside any shop (admin routes). */
    public function resolve(Request $request): Actor
    {
        $claims = $this->claims($request);
        $shop = $request->headers->get(self::SHOP_HEADER);
        $role = $request->headers->get(self::ROLE_HEADER);
        if (($shop === null || $shop === '') && ($role === null || $role === '' || $role === Role::ADMIN->value) && $claims->isAdmin()) {
            return new Actor($claims->subject, null, Role::ADMIN);
        }
        $known = Role::tryFrom((string) $role);
        if ($shop === null || !Ids::isValid($shop) || $known === null || $known === Role::ADMIN) {
            throw new ShopContextRequired('no shop context: call through the gateway with an X-Shop-Id header');
        }

        return new Actor($claims->subject, strtolower($shop), $known);
    }

    /** The user without a shop (their shops, opening one, accepting an invitation, the gateway's authz): all from the token. */
    public function identity(Request $request): Identity
    {
        $claims = $this->claims($request);
        $email = trim((string) $claims->email);
        $name = trim((string) $claims->name);

        return new Identity($claims->subject, $email === '' ? null : mb_strtolower($email), $name === '' ? null : $name, $claims->emailVerified, $claims->isAdmin());
    }

    public function claims(Request $request): Claims
    {
        $known = $request->attributes->get(self::CLAIMS);
        if ($known instanceof Claims) {
            return $known;
        }
        $header = (string) $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m) !== 1) {
            throw new Unauthenticated('missing bearer token');
        }
        $claims = $this->tokens->verify($m[1]);
        $request->attributes->set(self::CLAIMS, $claims);

        return $claims;
    }
}
