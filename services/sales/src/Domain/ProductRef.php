<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** What the payment page shows of a product, from catalog events. */
final class ProductRef
{
    /**
     * @param list<string>               $images
     * @param array<string, VariantInfo> $variants by variant id
     * @param ?array<string, mixed>      $discount the sale: {percent, label, starts_at, ends_at}
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $shopId,
        public string $name,
        public ?string $description = null,
        public ?string $brand = null,
        public array $images = [],
        public ?string $video = null,
        public bool $active = true,
        public bool $published = true,
        public array $variants = [],
        public int $version = 0,
        public ?int $taxBp = null,
        public ?string $categoryId = null,
        public ?array $discount = null,
    ) {
    }

    /** The sale running now (percentage, name, end), if any; outside its dates there is none. */
    public function sale(\DateTimeImmutable $now): ?Promo
    {
        $d = $this->discount;
        if ($d === null || !is_numeric($d['percent'] ?? null)) {
            return null;
        }
        $starts = is_string($d['starts_at'] ?? null) && $d['starts_at'] !== '' ? new \DateTimeImmutable($d['starts_at']) : null;
        $ends = is_string($d['ends_at'] ?? null) && $d['ends_at'] !== '' ? new \DateTimeImmutable($d['ends_at']) : null;
        if (($starts !== null && $now < $starts) || ($ends !== null && $now >= $ends)) {
            return null;
        }

        return new Promo((int) $d['percent'], is_string($d['label'] ?? null) ? $d['label'] : null, $ends);
    }

    /** The price a customer pays now: the catalogue price less the running sale. */
    public function priceAt(string $variantId, ?Currency $currency, \DateTimeImmutable $now): ?Money
    {
        $base = ($this->variants[$variantId] ?? null)?->price($currency);
        $sale = $this->sale($now);

        return $base === null || $sale === null ? $base : $sale->apply($base);
    }

    public function title(string $variantId): string
    {
        $suffix = ($this->variants[$variantId] ?? null)?->label() ?? '';

        return $suffix !== '' && count($this->variants) > 1 ? "{$this->name} ({$suffix})" : $this->name;
    }
}
