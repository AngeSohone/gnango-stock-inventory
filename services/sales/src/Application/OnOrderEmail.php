<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

/**
 * Emails about an order, sent from the order's own events. `sales.order.paid.v1`: thanks, the order is received and being prepared.
 * `sales.order.shipped.v1`: the carrier and the tracking code. Only Europe shops send them, only when the customer gave an address;
 * a failure (provider down) raises: the message is retried and the inbox does not remember it.
 */
#[AsEventHandler('sales.order.paid.v1')]
#[AsEventHandler('sales.order.shipped.v1')]
final readonly class OnOrderEmail
{
    public function __construct(private OrderRepository $orders, private ShopRepository $shops, private OrderMailer $mailer, private string $webAppUrl)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $shopId = (string) ($envelope['shopid'] ?? '');
        $order = $this->orders->get($shopId, (string) ($envelope['subject'] ?? ''));
        $shop = $this->shops->get($shopId);
        if ($order === null || $shop === null || !$shop->collectsEmail() || $order->buyer->email === null) {
            return;
        }
        $url = rtrim($this->webAppUrl, '/').'/o/'.$order->token;
        if (($envelope['type'] ?? '') === 'sales.order.shipped.v1') {
            $this->mailer->sendShipped($order, $shop, $url);
        } else {
            $this->mailer->sendReceived($order, $shop, $url);
        }
    }
}
