<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Domain\PayerInfo;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Infrastructure\Payments\SpiGateway;
use Gnango\Sales\Infrastructure\Payments\SpiNotification;

/** The SPI participant's notification -> the payment's outcome. Already authenticated; checked against what Gnango created (provider id, beneficiary, amount, currency), otherwise ignored. */
final readonly class HandleSpiNotification
{
    public function __construct(private PaymentRepository $payments, private ProfileRepository $profiles, private ConfirmPayment $confirm, private UnitOfWork $unitOfWork)
    {
    }

    /** @param array<string, mixed> $body */
    public function __invoke(array $body): string
    {
        $note = SpiNotification::parse($body);
        $ids = $note === null ? null : SpiGateway::parseReference($note['reference']);
        if ($note === null || $ids === null) {
            return 'ignored';
        }
        [$shopId, $paymentId] = $ids;
        [$payment, $shop] = $this->unitOfWork->transactional($shopId, fn (): array => [$this->payments->get($shopId, $paymentId), $this->profiles->get($shopId)]);
        if ($payment === null || $payment->method !== PaymentMethod::SPI || $payment->providerRef() !== $note['provider_ref']) {
            return 'ignored';
        }
        if ($shop === null || $shop->spiMerchantId === null || $note['beneficiary'] !== $shop->spiMerchantId) {
            return 'ignored';
        }
        if (!$payment->pending()) {
            return 'already';
        }
        $paid = $note['status'] === 'paid';
        if ($paid && ($note['amount'] !== $payment->amount->amount || $note['currency'] !== $payment->amount->currency->value)) {
            return 'ignored';
        }
        $payer = $note['payer'];
        try {
            ($this->confirm)($shopId, $paymentId, $paid, 'mobile payment failed or expired', $paid ? PayerInfo::clean($payer['name'] ?? null, $payer['email'] ?? null, $payer['country'] ?? null, $payer['city'] ?? null) : null);
        } catch (NotFound) {
            return 'ignored';
        }

        return $paid ? 'confirmed' : 'failed';
    }
}
