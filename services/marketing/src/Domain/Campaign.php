<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/**
 * Campaigns: the products of a received supply, one product's own post, or the whole catalogue, published as product posts on
 * social shops.
 */
final class Campaign extends AggregateRoot
{
    /**
     * @param list<CampaignItem> $items
     * @param list<Publication>  $publications
     */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly ?string $supplyId, // exactly one of supplyId (the products of a reception)…
        public readonly \DateTimeImmutable $createdAt,
        public array $items,
        private array $publications,
        private CampaignStatus $status,
        private int $version,
        public readonly ?string $productId, // …productId (one product's own post, from its page)…
        public readonly bool $catalog, // …or the whole catalogue (one per shop), from the products page
    ) {
    }

    /** @param list<CampaignItem> $items */
    public static function forCatalog(string $shopId, \DateTimeImmutable $now, array $items): self
    {
        $campaign = new self(Ids::new(), $shopId, null, $now, $items, [], CampaignStatus::DRAFT, 1, null, true);
        $campaign->drafted();

        return $campaign;
    }

    /** @param list<CampaignItem> $items */
    public static function forProduct(string $shopId, string $productId, \DateTimeImmutable $now, array $items): self
    {
        $campaign = new self(Ids::new(), $shopId, null, $now, $items, [], CampaignStatus::DRAFT, 1, $productId, false);
        $campaign->drafted();

        return $campaign;
    }

    /** @param list<CampaignItem> $items */
    public static function draft(string $shopId, string $supplyId, \DateTimeImmutable $now, array $items): self
    {
        $campaign = new self(Ids::new(), $shopId, $supplyId, $now, [], [], CampaignStatus::DRAFT, 1, null, false);
        $campaign->addReceived($items);
        $campaign->drafted();

        return $campaign;
    }

    /**
     * @param list<CampaignItem> $items
     * @param list<Publication>  $publications
     */
    public static function restore(string $id, string $shopId, ?string $supplyId, ?string $productId, bool $catalog, \DateTimeImmutable $createdAt, array $items, array $publications, CampaignStatus $status, int $version): self
    {
        return new self($id, $shopId, $supplyId, $createdAt, $items, $publications, $status, $version, $productId, $catalog);
    }

    public function status(): CampaignStatus
    {
        return $this->status;
    }

    public function version(): int
    {
        return $this->version;
    }

    /** The repository saved it: the stored version moves on. */
    public function markSaved(): void
    {
        ++$this->version;
    }

    /** @return list<Publication> */
    public function publications(): array
    {
        return $this->publications;
    }

    /**
     * A partial reception, then the rest: one campaign per supply, quantities add up.
     *
     * @param list<CampaignItem> $items
     */
    public function addReceived(array $items): void
    {
        $byVariant = [];
        foreach ($this->items as $item) {
            $byVariant[$item->variantId] = $item;
        }
        foreach ($items as $item) {
            if ($item->quantity === null || $item->quantity <= 0) {
                continue;
            }
            if (isset($byVariant[$item->variantId])) {
                $byVariant[$item->variantId]->quantity = ($byVariant[$item->variantId]->quantity ?? 0) + $item->quantity;
            } else {
                $this->items[] = $item;
                $byVariant[$item->variantId] = $item;
            }
        }
    }

    /**
     * Posts show the product as it is now (a photo or a price added after the reception): details come from `$current`, the
     * received quantity stays the campaign's own.
     *
     * @param array<string, CampaignItem> $current
     */
    public function refresh(array $current): void
    {
        foreach ($this->items as $n => $item) {
            $fresh = $current[$item->variantId] ?? null;
            if ($fresh !== null) {
                $this->items[$n] = $fresh->withQuantity($item->quantity);
            }
        }
    }

    /** @return list<CampaignItem> */
    public function publishable(): array
    {
        return array_values(array_filter($this->items, static fn (CampaignItem $i): bool => $i->problems() === []));
    }

    public function lastPublication(Channel $channel): ?Publication
    {
        foreach (array_reverse($this->publications) as $publication) {
            if ($publication->channel === $channel) {
                return $publication;
            }
        }

        return null;
    }

    public function recordPublication(Publication $publication): void
    {
        $this->publications[] = $publication;
        if ($publication->published !== []) {
            $this->status = CampaignStatus::PUBLISHED;
        }
        $published = array_keys($publication->published);
        $failed = array_keys($publication->failed);
        sort($published);
        sort($failed);
        $this->record(new CampaignEvent(CampaignEvent::PUBLISHED, $this->id, $this->shopId, $this->version + 1, [
            'supply_id' => $this->supplyId,
            'product_id' => $this->productId,
            'channel' => $publication->channel->value,
            'published' => $published,
            'failed' => $failed,
            'sandbox' => $publication->sandbox,
        ]));
    }

    private function drafted(): void
    {
        $this->record(new CampaignEvent(CampaignEvent::DRAFTED, $this->id, $this->shopId, $this->version, [
            'supply_id' => $this->supplyId,
            'product_id' => $this->productId,
            'variants' => array_map(static fn (CampaignItem $i): string => $i->variantId, $this->items),
        ]));
    }
}
