<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Mail;

use Gnango\Account\Application\Mailer;

/** Test environment: keeps what would have been sent. */
final class RecordingMailer implements Mailer
{
    public bool $enabled = false;
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function sendInvitation(string $to, string $shopName, string $role, string $link, string $language, int $expiresInDays, ?string $temporaryPassword = null): void
    {
        $this->sent[] = ['kind' => 'invitation', 'to' => $to, 'shop' => $shopName, 'role' => $role, 'link' => $link, 'language' => $language, 'days' => $expiresInDays, 'password' => $temporaryPassword];
    }

    public function sendPayoutConfirmation(string $to, string $shopName, string $provider, string $hint, string $link, string $language): void
    {
        $this->sent[] = ['kind' => 'payout', 'to' => $to, 'shop' => $shopName, 'provider' => $provider, 'hint' => $hint, 'link' => $link, 'language' => $language];
    }
}
