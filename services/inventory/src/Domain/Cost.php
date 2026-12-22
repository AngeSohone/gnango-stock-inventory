<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

/** Integer money arithmetic of the stock valuation: weighted average cost and pro-rata splits, rounded half to even. */
final class Cost
{
    /** (onHand x average + quantityIn x unitCost) / (onHand + quantityIn); a fresh average when the stock was empty or negative. */
    public static function weightedAverage(int $onHand, ?Money $current, int $quantityIn, Money $unitCost): Money
    {
        if ($current === null || $onHand <= 0) {
            return $unitCost;
        }
        if ($current->currency !== $unitCost->currency) {
            throw new InventoryError("stock is valued in {$current->currency->value}, supply cost is in {$unitCost->currency->value}", 'CURRENCY_MISMATCH');
        }

        return new Money(self::divide($onHand * $current->amount + $quantityIn * $unitCost->amount, $onHand + $quantityIn), $current->currency);
    }

    /** Integer division rounded half to even. */
    public static function divide(int $numerator, int $divisor): int
    {
        $sign = $numerator < 0 ? -1 : 1;
        $n = abs($numerator);
        $q = intdiv($n, $divisor);
        $twice = 2 * ($n - $q * $divisor);
        if ($twice > $divisor || ($twice === $divisor && $q % 2 === 1)) {
            ++$q;
        }

        return $sign * $q;
    }

    /**
     * Splits an amount in parts proportional to the weights; the parts always add up to the amount (largest remainder method).
     *
     * @param list<int> $weights
     *
     * @return list<int>
     */
    public static function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if ($total === 0) {
            $weights = array_fill(0, count($weights), 1);
            $total = count($weights);
        }
        $sign = $amount < 0 ? -1 : 1;
        $abs = abs($amount);
        $parts = [];
        $remainders = [];
        foreach ($weights as $i => $weight) {
            $raw = $abs * $weight;
            $parts[$i] = intdiv($raw, $total);
            $remainders[$i] = $raw % $total;
        }
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        for ($k = 0, $left = $abs - array_sum($parts); $k < $left; ++$k) {
            ++$parts[$order[$k]];
        }

        return array_map(static fn (int $p): int => $sign * $p, array_values($parts));
    }
}
