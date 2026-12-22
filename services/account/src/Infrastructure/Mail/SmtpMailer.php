<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Mail;

use Gnango\Account\Application\Mailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Any SMTP provider (OVH, Brevo, SES, Postmark, Resend… or Mailpit in development). A failure is logged, never thrown. */
final readonly class SmtpMailer implements Mailer
{
    public function __construct(private MailerInterface $mailer, private string $sender, private ?LoggerInterface $logger = null)
    {
    }

    public function enabled(): bool
    {
        return true;
    }

    public function sendInvitation(string $to, string $shopName, string $role, string $link, string $language, int $expiresInDays, ?string $temporaryPassword = null): void
    {
        [$subject, $text, $html] = MailTemplates::invitation($shopName, $role, $link, $language, $expiresInDays, $to, $temporaryPassword);
        $this->deliver($to, $subject, $text, $html, 'invitation');
    }

    public function sendPayoutConfirmation(string $to, string $shopName, string $provider, string $hint, string $link, string $language): void
    {
        [$subject, $text, $html] = MailTemplates::payoutConfirmation($shopName, $provider, $hint, $link, $language);
        $this->deliver($to, $subject, $text, $html, 'payout confirmation');
    }

    private function deliver(string $to, string $subject, string $text, string $html, string $what): void
    {
        try {
            $email = (new Email())
                ->from(Address::create($this->sender))
                ->to($to)
                ->subject($subject)
                ->text($text)
                ->html($html);
            $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            $this->mailer->send($email);
        } catch (TransportExceptionInterface|\Symfony\Component\Mime\Exception\ExceptionInterface $e) {
            // the thing the mail is about exists and its link was returned to the caller: a mail failure must not hide that
            $this->logger?->error("{$what} email not sent: ".$e->getMessage());
        }
    }
}
