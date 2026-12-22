<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Mail;

use Gnango\Account\Application\Mailer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** SMTP_HOST empty: nothing is sent. `starttls` (port 587), `ssl` (implicit TLS, port 465) or `none` (development relays such as Mailpit). */
final class MailerFactory
{
    public static function create(string $host, int $port, string $username, string $password, string $sender, string $security, ?LoggerInterface $logger = null): Mailer
    {
        if ($host === '') {
            return new NoMailer();
        }
        if (!in_array($security, ['starttls', 'ssl', 'none'], true)) {
            throw new \InvalidArgumentException('SMTP_SECURITY is starttls, ssl or none');
        }
        $transport = new EsmtpTransport($host, $port, $security === 'ssl');
        if ($security === 'none') {
            $transport->setAutoTls(false);
        } elseif ($security === 'starttls') {
            $transport->setRequireTls(true);
        }
        if ($username !== '') {
            $transport->setUsername($username)->setPassword($password);
        }

        return new SmtpMailer(new SymfonyMailer($transport), $sender, $logger);
    }
}
