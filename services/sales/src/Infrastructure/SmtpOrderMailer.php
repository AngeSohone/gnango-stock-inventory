<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Error\UpstreamError;
use Gnango\Sales\Application\OrderMailer;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\ShopProfile;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** Over SMTP (any provider: SES, Brevo, Resend, Postmark... or Mailpit in dev). Not tested against a real provider. */
final readonly class SmtpOrderMailer implements OrderMailer
{
    public function __construct(private MailerInterface $mailer, private string $sender)
    {
    }

    public function sendReceived(Order $order, ShopProfile $shop, string $statusUrl): void
    {
        $this->deliver($order, $shop, OrderEmails::render('received', $order, $shop, $statusUrl));
    }

    public function sendShipped(Order $order, ShopProfile $shop, string $statusUrl): void
    {
        $this->deliver($order, $shop, OrderEmails::render('shipped', $order, $shop, $statusUrl));
    }

    public function sendReviewInvitation(Order $order, ShopProfile $shop, array $products, string $reviewUrl): void
    {
        $this->deliver($order, $shop, OrderEmails::renderReviewInvitation($order, $shop, $products, $reviewUrl));
    }

    /** @param array{0: string, 1: string, 2: string} $content subject, text, HTML */
    private function deliver(Order $order, ShopProfile $shop, array $content): void
    {
        $address = Address::create($this->sender);
        $message = (new Email())
            ->from(new Address($address->getAddress(), $shop->name.' via Gnango'))
            ->to((string) $order->buyer->email)
            ->subject($content[0])
            ->text($content[1])
            ->html($content[2]);
        $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated'); // transactional: no auto-reply loops
        try {
            $this->mailer->send($message);
        } catch (TransportExceptionInterface $e) {
            throw new UpstreamError('the email could not be sent: '.$e->getMessage(), 'EMAIL_ERROR');
        }
    }
}
