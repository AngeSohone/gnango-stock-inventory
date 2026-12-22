<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\OrderRepository;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentUnavailable;

/** The customer chose to pay online (public link): a pending payment and where to pay it. The provider's webhook confirms it. */
final readonly class OnlinePayment
{
    public function __construct(
        private OrderRepository $orders,
        private PaymentRepository $payments,
        private ProfileRepository $profiles,
        private PaymentGateway $gateway,
        private PaymentMethods $methods,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    public function start(string $token, PaymentMethod $method): Payment
    {
        return $this->unitOfWork->system(function () use ($token, $method): Payment {
            $order = $this->orders->byToken($token, lock: true) ?? throw new NotFound('order not found');
            $shop = $this->profiles->get($order->shopId) ?? throw new NotFound('shop not found');
            if ($order->status() !== OrderStatus::CREATED) {
                throw new InvalidOrderState("this order cannot be paid ({$order->status()->value})");
            }
            if (!$method->online() || !in_array($method, $this->methods->for($shop), true)) {
                throw new PaymentUnavailable("this shop does not take {$method->value} payments");
            }
            foreach ($this->payments->forOrder($order->shopId, $order->id) as $existing) {
                if ($existing->pending() && $existing->method === $method) {
                    return $existing; // paying again: same checkout
                }
            }
            $payment = Payment::online($order, $method, $this->clock->now());
            $checkout = $this->gateway->start($payment, $order, $shop);
            $payment->started($checkout->providerRef, $checkout->checkoutUrl, $checkout->qrPayload);
            $this->payments->add($payment);

            return $payment;
        });
    }

    /**
     * What the customer sees: the payment methods of the shop and the attempts so far.
     *
     * @return array{methods: list<string>, payments: list<Payment>}
     */
    public function overview(string $token): array
    {
        return $this->unitOfWork->system(function () use ($token): array {
            $order = $this->orders->byToken($token) ?? throw new NotFound('order not found');
            $shop = $this->profiles->get($order->shopId) ?? throw new NotFound('shop not found');

            return [
                'methods' => array_map(static fn (PaymentMethod $m): string => $m->value, $order->status() === OrderStatus::CREATED ? $this->methods->for($shop) : []),
                'payments' => $this->payments->forOrder($order->shopId, $order->id),
            ];
        });
    }
}
