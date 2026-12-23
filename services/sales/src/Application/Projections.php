<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\CategoryRef;
use Gnango\Sales\Domain\Market;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\Rate;
use Gnango\Sales\Domain\VariantInfo;

/**
 * What sales learns from the other services' events (one thin handler class per event type delegates here). Each runs inside the
 * shop's transaction and its inbox check (HandlerRegistry), so a message delivered twice is applied once.
 */
final readonly class Projections
{
    /** account statuses in which the shop is closed to its customers */
    private const BLOCKED = ['expired', 'suspended'];

    public function __construct(
        private ShopRepository $shops,
        private CategoryRepository $categories,
        private ProductRepository $products,
        private AvailabilityRepository $availability,
        private OrderRepository $orders,
    ) {
    }

    /** @param array<string, mixed> $envelope */
    public function shopChanged(array $envelope): void
    {
        $data = self::data($envelope);
        $shop = $this->shops->lock(self::shopId($envelope));
        $shop->name = self::text($data['name'] ?? null) ?? $shop->name;
        $shop->slug = self::text($data['slug'] ?? null) ?? $shop->slug;
        if (array_key_exists('logo', $data)) {
            $shop->logo = self::text($data['logo']);
        }
        if (array_key_exists('manual_payments', $data)) {
            $manual = is_array($data['manual_payments']) ? $data['manual_payments'] : [];
            if (!isset($manual['paypal_merchant_id']) && $shop->paypalMerchantId() !== null) {
                $manual['paypal_merchant_id'] = $shop->paypalMerchantId(); // learned with the subscription: an edit of the profile keeps it
            }
            $shop->manualPayments = $manual;
        }
        if (self::text($data['currency'] ?? null) !== null) {
            $shop->currency = Currency::from((string) $data['currency']);
        }
        if (($country = self::text($data['country'] ?? null)) !== null) {
            $shop->country = $country;
            $market = self::text($data['market'] ?? null);
            $shop->market = $market !== null ? Market::from($market) : Market::forCountry($country);
        }
        if (isset($data['tax_rate']) && is_scalar($data['tax_rate'])) {
            $shop->taxBp = Rate::parse($data['tax_rate']);
        }
        if (array_key_exists('delivery_fee', $data)) {
            $shop->deliveryFee = (int) ($data['delivery_fee'] ?? 0);
            $shop->freeDeliveryFrom = !empty($data['free_delivery_from']) ? (int) $data['free_delivery_from'] : null;
            $shop->expressFee = !empty($data['express_fee']) ? (int) $data['express_fee'] : null;
        }
        $this->shops->save($shop);
    }

    /** @param array<string, mixed> $envelope */
    public function subscriptionChanged(array $envelope): void
    {
        $data = self::data($envelope);
        $version = (int) ($envelope['aggregateversion'] ?? 0);
        $shop = $this->shops->lock(self::shopId($envelope));
        if ($version > 0 && $shop->subscriptionVersion > $version) {
            return; // arrived late: a newer state is already known
        }
        $features = is_array($data['features'] ?? null) ? $data['features'] : [];
        $shop->features = array_values(array_unique(array_map('strval', $features)));
        $shop->blocked = in_array($data['status'] ?? null, self::BLOCKED, true);
        $endsAt = self::text($data['ends_at'] ?? null);
        $shop->planEndsAt = $endsAt === null ? null : new \DateTimeImmutable($endsAt);
        $shop->stripeAccountId = self::text($data['stripe_account_id'] ?? null);
        $shop->spiMerchantId = self::text($data['spi_merchant_id'] ?? null);
        if (array_key_exists('paypal_merchant_id', $data)) {
            $merchant = self::text($data['paypal_merchant_id']);
            $manual = $shop->manualPayments;
            if ($merchant === null) {
                unset($manual['paypal_merchant_id']);
            } else {
                $manual['paypal_merchant_id'] = $merchant;
            }
            $shop->manualPayments = $manual;
        }
        $shop->subscriptionVersion = max($version, $shop->subscriptionVersion);
        $this->shops->save($shop);
    }

    /** @param array<string, mixed> $envelope */
    public function categoryChanged(array $envelope): void
    {
        $data = self::data($envelope);
        $id = (string) ($envelope['subject'] ?? '');
        $version = (int) ($envelope['aggregateversion'] ?? 0);
        $known = $this->categories->get(self::shopId($envelope), $id);
        if ($known !== null && $version > 0 && $known->version > $version) {
            return; // arrived late
        }
        $this->categories->upsert(new CategoryRef($id, self::shopId($envelope), (string) ($data['name'] ?? ''), self::text($data['parent_id'] ?? null), $version));
    }

    /** @param array<string, mixed> $envelope */
    public function productChanged(array $envelope): void
    {
        $data = self::data($envelope);
        $shopId = self::shopId($envelope);
        $id = (string) ($envelope['subject'] ?? '');
        $version = (int) ($envelope['aggregateversion'] ?? 0);
        $known = $this->products->get($shopId, $id, lock: true);
        if ($known !== null && $version > 0 && $known->version > $version) {
            return; // arrived late
        }
        if (($envelope['type'] ?? '') === 'catalog.product.archived.v1') {
            if ($known !== null) {
                $known->active = false;
                $known->version = max($version, $known->version);
                $this->products->upsert($known);
            }

            return;
        }
        $variants = [];
        foreach (is_array($data['variants'] ?? null) ? $data['variants'] : [] as $v) {
            if (!is_array($v) || !($v['active'] ?? true)) {
                continue;
            }
            $prices = [];
            foreach (is_array($v['prices'] ?? null) ? $v['prices'] : [] as $p) {
                $prices[] = new Money((int) $p['amount'], Currency::from((string) $p['currency']));
            }
            $attributes = is_array($v['attributes'] ?? null) ? array_map('strval', $v['attributes']) : [];
            $variants[(string) $v['variant_id']] = new VariantInfo((string) ($v['sku'] ?? ''), $attributes, $prices, self::text($v['title'] ?? null));
        }
        $this->products->upsert(new ProductRef(
            $id, $shopId, (string) ($data['name'] ?? ''), self::text($data['description'] ?? null), self::text($data['brand'] ?? null),
            array_values(array_map('strval', is_array($data['images'] ?? null) ? $data['images'] : [])), self::text($data['video'] ?? null),
            (bool) ($data['active'] ?? true), (bool) ($data['published'] ?? true), $variants, $version,
            isset($data['tax_rate']) && is_scalar($data['tax_rate']) ? Rate::parse($data['tax_rate']) : null,
            self::text($data['category_id'] ?? null), is_array($data['discount'] ?? null) && $data['discount'] !== [] ? $data['discount'] : null,
        ));
    }

    /** @param array<string, mixed> $envelope */
    public function stockChanged(array $envelope): void
    {
        $data = self::data($envelope);
        $this->availability->set(self::shopId($envelope), (string) $data['variant_id'], (string) $data['location_id'], (int) $data['available'], (int) ($envelope['aggregateversion'] ?? 0));
    }

    /** @param array<string, mixed> $envelope */
    public function reservation(array $envelope): void
    {
        $data = self::data($envelope);
        $reference = (string) ($data['reference'] ?? '');
        if (!Ids::isValid($reference)) {
            return; // a hold made through the API for something else
        }
        $order = $this->orders->get(self::shopId($envelope), $reference, lock: true);
        if ($order === null) {
            return;
        }
        if (($envelope['type'] ?? '') === 'inventory.reservation.held.v1') {
            $order->stockHeld(new \DateTimeImmutable((string) $data['expires_at']));
        } else {
            $order->stockRefused(array_values(is_array($data['shortages'] ?? null) ? $data['shortages'] : []));
        }
        $this->orders->save($order);
    }

    /**
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private static function data(array $envelope): array
    {
        return is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
    }

    /** @param array<string, mixed> $envelope */
    private static function shopId(array $envelope): string
    {
        return (string) ($envelope['shopid'] ?? '');
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
