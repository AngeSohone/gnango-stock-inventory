<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\ShopProfile;

/** PayPal or bank transfer straight to the owner: the customer is told where to pay, the owner confirms when it arrived. */
final readonly class ManualPayment
{
    public function __construct(
        private OrderRepository $orders,
        private ProfileRepository $profiles,
        private Numbers $numbers,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * The customer chose PayPal or a transfer (public link).
     *
     * @return array{order: Order, instructions: array<string, mixed>}
     */
    public function start(string $token, PaymentMethod $method): array
    {
        return $this->unitOfWork->system(function () use ($token, $method): array {
            $order = $this->orders->byToken($token, lock: true) ?? throw new NotFound('order not found');
            $profile = $this->profiles->get($order->shopId) ?? throw new NotFound('shop not found');
            if (!$method->manual() || !in_array($method, $profile->manualMethods(), true)) {
                throw new PaymentUnavailable("this shop does not accept {$method->value}");
            }
            $order->chooseMethod($method);
            $this->orders->update($order);

            return ['order' => $order, 'instructions' => self::instructions($order, $profile, $method)];
        });
    }

    /** The owner saw the money arrive. */
    public function confirm(Actor $actor, string $orderId): Order
    {
        $actor->require(Permission::SALES_MANAGE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $orderId): Order {
            $order = $this->orders->get($shop, $orderId, lock: true) ?? throw new NotFound('order not found');
            $method = $order->method();
            if ($method === null || !$method->manual()) {
                throw new InvalidOrderState('the customer has not chosen PayPal or a bank transfer for this order');
            }
            $now = $this->clock->now();
            $order->markPaid($method, $this->numbers->receipt($shop, $now), $now);
            $this->orders->update($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }

    /** @return array<string, mixed> where and how much to pay, and the reference to write (the order number) */
    public static function instructions(Order $order, ShopProfile $profile, PaymentMethod $method): array
    {
        $total = $order->total();
        $decimals = $total->currency->exponent();
        $amount = $decimals === 0 ? (string) $total->amount : sprintf('%d.%0'.$decimals.'d', intdiv($total->amount, 10 ** $decimals), $total->amount % (10 ** $decimals));
        $base = ['method' => $method->value, 'amount' => $total->toArray(), 'reference' => $order->number, 'link' => null, 'qr' => null];
        if ($method === PaymentMethod::PAYPAL) {
            $target = (string) $profile->paypal;
            // paypal.me/<name>/<amount><CUR> opens PayPal with the amount filled in
            $link = str_starts_with($target, 'https://') && in_array($total->currency->value, ['EUR', 'USD'], true) ? rtrim($target, '/').'/'.$amount.$total->currency->value : (str_starts_with($target, 'https://') ? $target : null);

            return array_merge($base, ['paypal' => $target, 'link' => $link]);
        }
        $bank = $profile->bank ?? [];
        $account = $bank['account'] ?? '';
        // a SEPA transfer: a QR code (EPC) the customer's banking app can scan
        $qr = $total->currency->value === 'EUR' && preg_match('/^[A-Z]{2}/', $account) === 1 && strlen($account) >= 15
            ? implode("\n", ['BCD', '002', '1', 'SCT', $bank['bic'] ?? '', mb_substr($bank['holder'] ?? '', 0, 70), $account, 'EUR'.$amount, '', mb_substr($order->number, 0, 35), ''])
            : null;

        return array_merge($base, ['qr' => $qr, 'bank' => ['holder' => $bank['holder'] ?? '', 'account' => $account, 'bic' => $bank['bic'] ?? '']]);
    }
}
