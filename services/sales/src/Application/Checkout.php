<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\Order;

/** An order from the payment page (no seller): created, waiting for the customer to pay. The delivery fee is the shop's, never the client's. */
final readonly class Checkout
{
    public function __construct(
        private OrderRepository $orders,
        private ProfileRepository $profiles,
        private LineBuilder $lines,
        private Numbers $numbers,
        private Customers $customers,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @param list<array{variant_id: string, quantity: int}> $items */
    public function __invoke(string $shopId, Channel $channel, Buyer $buyer, array $items, ?DeliveryAddress $delivery = null, DeliveryOption $option = DeliveryOption::STANDARD, ?string $note = null): Order
    {
        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $channel, $buyer, $items, $delivery, $option, $note): Order {
            $profile = $this->profiles->get($shopId) ?? throw new NotFound('shop not found');
            $lines = $this->lines->build($profile, $items);
            $subtotal = Order::create($shopId, 'tmp', $channel, $buyer, $lines, $profile->currency, $this->clock->now())->subtotal();
            $fee = $delivery === null ? null : $profile->deliveryFeeFor($subtotal, $option);
            $customer = $this->customers->forBuyer($shopId, $buyer, $channel, $delivery);
            $order = Order::create($shopId, $this->numbers->order($shopId), $channel, $buyer, $lines, $profile->currency, $this->clock->now(), null, $note, $delivery, $fee, $option, $profile->taxBp, $customer->id);
            $this->orders->add($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }
}
