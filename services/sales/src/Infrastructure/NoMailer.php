<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\OrderMailer;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\ShopProfile;
use Psr\Log\LoggerInterface;

/** No SMTP server configured: nothing is sent, and the log says so (the order is not affected). */
final readonly class NoMailer implements OrderMailer
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function sendReceived(Order $order, ShopProfile $shop, string $statusUrl): void
    {
        $this->warn($order);
    }

    public function sendShipped(Order $order, ShopProfile $shop, string $statusUrl): void
    {
        $this->warn($order);
    }

    public function sendReviewInvitation(Order $order, ShopProfile $shop, array $products, string $reviewUrl): void
    {
        $this->warn($order);
    }

    private function warn(Order $order): void
    {
        $this->logger->warning('email not sent: SMTP is not configured', ['order' => $order->number]);
    }
}
