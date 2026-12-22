<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Application\Checkout;
use Gnango\Sales\Application\ManageOrders;
use Gnango\Sales\Application\ManualPayment;
use Gnango\Sales\Application\Payments\OnlinePayment;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\PaymentMethod;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The customer's side, without an account: the link of the order is the only key. */
#[AsController]
#[Route('/api/v1/public')]
final readonly class PublicOrderController
{
    public function __construct(private Checkout $checkout, private ManageOrders $manage, private ManualPayment $manualPayment, private OnlinePayment $onlinePayment)
    {
    }

    #[Route('/shops/{shopId}/orders', methods: ['POST'])]
    public function checkout(string $shopId, Request $request): JsonResponse
    {
        if (!Ids::isValid($shopId)) {
            throw new InvalidValue('shopId must be a UUID', 'shop_id');
        }
        $body = JsonBody::read($request);
        $channel = isset($body['channel']) && is_string($body['channel']) ? Channel::parse($body['channel']) : Channel::WEB;
        $option = isset($body['delivery_option']) && is_string($body['delivery_option']) ? DeliveryOption::parse($body['delivery_option']) : DeliveryOption::STANDARD;
        $order = ($this->checkout)($shopId, $channel, OrderInput::buyer($body), OrderInput::items($body), OrderInput::delivery($body), $option, OrderInput::note($body));

        return new JsonResponse($order->toArray(), 201, ['Location' => '/api/v1/public/orders/'.$order->token]);
    }

    #[Route('/orders/{token}', methods: ['GET'])]
    public function get(string $token): JsonResponse
    {
        return new JsonResponse($this->manage->viewPublic($token)->toArray());
    }

    #[Route('/orders/{token}/receipt', methods: ['GET'])]
    public function receipt(string $token): JsonResponse
    {
        return new JsonResponse($this->manage->publicReceipt($token));
    }

    /** The methods the customer can pay with, and the attempts so far. */
    #[Route('/orders/{token}/payment', methods: ['GET'])]
    public function payments(string $token): JsonResponse
    {
        $overview = $this->onlinePayment->overview($token);

        return new JsonResponse(['methods' => $overview['methods'], 'payments' => array_map(static fn ($p): array => $p->toArray(), $overview['payments'])]);
    }

    /** PayPal or a transfer (instructions, the owner confirms), or an online method (a checkout, the provider's webhook confirms). */
    #[Route('/orders/{token}/payment', methods: ['POST'])]
    public function pay(string $token, Request $request): JsonResponse
    {
        $method = PaymentMethod::parse(JsonBody::string(JsonBody::read($request), 'payment_method', 20));
        if ($method->online()) {
            $payment = $this->onlinePayment->start($token, $method);

            return new JsonResponse(['order' => $this->manage->viewPublic($token)->toArray(), 'payment' => $payment->toArray()], 201);
        }
        if (!$method->manual()) {
            throw new InvalidValue('this payment method is not available on this link', 'payment_method');
        }
        $started = $this->manualPayment->start($token, $method);

        return new JsonResponse(['order' => $started['order']->toArray(), 'instructions' => $started['instructions']]);
    }
}
