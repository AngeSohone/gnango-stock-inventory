<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Markets;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\PlanSpec;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\SubscriptionPayment;
use Gnango\Account\Domain\SuspensionReason;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** What the platform's administrators do with plans and subscriptions: edit the plans, suspend, record a payment, read the earnings. */
final readonly class Platform
{
    private const MAX_MONTHLY_PRICE = 100_000_000;

    public function __construct(
        private ShopRepository $shops,
        private SubscriptionPaymentRepository $payments,
        private PlanCatalogue $plans,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @return list<PlanSpec> */
    public function plans(Actor $admin): array
    {
        $admin->require(Permission::SHOPS_MANAGE);

        return $this->unitOfWork->system(fn (): array => $this->plans->all());
    }

    /**
     * Edits a plan: its features, user and product limits and monthly prices (what the platform sells; a shop already
     * subscribed learns its new features the next time its subscription is republished).
     *
     * @param list<string>       $features
     * @param array<string, int> $prices   monthly, minor units, by currency
     */
    public function updatePlan(Actor $admin, Plan $plan, array $features, ?int $maxUsers, ?int $maxProducts, array $prices): PlanSpec
    {
        $admin->require(Permission::SHOPS_MANAGE);
        if (array_diff($features, Plan::FEATURES) !== []) {
            throw new InvalidValue('unknown feature: '.implode(', ', array_diff($features, Plan::FEATURES)), 'features');
        }
        if ($maxUsers !== null && $maxUsers < 1) {
            throw new InvalidValue('a plan allows at least one user (leave empty for unlimited)', 'max_users');
        }
        if ($maxProducts !== null && $maxProducts < 1) {
            throw new InvalidValue('a plan allows at least one product (leave empty for unlimited)', 'max_products');
        }
        if ($plan === Plan::STARTER && $prices !== []) {
            throw new InvalidValue('the demo plan is free', 'prices');
        }
        if ($plan !== Plan::STARTER && $prices === []) {
            throw new InvalidValue('give a monthly price in at least one currency', 'prices');
        }
        foreach ($prices as $currency => $minor) {
            if (Currency::tryFrom($currency) === null || $minor <= 0 || $minor > self::MAX_MONTHLY_PRICE) {
                throw new InvalidValue('a monthly price is above zero, in XOF, EUR or USD', 'prices');
            }
        }
        $spec = new PlanSpec($plan, array_values(array_intersect(Plan::FEATURES, $features)), $maxUsers, $maxProducts, $prices);
        $this->unitOfWork->system(fn () => $this->plans->save($spec, $admin->userId));

        return $spec;
    }

    public function suspend(Actor $admin, string $shopId, SuspensionReason $reason, ?string $note): Shop
    {
        $admin->require(Permission::SHOPS_MANAGE);

        return $this->change($shopId, fn (Shop $shop) => $shop->suspend($reason, $note, $admin->userId, $this->clock->now()));
    }

    public function reinstate(Actor $admin, string $shopId): Shop
    {
        $admin->require(Permission::SHOPS_MANAGE);

        return $this->change($shopId, fn (Shop $shop) => $shop->reinstate($admin->userId, $this->clock->now()));
    }

    /** Money received outside the app (cash, transfer, mobile money…): extends the plan and reopens the shop. */
    public function recordPayment(Actor $admin, string $shopId, Plan $plan, int $months, PaymentMethod $method, ?Money $amount, ?string $reference): Shop
    {
        $admin->require(Permission::SHOPS_MANAGE);
        $now = $this->clock->now();

        return $this->unitOfWork->system(function () use ($admin, $shopId, $plan, $months, $method, $amount, $reference, $now): Shop {
            $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('shop not found');
            if ($amount !== null && $amount->currency !== $shop->currency()) {
                throw new InvalidValue("this shop pays in {$shop->currency()->value}", 'amount');
            }
            $spec = $this->plans->spec($plan);
            $payment = SubscriptionPayment::received(Ids::new(), $shop->id, $plan, $months, $amount ?? Prices::of($spec, $shop->currency(), $months), $method, $reference, $now, $admin->userId);
            $shop->applyPayment($spec, $months, $now);
            $this->payments->add($payment);
            $this->shops->update($shop);
            $this->events->publish([...$payment->pullEvents(), ...$shop->pullEvents()]);

            return $shop;
        });
    }

    /** @return list<SubscriptionPayment> */
    public function paymentsOf(Actor $admin, string $shopId): array
    {
        $admin->require(Permission::SHOPS_MANAGE);

        return $this->unitOfWork->system(fn (): array => $this->payments->forShop($shopId));
    }

    /**
     * What Gnango received from the shops, per country and currency, with the VAT split out: the figures a tax institution asks
     * for. Only money actually received counts, dated by the day it was paid; the VAT is the part of the gross that belongs to the
     * country's standard rate (gross = net + vat).
     *
     * @return array{start: string, end: string, totals: list<array<string, mixed>>, lines: list<array<string, mixed>>}
     */
    public function earnings(Actor $admin, \DateTimeImmutable $from, \DateTimeImmutable $until, ?string $country = null): array
    {
        $admin->require(Permission::SHOPS_MANAGE);
        $found = $this->unitOfWork->system(fn (): array => ['payments' => $this->payments->paidBetween($from, $until), 'shops' => $this->shops->all()]);
        $byId = [];
        foreach ($found['shops'] as $shop) {
            $byId[$shop->id] = $shop;
        }
        $wanted = $country === null || trim($country) === '' ? null : strtoupper(trim($country));
        $lines = [];
        $totals = [];
        foreach ($found['payments'] as $payment) {
            $shop = $byId[$payment->shopId] ?? null;
            if ($shop === null || ($wanted !== null && $shop->country !== $wanted)) {
                continue;
            }
            $bp = Markets::defaultTaxBp($shop->country);
            [$vat, $net] = Vat::split($payment->amount->amount, $bp);
            $currency = $payment->amount->currency->value;
            $lines[] = [
                'paid_at' => $payment->paidAt()?->format(\DATE_ATOM),
                'shop_id' => $shop->id,
                'shop_name' => $shop->name(),
                'country' => $shop->country,
                'currency' => $currency,
                'plan' => $payment->plan->value,
                'months' => $payment->months,
                'method' => $payment->method->value,
                'reference' => $payment->reference,
                'gross' => $payment->amount->amount,
                'vat' => $vat,
                'net' => $net,
            ];
            $key = $shop->country.'/'.$currency;
            $total = $totals[$key] ?? new EarningTotal($shop->country, $currency, $bp);
            $totals[$key] = $total->plus($payment->amount->amount, $vat, $net);
        }
        ksort($totals);

        return [
            'start' => $from->format(\DATE_ATOM),
            'end' => $until->format(\DATE_ATOM),
            'totals' => array_values(array_map(static fn (EarningTotal $t): array => $t->toArray(), $totals)),
            'lines' => $lines,
        ];
    }

    /** @param callable(Shop): mixed $change */
    private function change(string $shopId, callable $change): Shop
    {
        return $this->unitOfWork->system(function () use ($shopId, $change): Shop {
            $shop = $this->shops->get($shopId, lock: true) ?? throw new NotFound('shop not found');
            $change($shop);
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $shop;
        });
    }
}
