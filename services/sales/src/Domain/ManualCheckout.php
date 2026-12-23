<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** Where the customer is sent to pay the owner directly: a PayPal.me link with the amount, or the order page; and what a transfer's QR code encodes. */
final class ManualCheckout
{
    /**
     * @param array<string, mixed> $details the shop's manual payment details
     *
     * @return array{0: string, 1: ?string} the link and the QR content
     */
    public static function of(array $details, PaymentMethod $method, Order $order, string $pageUrl): array
    {
        $total = $order->total();
        if ($method === PaymentMethod::PAYPAL) {
            $target = is_string($details['paypal'] ?? null) ? $details['paypal'] : '';
            if (str_starts_with($target, 'https://')) {
                // paypal.me/<name>/<amount><CUR> opens PayPal with the amount filled in
                return in_array($total->currency->value, ['EUR', 'USD'], true) ? [rtrim($target, '/').'/'.$total->decimal().$total->currency->value, null] : [$target, null];
            }

            return [$pageUrl, null]; // an email has no link: the page shows it
        }
        $bank = is_array($details['bank'] ?? null) ? $details['bank'] : [];
        $account = is_string($bank['account'] ?? null) ? $bank['account'] : '';
        if ($total->currency->value === 'EUR' && strlen($account) >= 15 && ctype_alpha(substr($account, 0, 2))) {
            $epc = implode("\n", ['BCD', '002', '1', 'SCT', (string) ($bank['bic'] ?? ''), mb_substr((string) ($bank['holder'] ?? ''), 0, 70), $account, 'EUR'.$total->decimal(), '', mb_substr($order->number, 0, 35), '']);

            return [$pageUrl, $epc];
        }

        return [$pageUrl, null];
    }
}
