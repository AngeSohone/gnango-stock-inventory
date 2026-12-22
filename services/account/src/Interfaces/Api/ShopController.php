<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\ChangeSubscription;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\GetShop;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\SubscriptionStatus;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/shops')]
final readonly class ShopController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private CreateShop $createShop,
        private ChangeSubscription $changeSubscription,
        private GetShop $getShop,
    ) {
    }

    /**
     * An administrator opens a shop (its owner joins by invitation); with SELF_SERVICE_SHOPS on, any signed-in user with a
     * verified email opens their own and becomes its owner.
     */
    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $types = $body['product_types'] ?? [];
        if (!is_array($types) || !array_is_list($types)) {
            throw new InvalidValue('product_types is a list', 'product_types');
        }
        $shop = ($this->createShop)(
            $this->actors->identity($request),
            JsonBody::string($body, 'name', 120),
            JsonBody::string($body, 'country', 2),
            JsonBody::optionalString($body, 'currency', 3),
            $types,
            JsonBody::optionalString($body, 'slug', 40),
        );

        return new JsonResponse($shop->toArray(), 201, ['Location' => '/api/v1/shops/'.$shop->id]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(($this->getShop)($this->actors->resolve($request), $id)->toArray());
    }

    /**
     * The administrator sets the whole subscription (plan, status, end of period, payout accounts). The same call again
     * re-sends the state to the other services (shops created before subscriptions existed).
     */
    #[Route('/{id}/subscription', methods: ['PUT'])]
    public function subscription(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $text = static function (string $key) use ($body): ?string {
            $value = $body[$key] ?? null;
            if ($value !== null && !is_string($value)) {
                throw new InvalidValue("{$key} must be text", $key);
            }

            return $value;
        };
        $endsAt = $text('ends_at');
        try {
            $ends = $endsAt === null || $endsAt === '' ? null : new \DateTimeImmutable($endsAt);
        } catch (\Exception) {
            throw new InvalidValue('ends_at is a date and time like 2027-01-31T23:59:59+00:00', 'ends_at');
        }
        $shop = ($this->changeSubscription)(
            $this->actors->resolve($request),
            $id,
            Plan::parse(JsonBody::string($body, 'plan', 20)),
            SubscriptionStatus::parse(JsonBody::string($body, 'status', 20)),
            $ends,
            $text('stripe_account_id'),
            $text('spi_merchant_id'),
            $text('paypal_merchant_id'),
        );

        return new JsonResponse($shop->toArray());
    }
}
