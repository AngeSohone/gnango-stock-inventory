<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Application\ManageOrders;
use Gnango\Sales\Application\ManualPayment;
use Gnango\Sales\Application\RecordShopSale;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PaymentMethod;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's side: a seller records a sale, the owner and sellers follow, ship and refund orders. */
#[AsController]
#[Route('/api/v1/orders')]
final readonly class OrderController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private RecordShopSale $recordShopSale,
        private ManageOrders $manage,
        private ManualPayment $manualPayment,
    ) {
    }

    #[Route('', methods: ['POST'])]
    public function record(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $channel = isset($body['channel']) && is_string($body['channel']) ? Channel::parse($body['channel']) : Channel::STORE;
        $order = ($this->recordShopSale)(
            $this->actors->resolve($request),
            $channel,
            OrderInput::buyer($body),
            OrderInput::items($body),
            PaymentMethod::parse(JsonBody::string($body, 'payment_method', 20)),
            OrderInput::note($body),
        );

        return new JsonResponse($order->toArray(), 201, ['Location' => '/api/v1/orders/'.$order->id]);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $status = $request->query->getString('status');
        $channel = $request->query->getString('channel');
        $customerId = $request->query->getString('customer_id');
        $orders = $this->manage->list(
            $this->actors->resolve($request),
            $status === '' ? null : (OrderStatus::tryFrom($status) ?? throw new InvalidValue('status must be created, paid, shipped or refunded', 'status')),
            $channel === '' ? null : Channel::parse($channel),
            $customerId === '' ? null : $this->id($customerId),
            $request->query->getInt('limit', 50),
        );

        return new JsonResponse(['items' => array_map(static fn (Order $o): array => $o->toArray(), $orders)]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->manage->get($this->actors->resolve($request), $this->id($id))->toArray());
    }

    #[Route('/{id}/receipt', methods: ['GET'])]
    public function receipt(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->manage->receipt($this->actors->resolve($request), $this->id($id)));
    }

    #[Route('/{id}/payment-confirmation', methods: ['POST'])]
    public function confirmPayment(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->manualPayment->confirm($this->actors->resolve($request), $this->id($id))->toArray());
    }

    #[Route('/{id}/shipment', methods: ['POST'])]
    public function ship(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $url = isset($body['tracking_url']) && is_string($body['tracking_url']) ? $body['tracking_url'] : null;
        $order = $this->manage->ship($this->actors->resolve($request), $this->id($id), JsonBody::string($body, 'carrier', 60), JsonBody::string($body, 'tracking_code', 80), $url);

        return new JsonResponse($order->toArray());
    }

    #[Route('/{id}/refund', methods: ['POST'])]
    public function refund(string $id, Request $request): JsonResponse
    {
        $reason = JsonBody::string(JsonBody::read($request), 'reason', 200);

        return new JsonResponse($this->manage->refund($this->actors->resolve($request), $this->id($id), $reason)->toArray());
    }

    private function id(string $id): string
    {
        return Ids::isValid($id) ? $id : throw new InvalidValue('id must be a UUID', 'id');
    }
}
