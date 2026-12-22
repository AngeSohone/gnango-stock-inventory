<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Application\CancelOrder;
use Gnango\Sales\Application\ListOrders;
use Gnango\Sales\Application\PayOrder;
use Gnango\Sales\Application\PlaceOrder;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\PaymentMethod;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/orders')]
final readonly class OrderController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private PlaceOrder $placeOrder,
        private PayOrder $payOrder,
        private CancelOrder $cancelOrder,
        private ListOrders $listOrders,
    ) {
    }

    #[Route('', methods: ['POST'])]
    public function place(Request $request): JsonResponse
    {
        $raw = JsonBody::read($request)['lines'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidValue('lines must be a list of {variant_id, quantity}', 'lines');
        }
        $items = [];
        foreach ($raw as $line) {
            if (!is_array($line) || !is_string($line['variant_id'] ?? null) || !Ids::isValid($line['variant_id']) || !is_int($line['quantity'] ?? null)) {
                throw new InvalidValue('each line needs a variant_id (UUID) and a whole quantity', 'lines');
            }
            $items[] = ['variant_id' => $line['variant_id'], 'quantity' => $line['quantity']];
        }
        $order = ($this->placeOrder)($this->actors->resolve($request), $items);

        return new JsonResponse($order->toArray(), 201, ['Location' => '/api/v1/orders/'.$order->id]);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $orders = ($this->listOrders)($this->actors->resolve($request), $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (Order $o): array => $o->toArray(), $orders)]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->listOrders->one($this->actors->resolve($request), $this->id($id))->toArray());
    }

    #[Route('/{id}/payment', methods: ['POST'])]
    public function pay(string $id, Request $request): JsonResponse
    {
        $method = PaymentMethod::parse(JsonBody::string(JsonBody::read($request), 'payment_method', 20));

        return new JsonResponse(($this->payOrder)($this->actors->resolve($request), $this->id($id), $method)->toArray());
    }

    #[Route('/{id}/cancellation', methods: ['POST'])]
    public function cancel(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(($this->cancelOrder)($this->actors->resolve($request), $this->id($id))->toArray());
    }

    private function id(string $id): string
    {
        return Ids::isValid($id) ? $id : throw new InvalidValue('id must be a UUID', 'id');
    }
}
