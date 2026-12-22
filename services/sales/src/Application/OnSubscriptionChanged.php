<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Messaging\AsEventHandler;

/** account tells what the shop's plan includes and which provider accounts are approved: Stripe, PayPal, SPI, features, blocked. */
#[AsEventHandler('account.subscription.changed.v1')]
final readonly class OnSubscriptionChanged
{
    private const BLOCKED = ['suspended', 'cancelled', 'blocked'];

    public function __construct(private ProfileRepository $profiles)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null)) {
            throw new InvalidValue('account.subscription.changed.v1 without shop_id');
        }
        $version = is_int($envelope['aggregateversion'] ?? null) ? $envelope['aggregateversion'] : 0;
        $profile = $this->profiles->get($data['shop_id']) ?? throw new NotFound('shop not known yet');
        if ($version > 0 && $profile->subscriptionVersion > $version) {
            return; // arrived late: a newer state is already known
        }
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;
        $features = is_array($data['features'] ?? null) ? array_values(array_filter($data['features'], 'is_string')) : null;
        $this->profiles->updateBilling($profile->withBilling(
            $text('stripe_account_id'),
            $text('paypal_merchant_id'),
            $text('spi_merchant_id'),
            $features,
            in_array($data['status'] ?? null, self::BLOCKED, true),
            max($version, $profile->subscriptionVersion),
        ));
    }
}
