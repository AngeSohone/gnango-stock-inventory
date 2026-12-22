<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Mail;

use Gnango\Account\Application\Mailer;

/** No SMTP server configured: the invitation link is only returned by the API. */
final class NoMailer implements Mailer
{
    public function enabled(): bool
    {
        return false;
    }

    public function sendInvitation(string $to, string $shopName, string $role, string $link, string $language, int $expiresInDays, ?string $temporaryPassword = null): void
    {
    }

    public function sendPayoutConfirmation(string $to, string $shopName, string $provider, string $hint, string $link, string $language): void
    {
    }
}
