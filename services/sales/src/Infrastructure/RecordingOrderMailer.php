<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\OrderMailer;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\ShopProfile;

/** Tests: keeps what would have been sent. */
final class RecordingOrderMailer implements OrderMailer
{
    /** @var list<array{kind: string, to: ?string, subject: string, text: string}> */
    public array $sent = [];
    public bool $failing = false;

    public function sendReceived(Order $order, ShopProfile $shop, string $statusUrl): void
    {
        $this->keep('received', $order, OrderEmails::render('received', $order, $shop, $statusUrl));
    }

    public function sendShipped(Order $order, ShopProfile $shop, string $statusUrl): void
    {
        $this->keep('shipped', $order, OrderEmails::render('shipped', $order, $shop, $statusUrl));
    }

    public function sendReviewInvitation(Order $order, ShopProfile $shop, array $products, string $reviewUrl): void
    {
        $this->keep('review', $order, OrderEmails::renderReviewInvitation($order, $shop, $products, $reviewUrl));
    }

    /** @param array{0: string, 1: string, 2: string} $content */
    private function keep(string $kind, Order $order, array $content): void
    {
        if ($this->failing) {
            throw new \RuntimeException('the provider is down');
        }
        $this->sent[] = ['kind' => $kind, 'to' => $order->buyer->email, 'subject' => $content[0], 'text' => $content[1]];
    }
}
