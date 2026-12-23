<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Marketing\Domain\Campaign;

/** inventory.supply.received.v1 → a draft campaign of the received products (one per supply). */
#[AsEventHandler('inventory.supply.received.v1')]
final readonly class OnSupplyReceived
{
    public function __construct(private CampaignRepository $campaigns, private ShopRepository $shops, private Items $items, private Clock $clock, private EventBus $events)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $shopId = $envelope['shopid'] ?? ($envelope['data']['shop_id'] ?? null);
        $supplyId = $envelope['subject'] ?? null;
        $lines = $envelope['data']['lines'] ?? null;
        if (!is_string($shopId) || !is_string($supplyId) || !is_array($lines)) {
            throw new InvalidValue('an inventory.supply.received event without shop, supply and lines');
        }
        $this->draft($shopId, $supplyId, array_map(static fn (mixed $l): array => [(string) ($l['variant_id'] ?? ''), (string) ($l['label'] ?? ''), (int) ($l['quantity'] ?? 0)], array_values(array_filter($lines, 'is_array'))));
    }

    /**
     * Inside a unit of work of the shop.
     *
     * @param list<array{string, string, int}> $lines variant id, label, received quantity
     *
     * @return ?Campaign null when nothing was received
     */
    public function draft(string $shopId, string $supplyId, array $lines): ?Campaign
    {
        $shop = $this->shops->get($shopId);
        $items = [];
        foreach ($lines as [$variantId, $label, $quantity]) {
            $items[] = $this->items->item($shopId, $shop, $variantId, $label, $quantity);
        }
        $campaign = $this->campaigns->forSupply($shopId, $supplyId);
        if ($campaign !== null) {
            $campaign->addReceived($items);
            $this->campaigns->save($campaign);

            return $campaign;
        }
        if (array_filter($items, static fn ($i): bool => ($i->quantity ?? 0) > 0) === []) {
            return null;
        }
        $campaign = Campaign::draft($shopId, $supplyId, $this->clock->now(), $items);
        $this->campaigns->add($campaign);
        $this->events->publish($campaign->pullEvents());

        return $campaign;
    }
}
