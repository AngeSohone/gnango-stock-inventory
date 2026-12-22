<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Domain\PayerInfo;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/** PayPal's webhook: the customer approved the order -> we capture it; the capture completed -> the sale is confirmed. The browser's return to the order page confirms nothing. */
final readonly class HandlePayPalEvent
{
    private const FAILED = ['PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED'];

    public function __construct(private PaymentRepository $payments, private ProfileRepository $profiles, private ConfirmPayment $confirm, private PayPalApi $paypal, private UnitOfWork $unitOfWork)
    {
    }

    /** @param array<string, mixed> $event */
    public function __invoke(array $event): string
    {
        $kind = (string) ($event['event_type'] ?? '');
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        if ($kind === 'CHECKOUT.ORDER.APPROVED') {
            $unit = is_array($resource['purchase_units'][0] ?? null) ? $resource['purchase_units'][0] : [];

            return $this->approved((string) ($resource['id'] ?? ''), $unit);
        }
        if ($kind === 'PAYMENT.CAPTURE.COMPLETED' || in_array($kind, self::FAILED, true)) {
            return $this->captured($kind, $resource);
        }

        return 'ignored';
    }

    /** @return array{Payment, ShopProfile}|null */
    private function find(mixed $customId): ?array
    {
        [$shopId, $paymentId] = array_pad(explode(':', (string) $customId, 2), 2, '');
        if (!Ids::isValid($shopId) || !Ids::isValid($paymentId)) {
            return null;
        }
        [$payment, $shop] = $this->unitOfWork->transactional($shopId, fn (): array => [$this->payments->get($shopId, $paymentId), $this->profiles->get($shopId)]);

        return $payment === null || $shop === null || $payment->method !== PaymentMethod::PAYPAL_CHECKOUT ? null : [$payment, $shop];
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function approved(string $paypalOrder, array $unit): string
    {
        $found = $this->find($unit['custom_id'] ?? null);
        if ($found === null || $paypalOrder === '' || $found[0]->providerRef() !== $paypalOrder) {
            return 'ignored';
        }
        [$payment, $shop] = $found;
        $merchant = $shop->paypalMerchantId;
        $payee = is_array($unit['payee'] ?? null) ? ($unit['payee']['merchant_id'] ?? null) : null;
        if ($merchant === null || $payee !== $merchant) {
            return 'ignored'; // not payable to the shop's own PayPal account
        }
        if (!$payment->pending()) {
            return 'already';
        }
        $done = $this->paypal->capture($paypalOrder, $merchant);
        if (($done['status'] ?? null) !== 'COMPLETED') {
            return 'waiting'; // the capture webhook, or a retry of this one, settles it
        }

        return $this->pay($payment, self::captureOf($done), self::payer($done));
    }

    /** @param array<string, mixed> $capture */
    private function captured(string $kind, array $capture): string
    {
        $found = $this->find($capture['custom_id'] ?? null);
        if ($found === null) {
            return 'ignored';
        }
        $payment = $found[0];
        if (!$payment->pending()) {
            return 'already';
        }
        if (in_array($kind, self::FAILED, true)) {
            return $this->settle($payment, false, 'PayPal payment refused', null);
        }

        return $this->pay($payment, $capture, null);
    }

    /** @param array<string, mixed> $capture */
    private function pay(Payment $payment, array $capture, ?PayerInfo $payer): string
    {
        $amount = is_array($capture['amount'] ?? null) ? $capture['amount'] : [];
        if ((string) ($amount['value'] ?? '') !== $payment->amount->decimal() || strtoupper((string) ($amount['currency_code'] ?? '')) !== $payment->amount->currency->value) {
            return 'ignored';
        }

        return $this->settle($payment, true, '', $payer);
    }

    private function settle(Payment $payment, bool $paid, string $reason, ?PayerInfo $payer): string
    {
        try {
            ($this->confirm)($payment->shopId, $payment->id, $paid, $reason, $payer);
        } catch (NotFound) {
            return 'ignored';
        }

        return $paid ? 'confirmed' : 'failed';
    }

    /**
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    private static function captureOf(array $order): array
    {
        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;

        return is_array($capture) ? $capture : [];
    }

    /** @param array<string, mixed> $order */
    private static function payer(array $order): PayerInfo
    {
        $payer = is_array($order['payer'] ?? null) ? $order['payer'] : [];
        $name = is_array($payer['name'] ?? null) ? $payer['name'] : [];
        $full = trim(((string) ($name['given_name'] ?? '')).' '.((string) ($name['surname'] ?? '')));
        $address = is_array($payer['address'] ?? null) ? $payer['address'] : [];

        return PayerInfo::clean($full, $payer['email_address'] ?? null, $address['country_code'] ?? null);
    }
}
