<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Application\Payments\ConfirmPayment;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentStatus;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

/** The back office: orders, payments and sales of the shop, what the owner or a seller does with an order, and the worker that closes overdue ones. */
final readonly class OrderDesk
{
    public function __construct(
        private OrderRepository $orders,
        private PaymentRepository $payments,
        private SaleRepository $sales,
        private ShopRepository $shops,
        private ConfirmPayment $confirm,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @return list<Order> */
    public function list(Actor $actor, ?OrderStatus $status, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): array => $this->orders->search($shopId, $status, $channel, $customerId, $after, Customers::page($limit)));
    }

    public function get(Actor $actor, string $id): OrderView
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id): OrderView {
            $order = $this->orders->get($shopId, $id) ?? throw new NotFound('order not found');

            return new OrderView($order, $this->shops->get($shopId) ?? new ShopProfile($shopId), $this->payments->forOrder($shopId, $id), $this->sales->forOrder($shopId, $id));
        });
    }

    /** The carrier and tracking code of a paid order: the customer is emailed (`sales.order.shipped.v1`). The same code again changes nothing. */
    public function ship(Actor $actor, string $id, string $carrier, string $trackingCode, ?string $trackingUrl): Order
    {
        $actor->require(Permission::ORDERS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $carrier, $trackingCode, $trackingUrl): Order {
            $order = $this->orders->get($shopId, $id, lock: true) ?? throw new NotFound('order not found');
            if ($order->ship($carrier, $trackingCode, $trackingUrl, $this->clock->now())) {
                $this->orders->save($order);
                $this->events->publish($order->pullEvents());
            }

            return $order;
        });
    }

    /** Côte d'Ivoire, pay on delivery: who delivers and what they are paid, before the courier's link. */
    public function assignCourier(Actor $actor, string $id, string $phone, int $fee): Order
    {
        $actor->require(Permission::ORDERS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $phone, $fee): Order {
            $order = $this->orders->get($shopId, $id, lock: true) ?? throw new NotFound('order not found');
            $shop = $this->shops->get($shopId);
            $order->assignCourier(Phone::normalise($phone, $shop?->country), $fee);
            $this->orders->save($order);

            return $order;
        });
    }

    /** The shop paid the courier (outside Gnango): the order no longer shows an amount to hand over. */
    public function settleCourier(Actor $actor, string $id): Order
    {
        $actor->require(Permission::ORDERS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id): Order {
            $order = $this->orders->get($shopId, $id, lock: true) ?? throw new NotFound('order not found');
            $order->settleCourier($this->clock->now());
            $this->orders->save($order);

            return $order;
        });
    }

    /** The owner checked their PayPal or bank account: the money arrived. The order becomes a sale with its receipt, like any paid order. */
    public function confirmManualPayment(Actor $actor, string $id): Order
    {
        $actor->require(Permission::ORDERS_MANAGE);
        $shopId = $actor->shop();
        $waiting = $this->unitOfWork->transactional($shopId, function () use ($shopId, $id): array {
            $this->orders->get($shopId, $id) ?? throw new NotFound('order not found');
            $waiting = array_values(array_filter($this->payments->forOrder($shopId, $id), static fn (Payment $p): bool => $p->pending() && $p->method->manual()));
            if ($waiting === []) {
                throw new InvalidOrderState('no PayPal or bank payment is waiting for this order');
            }

            return $waiting;
        });
        ($this->confirm)($shopId, $waiting[array_key_last($waiting)]->id, true); // the way the customer chose last

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $waiting): Order {
            foreach (array_slice($waiting, 0, -1) as $other) { // the customer tried another way too: it is not needed any more
                $stale = $this->payments->get($shopId, $other->id, lock: true);
                if ($stale !== null && $stale->pending()) {
                    $stale->fail('paid another way');
                    $this->payments->save($stale);
                }
            }

            return $this->orders->get($shopId, $id) ?? throw new NotFound('order not found');
        });
    }

    public function cancel(Actor $actor, string $id, ?string $reason): Order
    {
        $actor->require(Permission::ORDERS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $reason): Order {
            $order = $this->orders->get($shopId, $id, lock: true) ?? throw new NotFound('order not found');
            $pending = array_values(array_filter($this->payments->forOrder($shopId, $id), static fn (Payment $p): bool => $p->pending()));
            foreach ($pending as $payment) {
                if (!$payment->method->manual()) {
                    throw new InvalidOrderState('a payment is in progress: wait for its result');
                }
            }
            foreach ($pending as $payment) { // a transfer the owner is not waiting for any more
                $payment->fail('cancelled');
                $this->payments->save($payment);
            }
            $order->cancel(trim((string) $reason) !== '' ? trim((string) $reason) : 'cancelled');
            $this->orders->save($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }

    /** @return list<Payment> */
    public function payments(Actor $actor, ?PaymentStatus $status, ?string $after, int $limit): array
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): array => $this->payments->search($shopId, $status, $after, Customers::page($limit)));
    }

    /** @return list<Sale> */
    public function sales(Actor $actor, ?Channel $channel, ?string $customerId, ?string $after, int $limit): array
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): array => $this->sales->search($shopId, $channel, $customerId, $after, Customers::page($limit)));
    }

    public function sale(Actor $actor, string $id): Sale
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): Sale => $this->sales->get($shopId, $id) ?? throw new NotFound('sale not found'));
    }

    /** Worker, every minute: open orders past their deadline are closed (inventory gives the units back). */
    public function expireOverdue(int $batch = 200): int
    {
        $now = $this->clock->now();
        $due = $this->unitOfWork->system(fn (): array => array_map(static fn (Order $o): array => [$o->shopId, $o->id], $this->orders->overdue($now, $batch)));
        foreach ($due as [$shopId, $orderId]) {
            $this->unitOfWork->transactional($shopId, function () use ($shopId, $orderId, $now): void {
                $order = $this->orders->get($shopId, $orderId, lock: true);
                if ($order === null || !$order->isOverdue($now)) {
                    return; // paid meanwhile
                }
                foreach ($this->payments->forOrder($shopId, $orderId) as $p) {
                    if ($p->pending()) {
                        return; // a payment is still in progress at the provider
                    }
                }
                $order->expire($now);
                $this->orders->save($order);
                $this->events->publish($order->pullEvents());
            });
        }

        return count($due);
    }
}
