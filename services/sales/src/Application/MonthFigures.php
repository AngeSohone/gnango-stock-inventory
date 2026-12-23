<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/** One month of the owner's monthly report: plain counters filled while walking sales, carts and charges. */
final class MonthFigures
{
    public int $revenue = 0;
    public int $vat = 0;
    public int $orders = 0;
    public int $charges = 0;
    public int $carts = 0;
    public int $paid = 0;
    public int $lost = 0;
    public int $lostValue = 0;
    public int $value = 0;
}
