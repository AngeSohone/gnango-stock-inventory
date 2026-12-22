<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use Symfony\Component\HttpFoundation\Request;

/**
 * The gateway authenticates the token with Keycloak and sets X-Gnango-User-Id / -Shop-Id / -Role itself,
 * dropping any copy sent by the client. A service therefore only reads them; it must never be reachable
 * except through the gateway (private network).
 */
final class GatewayActorResolver
{
    public function resolve(Request $request): Actor
    {
        $user = (string) $request->headers->get('X-Gnango-User-Id', '');
        $role = Role::tryFrom((string) $request->headers->get('X-Gnango-Role', ''));
        $shop = $request->headers->get('X-Gnango-Shop-Id');
        if ($user === '' || !Ids::isValid($user) || $role === null) {
            throw new PermissionDenied('authentication required');
        }
        if ($shop !== null && !Ids::isValid($shop)) {
            throw new PermissionDenied('invalid shop');
        }

        return new Actor($user, $shop, $role);
    }
}
