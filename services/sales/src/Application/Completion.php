<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Event\EventBus;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\Sale;

/**
 * Payment confirmed: the order is paid, the sale and its receipt number are recorded, and the customer's history is updated. Inside the
 * transaction of the shop; the caller saves (or adds) the order and the payment.
 */
final readonly class Completion
{
    public function __construct(private SaleRepository $sales, private Numbers $numbers, private Customers $customers, private EventBus $events)
    {
    }

    public function complete(Order $order, Payment $payment, \DateTimeImmutable $now): Sale
    {
        if ($order->status !== OrderStatus::PAID) {
            $order->markPaid($now);
        }
        $sale = Sale::of($order, $payment, $this->numbers->receipt($order->shopId, $now));
        $this->sales->add($sale);
        $this->customers->recordPurchase($order->shopId, $order->buyer->customerId, $order->total(), $now);
        $this->events->publish([...$order->pullEvents(), ...$payment->pullEvents(), ...$sale->pullEvents()]);

        return $sale;
    }
}
