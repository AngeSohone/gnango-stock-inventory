<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;

/** The seller picks variants and quantities; the prices are the catalog's, copied at that moment. */
final readonly class PlaceOrder
{
    public function __construct(private OrderRepository $orders, private VariantRefRepository $variants, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** @param list<array{variant_id: string, quantity: int}> $items */
    public function __invoke(Actor $actor, array $items): Order
    {
        $actor->require(Permission::SALES_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $items): Order {
            $lines = [];
            foreach ($items as $item) {
                $ref = $this->variants->find($shop, $item['variant_id']) ?? throw new NotFound('variant '.$item['variant_id'].' not found');
                $lines[] = new OrderLine($item['variant_id'], $ref['sku'], $ref['label'], $item['quantity'], Money::of($ref['price_amount'], $ref['price_currency']));
            }
            $order = Order::place($shop, $lines, $this->clock->now(), $actor->userId);
            $this->orders->add($order);

            return $order;
        });
    }
}
