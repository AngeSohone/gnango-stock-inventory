<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

interface ReceiptRenderer
{
    /** The receipt as a PDF document. */
    public function pdf(Sale $sale, ShopProfile $shop): string;
}
