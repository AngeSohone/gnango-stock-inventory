<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\PaymentMethod;

/** A sale taken by a seller and paid at once (cash, or mobile money received by the shop). */
final readonly class RecordShopSale
{
    public function __construct(
        private OrderRepository $orders,
        private ProfileRepository $profiles,
        private LineBuilder $lines,
        private Numbers $numbers,
        private Customers $customers,
        private Settlement $settlement,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @param list<array{variant_id: string, quantity: int}> $items */
    public function __invoke(Actor $actor, Channel $channel, Buyer $buyer, array $items, PaymentMethod $method, ?string $note = null): Order
    {
        $actor->require(Permission::SALES_WRITE);
        if (!$method->inShop()) {
            throw new InvalidValue('a sale in the shop is paid in cash or with mobile money', 'payment_method');
        }
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $channel, $buyer, $items, $method, $note): Order {
            $profile = $this->profiles->get($shop) ?? throw new NotFound('this shop is not known to sales yet');
            $customer = $this->customers->forBuyer($shop, $buyer, $channel);
            $order = Order::create($shop, $this->numbers->order($shop), $channel, $buyer, $this->lines->build($profile, $items), $profile->currency, $this->clock->now(), $actor->userId, $note, customerId: $customer->id);
            ($this->settlement)($order, $method);
            $this->orders->add($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }
}
