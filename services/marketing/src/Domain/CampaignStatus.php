<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

enum CampaignStatus: string
{
    case DRAFT = 'draft'; // prepared from the reception, waiting for the owner
    case PUBLISHED = 'published'; // published on at least one channel
}
