<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

/** Where a campaign publishes: each is a social shop fed by the shop's own account. */
enum Channel: string
{
    case FACEBOOK = 'facebook'; // Facebook Shop (and Instagram Shopping): the shop's Meta commerce catalogue
    case WHATSAPP = 'whatsapp'; // WhatsApp Business catalogue (a Meta catalogue linked to the WhatsApp account)
    case TIKTOK = 'tiktok'; // TikTok Shop

    /** The plan feature that includes the channel. */
    public function feature(): string
    {
        return 'social.'.$this->value;
    }
}
