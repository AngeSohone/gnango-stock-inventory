<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

enum InvitationStatus: string
{
    case PENDING = 'pending';
    case ACCEPTED = 'accepted';
    case REVOKED = 'revoked';
}
