<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Money\Currency;

/**
 * account owns the shop profile: name, currency, VAT, delivery fees and the owner's PayPal and bank account. Sales keeps the
 * newest announced state; the settings it saved itself (PUT /settings) are overwritten by the next one.
 */
#[AsEventHandler('account.shop.updated.v1')]
final readonly class OnShopUpdated
{
    public function __construct(private ProfileRepository $profiles)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null) || !is_string($data['name'] ?? null) || !is_string($data['currency'] ?? null) || !is_numeric($data['tax_rate'] ?? null)) {
            throw new InvalidValue('account.shop.updated.v1 without shop_id, name, currency and tax_rate');
        }
        $currency = Currency::tryFrom($data['currency']) ?? throw new InvalidValue('account.shop.updated.v1 with an unknown currency');
        $version = is_int($envelope['aggregateversion'] ?? null) ? $envelope['aggregateversion'] : 0;
        $profile = $this->profiles->get($data['shop_id']) ?? throw new NotFound('shop not known yet');
        if ($version > 0 && $profile->profileVersion > $version) {
            return; // arrived late: a newer state is already known
        }
        $number = static fn (string $key): ?int => is_int($data[$key] ?? null) ? $data[$key] : null;
        $manual = is_array($data['manual_payments'] ?? null) ? $data['manual_payments'] : [];
        $bank = is_array($manual['bank'] ?? null) ? $manual['bank'] : null;
        $this->profiles->updateFromAccount($profile->withAccountProfile(
            $data['name'],
            $currency,
            (int) round((float) $data['tax_rate'] * 100),
            max(0, $number('delivery_fee') ?? 0),
            $number('free_delivery_from'),
            $number('express_fee'),
            is_string($manual['paypal'] ?? null) ? $manual['paypal'] : null,
            $bank === null ? null : array_filter(['holder' => $bank['holder'] ?? null, 'account' => $bank['account'] ?? null, 'bic' => $bank['bic'] ?? null], 'is_string'),
            max($version, $profile->profileVersion),
        ));
    }
}
