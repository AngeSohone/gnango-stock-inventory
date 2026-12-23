<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\CampaignItem;

/** One product as a social shop receives it; `link` is its payment page on Gnango. */
final readonly class Post
{
    /** @param ?string $knownId its id on the social shop from an earlier publication: update, not create */
    public function __construct(public CampaignItem $item, public string $link, public ?string $knownId = null)
    {
    }
}
