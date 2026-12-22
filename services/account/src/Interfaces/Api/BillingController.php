<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\Billing;
use Gnango\Account\Application\GetShop;
use Gnango\Account\Domain\Plan;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Security\Permission;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The owner's plan: what it includes, what it costs, and paying for it online. A blocked shop still reaches these. */
#[AsController]
#[Route('/api/v1/shop')]
final readonly class BillingController
{
    public function __construct(private GatewayActorResolver $actors, private GetShop $getShop, private Billing $billing, private Clock $clock)
    {
    }

    #[Route('/subscription', methods: ['GET'])]
    public function subscription(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $actor->require(Permission::SHOP_READ);

        $shop = ($this->getShop)($actor, $actor->shop());

        return new JsonResponse($shop->subscription($this->clock->now()), 200, ['ETag' => IfMatch::etag($shop->subscriptionVersion()), 'Cache-Control' => 'no-store']);
    }

    #[Route('/billing', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        return new JsonResponse($this->billing->overview($this->actors->resolve($request)));
    }

    /** The owner pays the plan online (SPI in the UEMOA, Stripe elsewhere): open `checkout_url`. */
    #[Route('/billing/payments', methods: ['POST'])]
    public function pay(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $months = $body['months'] ?? null;
        if (!is_int($months)) {
            throw new InvalidValue('months is a whole number from 1 to 24', 'months');
        }
        $payment = $this->billing->start($this->actors->resolve($request), Plan::parse(JsonBody::string($body, 'plan', 20)), $months);

        return new JsonResponse($payment->toArray(), 201);
    }

    /** Development only: the sandbox checkout reports the payment as paid or failed. */
    #[Route('/billing/sandbox/{paymentId}', methods: ['POST'])]
    public function sandbox(string $paymentId, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        if (!is_bool($body['paid'] ?? null)) {
            throw new InvalidValue('paid is true or false', 'paid');
        }

        return new JsonResponse($this->billing->sandbox($this->actors->resolve($request), $paymentId, $body['paid'])->toArray());
    }
}
