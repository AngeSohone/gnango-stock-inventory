<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Sales\Application\Checkout;
use Gnango\Sales\Application\OrderDesk;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentStatus;
use Gnango\Sales\Domain\Sale;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The back office: orders, payments, sales (with their receipts), sales in the shop. */
#[AsController]
#[Route('/api/v1')]
final readonly class OrderController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(private GatewayActorResolver $actors, private OrderDesk $desk, private Checkout $checkout)
    {
    }

    #[Route('/orders', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $status = self::enum($request, 'status', OrderStatus::class);
        $channel = self::enum($request, 'channel', Channel::class);
        $items = $this->desk->list($actor, $status, $channel, Params::queryUuid($request, 'customer_id'), $after, $limit);
        $body = Params::paged($items, $limit, Render::order(...), static fn (Order $o): string => $o->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), json_encode($body, JSON_THROW_ON_ERROR)]));
    }

    #[Route('/orders/{id}', requirements: self::ID, methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = Render::orderDetail($this->desk->get($actor, Params::uuid($id, 'id')));

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), json_encode($body, JSON_THROW_ON_ERROR)]));
    }

    #[Route('/orders/{id}/confirm-payment', requirements: self::ID, methods: ['POST'])]
    public function confirmPayment(string $id, Request $request): Response
    {
        return $this->order($request, $this->desk->confirmManualPayment($this->actors->resolve($request), Params::uuid($id, 'id')));
    }

    #[Route('/orders/{id}/cancel', requirements: self::ID, methods: ['POST'])]
    public function cancel(string $id, Request $request): Response
    {
        $body = trim($request->getContent()) === '' ? [] : JsonBody::read($request);

        return $this->order($request, $this->desk->cancel($this->actors->resolve($request), Params::uuid($id, 'id'), JsonBody::optionalString($body, 'reason', 200)));
    }

    #[Route('/orders/{id}/courier', requirements: self::ID, methods: ['PUT'])]
    public function courier(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $phone = JsonBody::string($body, 'phone', 30);
        $fee = Params::money($body, 'fee') ?? throw new InvalidValue('fee is required', 'fee');
        $this->desk->assignCourier($actor, Params::uuid($id, 'id'), $phone, $fee->amount);

        return $this->detail($actor, $id);
    }

    #[Route('/orders/{id}/shipment', requirements: self::ID, methods: ['PUT'])]
    public function ship(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $this->desk->ship($actor, Params::uuid($id, 'id'), JsonBody::string($body, 'carrier', 60), JsonBody::string($body, 'tracking_code', 80), JsonBody::optionalString($body, 'tracking_url', 300));

        return $this->detail($actor, $id);
    }

    #[Route('/orders/{id}/courier/settled', requirements: self::ID, methods: ['POST'])]
    public function settle(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $this->desk->settleCourier($actor, Params::uuid($id, 'id'));

        return $this->detail($actor, $id);
    }

    #[Route('/payments', methods: ['GET'])]
    public function payments(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $items = $this->desk->payments($actor, self::enum($request, 'status', PaymentStatus::class), $after, $limit);
        $body = Params::paged($items, $limit, Render::payment(...), static fn (Payment $p): string => $p->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), json_encode($body, JSON_THROW_ON_ERROR)]));
    }

    #[Route('/sales', methods: ['GET'])]
    public function sales(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $items = $this->desk->sales($actor, self::enum($request, 'channel', Channel::class), Params::queryUuid($request, 'customer_id'), $after, $limit);
        $body = Params::paged($items, $limit, static fn (Sale $s): array => Render::sale($s), static fn (Sale $s): string => $s->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), json_encode($body, JSON_THROW_ON_ERROR)]));
    }

    #[Route('/sales/{id}', requirements: self::ID, methods: ['GET'])]
    public function sale(string $id, Request $request): Response
    {
        $sale = $this->desk->sale($this->actors->resolve($request), Params::uuid($id, 'id'));

        return Conditional::json($request, Render::sale($sale), Conditional::strong($sale->version));
    }

    /** Paid at once in the shop (cash, mobile money). */
    #[Route('/sales', methods: ['POST'])]
    public function record(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $key = Params::idempotencyKey($request);
        $body = JsonBody::read($request);
        [$sale, $replayed] = $this->checkout->recordSale(
            $actor,
            $key,
            Params::saleLines($body),
            JsonBody::string($body, 'phone', 30),
            JsonBody::string($body, 'name', 120),
            PaymentMethod::parse(JsonBody::string($body, 'method', 20)),
            Channel::parse(JsonBody::optionalString($body, 'channel', 20) ?? 'store'),
            JsonBody::optionalString($body, 'social_handle', 200),
            JsonBody::optionalString($body, 'note', 500),
        );

        return new JsonResponse(Render::sale($sale), 201, ['Cache-Control' => Conditional::NO_STORE] + ($replayed ? ['Idempotency-Replayed' => 'true'] : []));
    }

    /** A vendor rings up products and the customer pays online. */
    #[Route('/sales/checkout', methods: ['POST'])]
    public function startCheckout(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $key = Params::idempotencyKey($request);
        $body = JsonBody::read($request);
        $fee = Params::money($body, 'courier_fee');
        [$order, $replayed] = $this->checkout->startShopCheckout(
            $actor,
            $key,
            Params::saleLines($body),
            JsonBody::string($body, 'phone', 30),
            JsonBody::string($body, 'name', 120),
            Channel::parse(JsonBody::optionalString($body, 'channel', 20) ?? 'store'),
            JsonBody::optionalString($body, 'social_handle', 200),
            JsonBody::optionalString($body, 'note', 500),
            Params::delivery($body, false),
            DeliveryOption::parse(JsonBody::optionalString($body, 'delivery_option', 20) ?? 'standard'),
            JsonBody::flag($body, 'pay_on_delivery'),
            JsonBody::optionalString($body, 'courier_phone', 30),
            $fee?->amount,
            JsonBody::optionalString($body, 'email', 200),
            Params::language($body),
        );

        return new JsonResponse(Render::shopCheckout($order), 201, ['Cache-Control' => Conditional::NO_STORE] + ($replayed ? ['Idempotency-Replayed' => 'true'] : []));
    }

    private function order(Request $request, Order $order): Response
    {
        return Conditional::json($request, Render::order($order), Conditional::strong($order->version), Conditional::NO_STORE);
    }

    private function detail(\Gnango\Kernel\Security\Actor $actor, string $id): JsonResponse
    {
        return new JsonResponse(Render::orderDetail($this->desk->get($actor, Params::uuid($id, 'id'))), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return ?T
     */
    private static function enum(Request $request, string $name, string $enum): ?\BackedEnum
    {
        $value = $request->query->get($name);
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $enum::tryFrom($value) ?? throw new InvalidValue("unknown {$name}", $name);
    }
}
