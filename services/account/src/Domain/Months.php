<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

final class Months
{
    /** The same day `$months` later, clamped to the month's last day (31 January + 1 month = 28 or 29 February). */
    public static function add(\DateTimeImmutable $moment, int $months): \DateTimeImmutable
    {
        $total = (int) $moment->format('n') - 1 + $months;
        $year = (int) $moment->format('Y') + intdiv($total, 12);
        $month = $total % 12 + 1;
        $last = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');

        return $moment->setDate($year, $month, min((int) $moment->format('j'), $last));
    }
}
