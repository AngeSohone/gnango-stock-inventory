<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Domain\PayerInfo;
use Gnango\Sales\Domain\PaymentMethod;

/**
 * Stripe's webhook -> the payment's outcome. The event is already authenticated (signature checked by the caller). It is then
 * checked against what Gnango created: the session must be the one stored on the payment, for the same amount and currency, on
 * the shop's own connected account. Anything else is ignored. Stripe retries until it gets a 2xx, so every outcome is a normal return.
 */
final readonly class HandleStripeEvent
{
    private const PAID = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];
    private const FAILED = ['checkout.session.async_payment_failed', 'checkout.session.expired'];

    public function __construct(private PaymentRepository $payments, private ProfileRepository $profiles, private ConfirmPayment $confirm, private UnitOfWork $unitOfWork)
    {
    }

    /** @param array<string, mixed> $event */
    public function __invoke(array $event): string
    {
        $kind = (string) ($event['type'] ?? '');
        if (!in_array($kind, [...self::PAID, ...self::FAILED], true)) {
            return 'ignored';
        }
        $session = $event['data']['object'] ?? null;
        $meta = is_array($session) ? ($session['metadata'] ?? null) : null;
        if (!is_array($session) || !is_array($meta) || !is_string($meta['payment_id'] ?? null) || !is_string($meta['shop_id'] ?? null) || !Ids::isValid($meta['payment_id']) || !Ids::isValid($meta['shop_id'])) {
            return 'ignored';
        }
        [$shopId, $paymentId] = [$meta['shop_id'], $meta['payment_id']];
        [$payment, $shop] = $this->unitOfWork->transactional($shopId, fn (): array => [$this->payments->get($shopId, $paymentId), $this->profiles->get($shopId)]);
        if ($payment === null || $payment->method !== PaymentMethod::CARD || $payment->providerRef() !== ($session['id'] ?? null)) {
            return 'ignored';
        }
        if ($shop === null || $shop->stripeAccountId === null || ($event['account'] ?? null) !== $shop->stripeAccountId) {
            return 'ignored'; // not from the shop's own connected account
        }
        if (!$payment->pending()) {
            return 'already';
        }
        $paid = in_array($kind, self::PAID, true);
        if ($paid) {
            if (($session['payment_status'] ?? null) !== 'paid') {
                return 'waiting'; // an asynchronous method: the final event comes later
            }
            if (($session['amount_total'] ?? null) !== $payment->amount->amount || strtoupper((string) ($session['currency'] ?? '')) !== $payment->amount->currency->value) {
                return 'ignored';
            }
        }
        try {
            ($this->confirm)($shopId, $paymentId, $paid, $kind === 'checkout.session.expired' ? 'checkout expired' : 'card payment failed', $paid ? self::payer($session) : null);
        } catch (NotFound) {
            return 'ignored';
        }

        return $paid ? 'confirmed' : 'failed';
    }

    /** Who paid, as Checkout collected it (`customer_details`): name, email, billing address. */
    /** @param array<array-key, mixed> $session */
    private static function payer(array $session): PayerInfo
    {
        $details = is_array($session['customer_details'] ?? null) ? $session['customer_details'] : [];
        $address = is_array($details['address'] ?? null) ? $details['address'] : [];

        return PayerInfo::clean($details['name'] ?? null, $details['email'] ?? null, $address['country'] ?? null, $address['city'] ?? null);
    }
}
