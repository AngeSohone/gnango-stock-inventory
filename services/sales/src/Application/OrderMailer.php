<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\ShopProfile;

/** The customer's emails about an order (French or English): received, shipped, and the invitation to review what they bought. A failure raises: the caller retries. */
interface OrderMailer
{
    public function sendReceived(Order $order, ShopProfile $shop, string $statusUrl): void;

    public function sendShipped(Order $order, ShopProfile $shop, string $statusUrl): void;

    /** @param list<string> $products */
    public function sendReviewInvitation(Order $order, ShopProfile $shop, array $products, string $reviewUrl): void;
}
