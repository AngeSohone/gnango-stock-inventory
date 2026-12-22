<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/** What one month adds up to. */
final class MonthTally
{
    public int $revenue = 0;
    public int $vat = 0;
    public int $orders = 0;
    public int $charges = 0;
    public int $carts = 0;
    public int $paid = 0;
    public int $lost = 0;
    public int $lostValue = 0;
    public int $cartsValue = 0;
}
