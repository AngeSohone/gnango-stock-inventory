<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

/** A campaign was drafted or published: what it is about and, for a publication, what happened. */
final readonly class CampaignEvent implements DomainEvent, Versioned
{
    public const DRAFTED = 'marketing.campaign.drafted.v1';
    public const PUBLISHED = 'marketing.campaign.published.v1';

    /** @param array<string, mixed> $data */
    public function __construct(private string $type, private string $campaignId, private string $shopId, private int $version, private array $data)
    {
    }

    public function type(): string
    {
        return $this->type;
    }

    public function subject(): string
    {
        return $this->campaignId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return $this->data;
    }
}
