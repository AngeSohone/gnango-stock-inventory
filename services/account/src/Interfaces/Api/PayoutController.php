<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\PayoutAccounts;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** Where the shop is paid: the account the owner types, and the PayPal and Stripe connections. All owner-only. */
#[AsController]
#[Route('/api/v1')]
final readonly class PayoutController
{
    public function __construct(private GatewayActorResolver $actors, private PayoutAccounts $payouts, private Clock $clock)
    {
    }

    /** SPI (UEMOA) or Stripe (elsewhere), by market. Online payments stay off until an owner confirms from the emailed link. */
    #[Route('/shop/payout-account', methods: ['PUT'])]
    public function submit(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $subscription = $this->payouts->submit($this->actors->resolve($request), JsonBody::string($body, 'account_id', 120), IfMatch::version($request));

        return $this->subscription($subscription);
    }

    /** The emailed link, opened by whoever holds it: no sign-in, the secret in it is the credential (once, 24 hours). */
    #[Route('/meta/payout-confirmations/{token}', methods: ['POST'])]
    public function confirm(string $token): JsonResponse
    {
        return $this->subscription($this->payouts->confirm($token));
    }

    #[Route('/shop/paypal/connect', methods: ['POST'])]
    public function startPaypal(Request $request): JsonResponse
    {
        return new JsonResponse(['url' => $this->payouts->startPaypal($this->actors->resolve($request))], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/shop/paypal/connect/check', methods: ['POST'])]
    public function checkPaypal(Request $request): JsonResponse
    {
        [$ready, $shop] = $this->payouts->finishPaypal($this->actors->resolve($request));

        return new JsonResponse(['ready' => $ready, 'connected' => $shop->paypalMerchantId() !== null], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/shop/paypal/connect', methods: ['DELETE'])]
    public function disconnectPaypal(Request $request): Response
    {
        $this->payouts->disconnectPaypal($this->actors->resolve($request));

        return new Response(null, 204);
    }

    #[Route('/shop/stripe/onboarding', methods: ['POST'])]
    public function startStripe(Request $request): JsonResponse
    {
        return new JsonResponse(['url' => $this->payouts->startStripe($this->actors->resolve($request))], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/shop/stripe/onboarding/check', methods: ['POST'])]
    public function checkStripe(Request $request): JsonResponse
    {
        [$ready, $shop] = $this->payouts->finishStripe($this->actors->resolve($request));

        return new JsonResponse(['ready' => $ready, 'subscription' => $shop->subscription($this->clock->now())], 200, ['Cache-Control' => 'no-store', 'ETag' => IfMatch::etag($shop->subscriptionVersion())]);
    }

    /** @param array<string, mixed> $subscription */
    private function subscription(array $subscription): JsonResponse
    {
        $version = $subscription['version'] ?? 0;

        return new JsonResponse($subscription, 200, ['Cache-Control' => 'no-store', 'ETag' => IfMatch::etag(is_int($version) ? $version : 0)]);
    }
}
