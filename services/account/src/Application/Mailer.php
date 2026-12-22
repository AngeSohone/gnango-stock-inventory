<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

/** E-mails the service sends. A failure is logged, never thrown: the thing the mail is about already exists. */
interface Mailer
{
    /** False when no SMTP server is configured: callers then only return the link. */
    public function enabled(): bool;

    public function sendInvitation(string $to, string $shopName, string $role, string $link, string $language, int $expiresInDays, ?string $temporaryPassword = null): void;

    public function sendPayoutConfirmation(string $to, string $shopName, string $provider, string $hint, string $link, string $language): void;
}
