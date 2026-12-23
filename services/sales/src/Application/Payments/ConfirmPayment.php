<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\Completion;
use Gnango\Sales\Application\Customers;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PayerInfo;
use Gnango\Sales\Domain\Payment;

/**
 * The provider's answer (webhook, or the dev sandbox): paid -> the order is a sale with a receipt and the customer learns who paid;
 * failed -> the customer can try again while the order is still held. Idempotent.
 */
final readonly class ConfirmPayment
{
    public function __construct(
        private PaymentRepository $payments,
        private OrderRepository $orders,
        private Customers $customers,
        private Completion $completion,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    public function __invoke(string $shopId, string $paymentId, bool $paid, string $reason = 'refused', ?PayerInfo $payer = null): Payment
    {
        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $paymentId, $paid, $reason, $payer): Payment {
            $payment = $this->payments->get($shopId, $paymentId, lock: true) ?? throw new NotFound('payment not found');
            if (!$payment->pending()) {
                return $payment; // already answered (the provider retries)
            }
            if (!$paid) {
                $payment->fail($reason);
                $this->payments->save($payment);
                $order = $this->orders->get($shopId, $payment->orderId, lock: true);
                if (
                    $order !== null
                    && $order->createdBy !== null // taken by a vendor: nobody waits at the page to retry
                    && $order->status->open()
                    && array_filter($this->payments->forOrder($shopId, $order->id), static fn (Payment $p): bool => $p->pending()) === []
                ) {
                    $order->cancel('payment_failed'); // the held units go back to the stock
                    $this->orders->save($order);
                    $this->events->publish($order->pullEvents());
                }

                return $payment;
            }
            $now = $this->clock->now();
            $payment->confirm($now);
            $order = $this->orders->get($shopId, $payment->orderId, lock: true) ?? throw new NotFound('order not found');
            if ($payer !== null && $payer->known()) {
                $this->customers->learnPayer($shopId, $order->buyer->customerId, $payer);
            }
            if ($order->status !== OrderStatus::PAID) {
                $this->completion->complete($order, $payment, $now);
                $this->orders->save($order);
            } else {
                $this->events->publish($payment->pullEvents());
            }
            $this->payments->save($payment);

            return $payment;
        });
    }
}
