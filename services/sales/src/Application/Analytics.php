<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\FeatureNotInPlan;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\ShopProfile;

/**
 * The shop's analysis, computed from its orders. Money received = paid or shipped orders (a refunded one is
 * not revenue any more), VAT included. Margins need the cost of goods, which sales does not know.
 */
final readonly class Analytics
{
    public const TOP = 10;
    public const PRODUCTS_MAX = 500;
    public const ZONES_MAX = 50;
    public const ABANDONED_AFTER = '-24 hours';

    public function __construct(
        private OrderRepository $orders,
        private ExpenseRepository $expenses,
        private ProfileRepository $profiles,
        private VariantRefRepository $variants,
        private CustomerRepository $customers,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * Revenue, VAT, average basket, trend against the same length just before, per day, per channel, best and worst products.
     *
     * @return array<string, mixed>
     */
    public function overview(Actor $actor, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $actor->require(Permission::SALES_READ);
        $this->checkPeriod($start, $end, 366);
        $shop = $actor->shop();
        $before = $start->sub($start->diff($end));

        return $this->unitOfWork->transactional($shop, function () use ($shop, $start, $end, $before): array {
            $currency = $this->currency($shop);
            $all = $this->orders->paidBetween($shop, $before, $end);
            $products = $this->variants->products($shop, self::PRODUCTS_MAX);
            $current = array_values(array_filter($all, static fn (Order $o): bool => ($o->paidAt() ?? $start) >= $start));
            $previous = array_sum(array_map(static fn (Order $o): int => $o->total()->amount, array_filter($all, static fn (Order $o): bool => ($o->paidAt() ?? $start) < $start)));

            $revenue = array_sum(array_map(static fn (Order $o): int => $o->total()->amount, $current));
            $days = [];
            $channels = [];
            $units = [];
            $money = [];
            $names = [];
            foreach ($current as $order) {
                $day = ($order->paidAt() ?? $start)->format('Y-m-d');
                $days[$day] = ['day' => $day, 'orders' => ($days[$day]['orders'] ?? 0) + 1, 'amount' => ($days[$day]['amount'] ?? 0) + $order->total()->amount];
                $key = $order->channel->value;
                $channels[$key] = ['channel' => $key, 'orders' => ($channels[$key]['orders'] ?? 0) + 1, 'amount' => ($channels[$key]['amount'] ?? 0) + $order->total()->amount];
                foreach ($order->lines as $line) {
                    $pid = $line->productId ?? '';
                    $units[$pid] = ($units[$pid] ?? 0) + $line->quantity;
                    $money[$pid] = ($money[$pid] ?? 0) + $line->total()->amount;
                    $names[$pid] ??= $line->label;
                }
            }
            $figure = static fn (string $pid): array => [
                'product_id' => $pid === '' ? null : $pid,
                'name' => $products[$pid] ?? $names[$pid] ?? '',
                'units' => $units[$pid] ?? 0,
                'revenue' => ['amount' => $money[$pid] ?? 0, 'currency' => $currency->value],
            ];
            $sold = array_keys($units);
            usort($sold, static fn (string $a, string $b): int => [-$money[$a], -$units[$a], $a] <=> [-$money[$b], -$units[$b], $b]);
            // the worst: products on sale that sold least (never sold ones first)
            $pool = array_values(array_unique([...array_keys($products), ...array_filter($sold, static fn (string $p): bool => $p !== '')]));
            usort($pool, static fn (string $a, string $b): int => [$units[$a] ?? 0, $money[$a] ?? 0, $a] <=> [$units[$b] ?? 0, $money[$b] ?? 0, $b]);
            usort($channels, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
            ksort($days);
            $money_ = static fn (int $amount): array => ['amount' => $amount, 'currency' => $currency->value];

            return [
                'start' => $start->format('Y-m-d'),
                'end' => $end->modify('-1 day')->format('Y-m-d'),
                'currency' => $currency->value,
                'revenue' => $money_($revenue),
                'vat' => $money_(array_sum(array_map(static fn (Order $o): int => $o->tax()->amount, $current))),
                'orders' => count($current),
                'average_basket' => $money_($current === [] ? 0 : intdiv($revenue, count($current))),
                'previous_revenue' => $money_($previous),
                'days' => array_values(array_map(static fn (array $d): array => ['day' => $d['day'], 'orders' => $d['orders'], 'revenue' => $money_($d['amount'])], $days)),
                'channels' => array_map(static fn (array $c): array => ['channel' => $c['channel'], 'orders' => $c['orders'], 'revenue' => $money_($c['amount'])], $channels),
                'top' => array_map($figure, array_slice($sold, 0, self::TOP)),
                'flop' => array_map($figure, array_slice($pool, 0, self::TOP)),
            ];
        });
    }

    /**
     * Month by month (oldest first): revenue, VAT, charges, result, carts started, paid and abandoned; the running month also
     * has a projection (its revenue so far spread over the whole month).
     *
     * @return array<string, mixed>
     */
    public function monthly(Actor $actor, int $months = 12): array
    {
        $actor->require(Permission::COSTS_READ); // profit and charges: the owner's eyes only
        $shop = $actor->shop();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $months = max(1, min($months, 24));
        $first = $now->modify('first day of this month')->setTime(0, 0)->modify('-'.($months - 1).' months');
        $after = $now->modify('first day of next month')->setTime(0, 0);

        return $this->unitOfWork->transactional($shop, function () use ($shop, $now, $first, $after): array {
            $currency = $this->currency($shop);
            $paid = $this->orders->paidBetween($shop, $first, $after);
            $carts = array_filter($this->orders->createdBetween($shop, $first, $after), static fn (Order $o): bool => $o->createdBy === null);
            $charges = $this->expenses->between($shop, $first, $after, PHP_INT_MAX);
            $abandonedBefore = $now->modify(self::ABANDONED_AFTER);
            /** @var array<string, MonthTally> $by */
            $by = [];
            for ($m = $first; $m < $after; $m = $m->modify('+1 month')) {
                $by[$m->format('Y-m')] = new MonthTally();
            }
            foreach ($paid as $o) {
                $t = $by[($o->paidAt() ?? $first)->format('Y-m')];
                $t->revenue += $o->total()->amount;
                $t->vat += $o->tax()->amount;
                ++$t->orders;
            }
            foreach ($charges as $e) {
                $by[$e->spentOn->format('Y-m')]->charges += $e->amount->amount;
            }
            foreach ($carts as $o) {
                $t = $by[$o->createdAt->format('Y-m')];
                ++$t->carts;
                $t->cartsValue += $o->total()->amount;
                if ($o->status() !== OrderStatus::CREATED) {
                    ++$t->paid;
                } elseif ($o->createdAt < $abandonedBefore) {
                    ++$t->lost;
                    $t->lostValue += $o->total()->amount;
                }
            }
            $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => $currency->value];
            $running = $now->format('Y-m');
            $out = [];
            foreach ($by as $month => $f) {
                $net = $f->revenue - $f->vat;
                $projected = null;
                if ($month === $running) {
                    $day = (int) $now->format('j');
                    $projected = intdiv($f->revenue * (int) $now->format('t'), $day);
                }
                $out[] = [
                    'month' => $month,
                    'revenue' => $money($f->revenue),
                    'vat' => $money($f->vat),
                    'net_revenue' => $money($net),
                    'orders' => $f->orders,
                    'charges' => $money($f->charges),
                    'result' => $money($net - $f->charges),
                    'carts' => $f->carts,
                    'carts_paid' => $f->paid,
                    'carts_abandoned' => $f->lost,
                    'abandoned_value' => $money($f->lostValue),
                    'average_cart' => $money($f->carts === 0 ? 0 : intdiv($f->cartsValue, $f->carts)),
                    'conversion' => $f->carts === 0 ? 0.0 : round($f->paid / $f->carts, 4),
                    'projected_revenue' => $projected === null ? null : $money($projected),
                ];
            }

            return ['currency' => $currency->value, 'months' => $out];
        });
    }

    /**
     * Customers by country and city (their own record, else the delivery address), what they spent, and the best ones.
     *
     * @return array<string, mixed>
     */
    public function zones(Actor $actor, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $actor->require(Permission::SALES_READ);
        $actor->require(Permission::CUSTOMERS_READ);
        $this->checkPeriod($start, $end, 731);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $start, $end): array {
            $currency = $this->currency($shop);
            $spent = [];
            $count = [];
            $place = [];
            $ids = [];
            $paid = $this->orders->paidBetween($shop, $start, $end);
            $known = $this->customers->byIds($shop, array_values(array_unique(array_filter(array_map(static fn (Order $o): ?string => $o->customerId, $paid)))));
            foreach ($paid as $o) {
                $who = $o->customerId ?? 'phone:'.$o->buyer->phone;
                $spent[$who] = ($spent[$who] ?? 0) + $o->total()->amount;
                $count[$who] = ($count[$who] ?? 0) + 1;
                $ids[$who] = $o->customerId;
                // where the customer lives: their own record, else the latest delivery address
                $own = $o->customerId === null ? null : $known[$o->customerId] ?? null;
                if ($own !== null && ($own->country !== null || $own->city !== null)) {
                    $place[$who] = [strtoupper((string) $own->country), mb_convert_case(trim((string) $own->city), MB_CASE_TITLE)];
                } elseif ($o->delivery !== null) {
                    $place[$who] = [strtoupper((string) $o->delivery->country), mb_convert_case(trim($o->delivery->city), MB_CASE_TITLE)];
                }
            }
            $zones = static function (callable $key) use ($spent, $count, $place): array {
                $zones = [];
                foreach ($spent as $who => $amount) {
                    [$country, $city] = $place[$who] ?? ['', ''];
                    $k = $key($country, $city);
                    $z = $zones[$k[0].'|'.$k[1]] ?? ['country' => $k[0], 'city' => $k[1], 'customers' => 0, 'orders' => 0, 'amount' => 0];
                    $zones[$k[0].'|'.$k[1]] = ['country' => $k[0], 'city' => $k[1], 'customers' => $z['customers'] + 1, 'orders' => $z['orders'] + $count[$who], 'amount' => $z['amount'] + $amount];
                }
                usort($zones, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

                return $zones;
            };
            $money = static fn (array $z): array => ['country' => $z['country'], 'city' => $z['city'], 'customers' => $z['customers'], 'orders' => $z['orders'], 'spent' => ['amount' => $z['amount'], 'currency' => $currency->value]];
            $best = array_keys($spent);
            usort($best, static fn (string $a, string $b): int => $spent[$b] <=> $spent[$a]);
            $top = [];
            foreach (array_slice($best, 0, self::TOP) as $who) {
                $customer = $ids[$who] === null ? null : $this->customers->get($shop, $ids[$who]);
                [$country, $city] = $place[$who] ?? ['', ''];
                $top[] = [
                    'customer_id' => $ids[$who], 'name' => $customer->name ?? '', 'country' => $country, 'city' => $city, 'orders' => $count[$who],
                    'spent' => ['amount' => $spent[$who], 'currency' => $currency->value],
                ];
            }

            return [
                'start' => $start->format('Y-m-d'),
                'end' => $end->modify('-1 day')->format('Y-m-d'),
                'currency' => $currency->value,
                'countries' => array_map($money, $zones(static fn (string $country, string $city): array => [$country, ''])),
                'cities' => array_map($money, array_slice($zones(static fn (string $country, string $city): array => [$country, $city]), 0, self::ZONES_MAX)),
                'top_customers' => $top,
            ];
        });
    }

    /** The shop's currency; the analysis belongs to the Business plan (once account has told the plan). */
    private function currency(string $shop): Currency
    {
        $profile = $this->profiles->get($shop) ?? throw new NotFound('this shop is not known to sales yet');
        if (!$profile->allows(ShopProfile::ANALYTICS)) {
            throw new FeatureNotInPlan('the analysis is part of the Business plan', ShopProfile::ANALYTICS);
        }

        return $profile->currency;
    }

    private function checkPeriod(\DateTimeImmutable $start, \DateTimeImmutable $end, int $maxDays): void
    {
        if ($end <= $start || $start->diff($end)->days > $maxDays) {
            throw new InvalidValue("the period is from 1 to {$maxDays} days, start before end", 'start');
        }
    }
}
