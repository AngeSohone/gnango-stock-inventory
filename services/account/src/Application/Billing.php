<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Market;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\SubscriptionPayment;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/**
 * Owners renew their plan online (SPI in the UEMOA, Stripe elsewhere): a paid payment extends the period and reopens a shop
 * blocked for non-payment.
 */
final readonly class Billing
{
    public function __construct(
        private ShopRepository $shops,
        private SubscriptionPaymentRepository $payments,
        private PlanPaymentGateway $gateway,
        private PlanCatalogue $plans,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private bool $sandbox = false,
    ) {
    }

    /** How a shop pays online, by market. */
    public static function methodFor(Shop $shop): PaymentMethod
    {
        return $shop->market() === Market::UEMOA ? PaymentMethod::SPI : PaymentMethod::STRIPE;
    }

    /** @return array<string, mixed> */
    public function overview(Actor $actor): array
    {
        $actor->require(Permission::BILLING_MANAGE);

        return $this->unitOfWork->transactional($actor->shop(), function () use ($actor): array {
            $shop = $this->shops->get($actor->shop()) ?? throw new NotFound('shop not found');
            $method = self::methodFor($shop);
            $prices = [];
            foreach ($this->plans->all() as $spec) {
                $monthly = $spec->price($shop->currency());
                if ($monthly !== null) {
                    $prices[] = ['plan' => $spec->plan->value, 'monthly' => $monthly->toArray()];
                }
            }

            return [
                'subscription' => $shop->subscription($this->clock->now()),
                'method' => $method->value,
                'online' => $this->gateway->available($method),
                'prices' => $prices,
                'payments' => array_map(static fn (SubscriptionPayment $p): array => $p->toArray(), $this->payments->forShop($shop->id)),
            ];
        });
    }

    public function start(Actor $actor, Plan $plan, int $months): SubscriptionPayment
    {
        $actor->require(Permission::BILLING_MANAGE);

        return $this->unitOfWork->transactional($actor->shop(), function () use ($actor, $plan, $months): SubscriptionPayment {
            $shop = $this->shops->get($actor->shop()) ?? throw new NotFound('shop not found');
            $method = self::methodFor($shop);
            if (!$this->gateway->available($method)) {
                throw new PaymentProviderUnavailable("online payment by {$method->value} is not available yet: contact Gnango to pay another way");
            }
            $payment = SubscriptionPayment::online(Ids::new(), $shop->id, $plan, $months, Prices::of($this->plans->spec($plan), $shop->currency(), $months), $method, $this->clock->now(), $actor->userId);
            $checkout = $this->gateway->start($payment, $shop->name());
            $payment->started($checkout['provider_ref'], $checkout['checkout_url']);
            $this->payments->add($payment);

            return $payment;
        });
    }

    /** The provider reports the outcome (webhook, or the sandbox page in development). Idempotent. */
    public function confirm(string $shopId, string $paymentId, bool $paid): SubscriptionPayment
    {
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $paymentId, $paid, $now): SubscriptionPayment {
            $payment = $this->payments->get($paymentId, lock: true);
            if ($payment === null || $payment->shopId !== $shopId) {
                throw new NotFound('payment not found');
            }
            if (!$paid) {
                $payment->fail();
                $this->payments->save($payment);

                return $payment;
            }
            if ($payment->confirm($now)) {
                $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('shop not found');
                $shop->applyPayment($this->plans->spec($payment->plan), $payment->months, $now);
                $this->shops->update($shop);
                $this->payments->save($payment);
                $this->events->publish([...$payment->pullEvents(), ...$shop->pullEvents()]);
            }

            return $payment;
        });
    }

    /** Development only: the owner plays the payment provider on the sandbox checkout page. */
    public function sandbox(Actor $actor, string $paymentId, bool $paid): SubscriptionPayment
    {
        if (!$this->sandbox) {
            throw new NotFound('the payment sandbox is off');
        }
        $actor->require(Permission::BILLING_MANAGE);

        return $this->confirm($actor->shop(), $paymentId, $paid);
    }
}
