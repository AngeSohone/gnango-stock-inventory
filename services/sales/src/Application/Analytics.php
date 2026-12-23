<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\FeatureNotInPlan;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

/** The shop's analysis (Business plan), computed from its sales (money received, VAT included) and carts: sellers, monthly report, customers by zone. */
final readonly class Analytics
{
    public const TOP = 10;
    public const CATALOG_MAX = 500;
    public const ZONES_MAX = 50;

    public function __construct(
        private SaleRepository $sales,
        private OrderRepository $orders,
        private ExpenseRepository $expenses,
        private ShopRepository $shops,
        private ProductRepository $products,
        private CustomerRepository $customers,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * Revenue, VAT, average basket, trend against the same length just before, per day, best and worst products.
     *
     * @return array<string, mixed>
     */
    public function overview(Actor $actor, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $actor->require(Permission::SALES_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $start, $end): array {
            $currency = $this->requireAnalytics($shopId);
            $all = array_values(array_filter($this->sales->between($shopId, $start->sub($start->diff($end)), $end), static fn (Sale $s): bool => $s->total->currency === $currency));
            $catalogue = $this->products->onSale($shopId, self::CATALOG_MAX);
            $current = array_values(array_filter($all, static fn (Sale $s): bool => $s->paidAt >= $start));
            $revenue = array_sum(array_map(static fn (Sale $s): int => $s->total->amount, $current));
            $previous = array_sum(array_map(static fn (Sale $s): int => $s->total->amount, array_filter($all, static fn (Sale $s): bool => $s->paidAt < $start)));

            $perDay = [];
            $units = [];
            $money = [];
            $names = [];
            foreach ($current as $s) {
                $day = $s->paidAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
                $perDay[$day] = ['orders' => ($perDay[$day]['orders'] ?? 0) + 1, 'amount' => ($perDay[$day]['amount'] ?? 0) + $s->total->amount];
                foreach ($s->lines as $line) {
                    $pid = $line->productId ?? '';
                    $units[$pid] = ($units[$pid] ?? 0) + $line->quantity;
                    $money[$pid] = ($money[$pid] ?? 0) + $line->total()->amount;
                    $names[$pid] ??= [$line->label, $line->image];
                }
            }
            $known = [];
            foreach ($catalogue as $p) {
                $known[$p->productId] = $p;
            }
            foreach (array_keys($names) as $pid) {
                if (isset($known[$pid])) { // the product's own name, not "Wax (Rouge / M)"
                    $names[$pid] = [$known[$pid]->name, $known[$pid]->images[0] ?? $names[$pid][1]];
                }
            }
            $m = static fn (int $amount): array => ['amount' => $amount, 'currency' => $currency->value];
            $figure = static function (string $pid) use ($names, $known, $units, $money, $m): array {
                [$name, $image] = $names[$pid] ?? [isset($known[$pid]) ? $known[$pid]->name : '', isset($known[$pid]) ? ($known[$pid]->images[0] ?? null) : null];

                return ['product_id' => $pid === '' ? null : $pid, 'name' => $name, 'image' => $image, 'units' => $units[$pid] ?? 0, 'revenue' => $m($money[$pid] ?? 0)];
            };
            $sold = array_map('strval', array_keys($units));
            usort($sold, static fn (string $a, string $b): int => [-$money[$a], -$units[$a]] <=> [-$money[$b], -$units[$b]]);
            // the worst: products on sale that sold least in the period (unsold ones first)
            $pool = array_values(array_unique([...array_map('strval', array_keys($known)), ...array_filter($sold, static fn (string $p): bool => $p !== '')]));
            usort($pool, static fn (string $a, string $b): int => [$units[$a] ?? 0, $money[$a] ?? 0, $a] <=> [$units[$b] ?? 0, $money[$b] ?? 0, $b]);
            ksort($perDay);

            return [
                'start' => $start,
                'end' => $end,
                'revenue' => $m($revenue),
                'vat' => $m(array_sum(array_map(static fn (Sale $s): int => $s->tax()->amount, $current))),
                'orders' => count($current),
                'average_basket' => $m($current === [] ? 0 : intdiv($revenue, count($current))),
                'previous_revenue' => $m($previous),
                'days' => array_map(static fn (string $day, array $d): array => ['day' => $day, 'revenue' => $m($d['amount']), 'orders' => $d['orders']], array_keys($perDay), $perDay),
                'top' => array_map($figure, array_slice($sold, 0, self::TOP)),
                'flop' => array_map($figure, array_slice($pool, 0, self::TOP)),
            ];
        });
    }

    /**
     * Month by month (oldest first, every month of the window): revenue, VAT, charges, online carts started / paid / abandoned.
     *
     * @return array{months: list<array<string, mixed>>}
     */
    public function monthly(Actor $actor, \DateTimeImmutable $today, int $months): array
    {
        $actor->require(Permission::COST_READ); // profit and charges: the owner's eyes only
        $shopId = $actor->shop();
        $months = max(1, min($months, 24));
        $first = $today->setTimezone(new \DateTimeZone('UTC'))->modify('first day of this month')->setTime(0, 0)->modify('-'.($months - 1).' months');
        $after = $today->setTimezone(new \DateTimeZone('UTC'))->modify('first day of next month')->setTime(0, 0);

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $first, $after): array {
            $currency = $this->requireAnalytics($shopId);
            $sales = array_filter($this->sales->between($shopId, $first, $after), static fn (Sale $s): bool => $s->total->currency === $currency);
            $carts = array_filter($this->orders->createdBetween($shopId, $first, $after), static fn ($o): bool => $o->currency === $currency);
            $charges = array_filter($this->expenses->between($shopId, $first, $after, PHP_INT_MAX), static fn ($e): bool => $e->amount->currency === $currency);
            /** @var array<string, MonthFigures> $by */
            $by = [];
            for ($m = $first; $m < $after; $m = $m->modify('+1 month')) {
                $by[$m->format('Y-m')] = new MonthFigures();
            }
            foreach ($sales as $s) {
                $k = $s->paidAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m');
                $by[$k]->revenue += $s->total->amount;
                $by[$k]->vat += $s->tax()->amount;
                ++$by[$k]->orders;
            }
            foreach ($carts as $o) {
                $k = $o->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m');
                ++$by[$k]->carts;
                $by[$k]->value += $o->total()->amount;
                if ($o->status === OrderStatus::PAID) {
                    ++$by[$k]->paid;
                } elseif (in_array($o->status, [OrderStatus::EXPIRED, OrderStatus::CANCELLED, OrderStatus::OUT_OF_STOCK], true)) {
                    ++$by[$k]->lost;
                    $by[$k]->lostValue += $o->total()->amount;
                }
            }
            foreach ($charges as $e) {
                $by[$e->spentOn->format('Y-m')]->charges += $e->amount->amount;
            }
            $m = static fn (int $amount): array => ['amount' => $amount, 'currency' => $currency->value];
            $out = [];
            foreach ($by as $month => $f) {
                $out[] = [
                    'month' => $month,
                    'revenue' => $m($f->revenue),
                    'vat' => $m($f->vat),
                    'net_revenue' => $m($f->revenue - $f->vat),
                    'orders' => $f->orders,
                    'charges' => $m($f->charges),
                    'carts' => $f->carts,
                    'carts_paid' => $f->paid,
                    'carts_abandoned' => $f->lost,
                    'abandoned_value' => $m($f->lostValue),
                    'average_cart' => $m($f->carts === 0 ? 0 : intdiv($f->value, $f->carts)),
                    'conversion' => $f->carts === 0 ? 0.0 : $f->paid / $f->carts,
                ];
            }

            return ['months' => $out];
        });
    }

    /**
     * Customers by country and city (their own record), what they spent, and the best ones.
     *
     * @return array<string, mixed>
     */
    public function zones(Actor $actor, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $actor->require(Permission::SALES_READ);
        $actor->require(Permission::CUSTOMERS_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $start, $end): array {
            $currency = $this->requireAnalytics($shopId);
            $sales = array_values(array_filter($this->sales->between($shopId, $start, $end), static fn (Sale $s): bool => $s->total->currency === $currency));
            $known = $this->customers->byIds($shopId, array_values(array_unique(array_map(static fn (Sale $s): string => $s->buyer->customerId, $sales))));
            $spent = [];
            $orders = [];
            foreach ($sales as $s) {
                $id = $s->buyer->customerId;
                $spent[$id] = ($spent[$id] ?? 0) + $s->total->amount;
                $orders[$id] = ($orders[$id] ?? 0) + 1;
            }
            $place = static fn (string $id): array => isset($known[$id])
                ? [strtoupper((string) $known[$id]->country), mb_convert_case(trim((string) $known[$id]->city), \MB_CASE_TITLE)]
                : ['', ''];
            $byCountry = [];
            $byCity = [];
            foreach (array_keys($spent) as $id) {
                $id = (string) $id;
                [$country, $city] = $place($id);
                $byCountry[$country][] = $id;
                $byCity[$country."\0".$city][] = $id;
            }
            $m = static fn (int $amount): array => ['amount' => $amount, 'currency' => $currency->value];
            $zone = static fn (string $country, string $city, array $ids): array => [
                'country' => $country, 'city' => $city, 'customers' => count($ids),
                'orders' => array_sum(array_map(static fn (string $i): int => $orders[$i], $ids)),
                'amount' => array_sum(array_map(static fn (string $i): int => $spent[$i], $ids)),
            ];
            $render = static fn (array $z): array => ['country' => $z['country'], 'city' => $z['city'], 'customers' => $z['customers'], 'orders' => $z['orders'], 'spent' => $m($z['amount'])];
            $countries = [];
            foreach ($byCountry as $country => $ids) {
                $countries[] = $zone((string) $country, '', $ids);
            }
            $cities = [];
            foreach ($byCity as $key => $ids) {
                [$country, $city] = explode("\0", (string) $key);
                $cities[] = $zone($country, $city, $ids);
            }
            $byAmount = static fn (array $a, array $b): int => $b['amount'] <=> $a['amount'];
            usort($countries, $byAmount);
            usort($cities, $byAmount);
            $best = array_map('strval', array_keys($spent));
            usort($best, static fn (string $a, string $b): int => $spent[$b] <=> $spent[$a]);
            $top = array_map(static fn (string $id): array => ['customer_id' => $id, 'name' => isset($known[$id]) ? $known[$id]->name : '', 'country' => $place($id)[0], 'city' => $place($id)[1], 'orders' => $orders[$id], 'spent' => $m($spent[$id])], array_slice($best, 0, self::TOP));

            return [
                'start' => $start,
                'end' => $end,
                'countries' => array_map($render, $countries),
                'cities' => array_map($render, array_slice($cities, 0, self::ZONES_MAX)),
                'top_customers' => $top,
            ];
        });
    }

    /** The analysis belongs to the Business plan (admins can switch the option on or off per shop). Returns the shop's currency. */
    public function requireAnalytics(string $shopId): Currency
    {
        $shop = $this->shops->get($shopId);
        if ($shop === null || !in_array(ShopProfile::ANALYTICS, $shop->features, true)) {
            throw new FeatureNotInPlan('the analysis is part of the Business plan', ShopProfile::ANALYTICS);
        }

        return $shop->currency ?? Currency::XOF;
    }
}
