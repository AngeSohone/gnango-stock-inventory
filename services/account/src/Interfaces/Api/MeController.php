<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\Authorize;
use Gnango\Account\Application\MyShops;
use Gnango\Account\Domain\Markets;
use Gnango\Account\Domain\ShopSuspended;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Id\Ids;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The signed-in user (their shops), the gateway's per-request decision, and what the apps need before anyone signs in. */
#[AsController]
#[Route('/api/v1')]
final readonly class MeController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private MyShops $myShops,
        private Authorize $authorize,
        private string $minSupportedAppVersion,
    ) {
    }

    #[Route('/me', methods: ['GET'])]
    public function me(Request $request): JsonResponse
    {
        $who = $this->actors->identity($request);

        return new JsonResponse([
            'user_id' => $who->userId,
            'email' => $who->email,
            'name' => $who->name,
            'is_admin' => $who->isAdmin,
            'shops' => array_map(static fn (array $m): array => [
                'shop_id' => $m['shop']->id,
                'name' => $m['shop']->name(),
                'role' => $m['role']->value,
                'market' => $m['shop']->market()->value,
                'currency' => $m['shop']->currency()->value,
            ], ($this->myShops)($who->userId)),
        ]);
    }

    /**
     * The gateway's forward-auth: the user (from the token) and `X-Shop-Id` become a role. With `X-Forwarded-Uri` a blocked
     * shop (plan expired, or suspended) is refused with 403 SHOP_SUSPENDED except for its billing.
     */
    #[Route('/authz', methods: ['GET'])]
    public function authz(Request $request): JsonResponse
    {
        $who = $this->actors->identity($request);
        $shopId = (string) $request->headers->get('X-Shop-Id', '');
        if (!Ids::isValid($shopId)) {
            throw new InvalidValue('X-Shop-Id is the id of a shop', 'x-shop-id');
        }
        $decision = ($this->authorize)($who->userId, $shopId);
        $uri = $request->headers->get('X-Forwarded-Uri');
        if ($decision['blocked'] === true && $uri !== null && !Authorize::reachableWhenBlocked((string) $request->headers->get('X-Forwarded-Method', 'GET'), $uri)) {
            throw new ShopSuspended($decision['status'] === 'suspended' ? 'this shop has been suspended by Gnango' : 'this shop is suspended: renew its plan to use it again');
        }

        return new JsonResponse($decision, 200, ['X-Gnango-Shop-Id' => $shopId, 'X-Gnango-Role' => (string) $decision['role'], 'Cache-Control' => 'no-store']);
    }

    #[Route('/meta/countries', methods: ['GET'])]
    public function countries(): JsonResponse
    {
        return new JsonResponse(array_map(Markets::profile(...), Markets::supported()), 200, ['Cache-Control' => 'public, max-age=3600']);
    }

    #[Route('/meta/client-config', methods: ['GET'])]
    public function clientConfig(): JsonResponse
    {
        return new JsonResponse(['api_versions' => ['v1'], 'min_supported_app_version' => $this->minSupportedAppVersion], 200, ['Cache-Control' => 'public, max-age=300']);
    }
}
