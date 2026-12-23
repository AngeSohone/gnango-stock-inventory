<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/** WhatsApp Business from Gnango's own number: the opt-in request and the shop's product announcement (templates approved by Meta). */
interface WhatsAppMessenger
{
    /** @throws \Gnango\Kernel\Error\UpstreamError WHATSAPP_UNAVAILABLE (not set up) or WHATSAPP_ERROR */
    public function sendOptIn(string $phone, string $shopName, string $customerId, string $language): string;

    /** @throws \Gnango\Kernel\Error\UpstreamError WHATSAPP_UNAVAILABLE (not set up) or WHATSAPP_ERROR */
    public function sendNews(string $phone, string $shopName, string $productName, string $link, string $language): string;
}
