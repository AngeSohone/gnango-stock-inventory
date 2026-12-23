<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\Payments\ConfirmPayment;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Application\Payments\PaymentMethods;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentStatus;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\ShopProfile;

/** What the customer (and the courier) do on the public pages, identified by their link's token: pay, answer the sandbox, hand over cash. */
final readonly class Payments
{
    public function __construct(
        private OrderRepository $orders,
        private PaymentRepository $payments,
        private SaleRepository $sales,
        private ShopRepository $shops,
        private PaymentGateway $gateway,
        private PaymentMethods $methods,
        private ConfirmPayment $confirm,
        private Completion $completion,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private string $webAppUrl,
    ) {
    }

    /** Public pages know an order by its token only: its shop is found across tenants (read only). */
    public function orderByToken(string $token): Order
    {
        $order = $this->unitOfWork->system(fn (): ?Order => strlen($token) >= 10 && strlen($token) <= 64 ? $this->orders->byToken($token) : null);

        return $order ?? throw new NotFound('order not found');
    }

    public function publicOrder(string $token): OrderView
    {
        $found = $this->orderByToken($token);

        return $this->unitOfWork->transactional($found->shopId, function () use ($found): OrderView {
            $order = $this->orders->get($found->shopId, $found->id) ?? throw new NotFound('order not found');

            return $this->view($order, true);
        });
    }

    /** The courier's page, known by its own token (not the customer's): who to call, where to go, how much to collect. */
    public function courierDelivery(string $courierToken): OrderView
    {
        $found = $this->courierOrder($courierToken);

        return $this->unitOfWork->transactional($found->shopId, fn (): OrderView => $this->view($this->orders->get($found->shopId, $found->id) ?? throw new NotFound('delivery not found'), false));
    }

    /**
     * The courier hands the order over, with no account (the link is the key). Cash: they took the money, so the order is paid in
     * cash (sale, receipt, stock out, like any payment) and delivered. Already paid: only marked delivered. A payment still pending at
     * the provider is cancelled so the customer cannot pay twice. Idempotent.
     */
    public function confirmDelivery(string $courierToken, bool $cash): OrderView
    {
        $found = $this->courierOrder($courierToken);
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($found->shopId, function () use ($found, $cash, $now): OrderView {
            $order = $this->orders->get($found->shopId, $found->id, lock: true) ?? throw new NotFound('delivery not found');
            if ($order->status !== OrderStatus::PAID) {
                if (!$cash) {
                    throw new InvalidOrderState('the order is not paid yet: confirm the cash received', ['status' => $order->status->value]);
                }
                if (!$order->canPay($now)) {
                    throw new InvalidOrderState("this order cannot be paid ({$order->status->value})", ['status' => $order->status->value]);
                }
                foreach ($this->payments->forOrder($order->shopId, $order->id) as $pending) {
                    if ($pending->pending()) {
                        $pending->fail('paid in cash to the courier');
                        $this->payments->save($pending);
                    }
                }
                $payment = Payment::inShop($order, PaymentMethod::CASH, $now);
                $this->completion->complete($order, $payment, $now);
                $this->payments->add($payment);
            }
            $order->deliver($now);
            $this->orders->save($order);

            return $this->view($order, false);
        });
    }

    /** The customer chose to pay: a pending payment and where to pay it. */
    public function start(string $token, PaymentMethod $method): Payment
    {
        $found = $this->orderByToken($token);
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($found->shopId, function () use ($found, $method, $now): Payment {
            $order = $this->orders->get($found->shopId, $found->id, lock: true) ?? throw new NotFound('order not found');
            $shop = $this->shops->get($order->shopId);
            if ($shop === null || !$shop->ready()) {
                throw new NotFound('shop not found');
            }
            if (!$order->canPay($now)) {
                throw new InvalidOrderState("this order cannot be paid ({$order->status->value})", ['status' => $order->status->value]);
            }
            if (!in_array($method, $this->methods->for($shop, $now), true)) {
                throw new PaymentUnavailable('this payment method is not available for this shop');
            }
            foreach ($this->payments->forOrder($order->shopId, $order->id) as $existing) {
                if ($existing->pending() && $existing->method === $method) {
                    return $existing; // paying again: same checkout
                }
            }
            if ($method->manual()) {
                // the customer pays the owner directly: no gateway, the units wait longer for the transfer
                $payment = Payment::manual($order, $method, $now, $shop, rtrim($this->webAppUrl, '/').'/o/'.$order->token);
                if ($order->extendHold($now->add(new \DateInterval(Order::MANUAL_HOLD)))) {
                    $this->orders->save($order);
                    $this->events->publish($order->pullEvents());
                }
            } else {
                $payment = Payment::online($order, $method, $now);
                $checkout = $this->gateway->start($payment, $order, $shop);
                $payment->started($checkout->providerRef, $checkout->checkoutUrl, $checkout->qrPayload);
            }
            $this->payments->add($payment);

            return $payment;
        });
    }

    /** Dev only: the customer plays the provider on the sandbox page. */
    public function sandbox(string $token, string $paymentId, bool $paid): Payment
    {
        $order = $this->orderByToken($token);
        $payment = $this->unitOfWork->transactional($order->shopId, fn (): ?Payment => $this->payments->get($order->shopId, $paymentId));
        if ($payment === null || $payment->orderId !== $order->id) {
            throw new NotFound('payment not found');
        }

        return ($this->confirm)($order->shopId, $paymentId, $paid, 'sandbox: refused');
    }

    /** Where a QR code on the payment page must lead: the checkout of the order's pending payment (the phone that holds the wallet). */
    public function qrTarget(string $token, string $paymentId): string
    {
        $order = $this->orderByToken($token);
        $payment = $this->unitOfWork->transactional($order->shopId, fn (): ?Payment => $this->payments->get($order->shopId, $paymentId));
        if ($payment === null || $payment->orderId !== $order->id || $payment->checkoutUrl === null || $payment->checkoutUrl === '') {
            throw new NotFound('payment not found');
        }
        if ($payment->status !== PaymentStatus::PENDING) {
            throw new NotFound('this payment is no longer waiting');
        }

        return $payment->qrPayload ?? $payment->checkoutUrl;
    }

    /** The courier's order, if the link exists (not before the courier and the amount are set). */
    private function courierOrder(string $courierToken): Order
    {
        $found = $this->unitOfWork->system(fn (): ?Order => strlen($courierToken) >= 10 && strlen($courierToken) <= 64 ? $this->orders->byCourierToken($courierToken) : null);
        if ($found === null || !$found->courierLinkReady()) {
            throw new NotFound('delivery not found');
        }

        return $found;
    }

    private function view(Order $order, bool $withMethods): OrderView
    {
        $shop = $this->shops->get($order->shopId) ?? new ShopProfile($order->shopId);
        $now = $this->clock->now();

        return new OrderView($order, $shop, $this->payments->forOrder($order->shopId, $order->id), $this->sales->forOrder($order->shopId, $order->id), $withMethods ? $this->methods->for($shop, $now) : []);
    }
}
