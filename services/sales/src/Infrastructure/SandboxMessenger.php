<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\WhatsAppMessenger;

/** Dev and tests: nothing leaves the machine; what would be sent is kept. */
final class SandboxMessenger implements WhatsAppMessenger
{
    /** @var list<array<string, string>> */
    public array $sent = [];

    public function sendOptIn(string $phone, string $shopName, string $customerId, string $language): string
    {
        $this->sent[] = ['kind' => 'optin', 'phone' => $phone, 'shop_name' => $shopName, 'customer_id' => $customerId, 'language' => $language];

        return 'sandbox-'.count($this->sent);
    }

    public function sendNews(string $phone, string $shopName, string $productName, string $link, string $language): string
    {
        $this->sent[] = ['kind' => 'news', 'phone' => $phone, 'shop_name' => $shopName, 'product' => $productName, 'link' => $link];

        return 'sandbox-'.count($this->sent);
    }
}
