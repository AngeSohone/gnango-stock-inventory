<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/**
 * An order of a shop, online (waiting for its stock, then for its payment) or taken in the shop (paid at once). A paid order always
 * becomes a sale with a numbered receipt. Money in minor units; the version is the one read, the repository adds one when it saves.
 */
final class Order extends AggregateRoot
{
    public const PAYMENT_WINDOW = 'PT20M'; // an online order not paid in time gives its units back
    public const PAY_ON_DELIVERY_WINDOW = 'PT24H'; // the units stay held until the courier delivers and is paid
    public const MANUAL_HOLD = 'PT48H'; // the units wait this long for a transfer, once the customer chose it
    public const MAX_LINES = 50;
    public const MAX_QUANTITY = 999;
    private const LANGUAGES = ['fr', 'en'];

    /**
     * @param list<OrderLine>            $lines
     * @param list<array<string, mixed>> $shortages
     */
    public function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $number, // C-000042, per shop
        public readonly Channel $channel,
        public readonly Buyer $buyer,
        public readonly array $lines,
        public readonly Currency $currency,
        public readonly \DateTimeImmutable $createdAt,
        public OrderStatus $status = OrderStatus::PLACED,
        public readonly string $token = '',
        public ?\DateTimeImmutable $expiresAt = null,
        public readonly ?string $campaignId = null,
        public readonly ?string $createdBy = null, // the vendor, for sales in the shop
        public readonly ?string $note = null,
        public ?\DateTimeImmutable $paidAt = null,
        public ?string $closedReason = null,
        public array $shortages = [],
        public readonly ?DeliveryAddress $delivery = null,
        public readonly ?Money $deliveryFee = null,
        public readonly DeliveryOption $deliveryOption = DeliveryOption::STANDARD,
        public readonly int $deliveryTaxBp = 0,
        public readonly bool $payOnDelivery = false,
        public readonly ?string $courierToken = null,
        public ?string $courierPhone = null,
        public ?int $courierFee = null,
        public ?\DateTimeImmutable $courierSettledAt = null,
        public readonly string $language = 'fr',
        public ?string $carrier = null,
        public ?string $trackingCode = null,
        public ?string $trackingUrl = null,
        public ?\DateTimeImmutable $shippedAt = null,
        public ?\DateTimeImmutable $deliveredAt = null,
        public ?\DateTimeImmutable $reviewInvitedAt = null,
        public int $version = 1,
    ) {
    }

    /**
     * An online order: inventory is asked to hold the units. Paid on delivery: the hold lasts a day and a courier link is made.
     *
     * @param list<OrderLine> $lines
     */
    public static function place(
        string $shopId,
        string $number,
        Channel $channel,
        Buyer $buyer,
        array $lines,
        Currency $currency,
        \DateTimeImmutable $now,
        ?string $campaignId = null,
        ?string $createdBy = null,
        ?string $note = null,
        ?DeliveryAddress $delivery = null,
        ?Money $deliveryFee = null,
        DeliveryOption $deliveryOption = DeliveryOption::STANDARD,
        int $deliveryTaxBp = 0,
        bool $payOnDelivery = false,
        ?string $courierPhone = null,
        ?int $courierFee = null,
        string $language = 'fr',
    ): self {
        self::checkLines($lines, $currency);
        $window = self::PAYMENT_WINDOW;
        if ($payOnDelivery) {
            if ($delivery === null) {
                throw new SalesError('payment on delivery needs a delivery address', 'DELIVERY_REQUIRED');
            }
            $window = self::PAY_ON_DELIVERY_WINDOW;
        }
        $note = mb_substr(trim((string) $note), 0, 500);
        $order = new self(
            Ids::new(), $shopId, $number, $channel, $buyer, $lines, $currency, $now,
            token: self::publicToken(), expiresAt: $now->add(new \DateInterval($window)), campaignId: $campaignId, createdBy: $createdBy,
            note: $note === '' ? null : $note, delivery: $delivery, deliveryFee: $deliveryFee, deliveryOption: $deliveryOption,
            deliveryTaxBp: $deliveryTaxBp, payOnDelivery: $payOnDelivery, courierToken: $payOnDelivery ? self::publicToken() : null,
            language: in_array($language, self::LANGUAGES, true) ? $language : 'fr',
        );
        if ($courierPhone !== null && $courierFee !== null) {
            $order->assignCourier($courierPhone, $courierFee);
        }
        $order->record(new SalesEvent(SalesEvent::ORDER_PLACED, $order->id, $shopId, [
            'number' => $number,
            'channel' => $channel->value,
            'expires_at' => $order->expiresAt?->format(\DATE_ATOM) ?? '',
            'lines' => array_map(static fn (OrderLine $l): array => $l->asEvent(), $lines),
        ]));

        return $order;
    }

    /**
     * Recorded by a vendor and paid at once (cash, mobile money received by the shop).
     *
     * @param list<OrderLine> $lines
     */
    public static function inShop(string $shopId, string $number, Channel $channel, Buyer $buyer, array $lines, Currency $currency, \DateTimeImmutable $now, string $vendorId, ?string $note = null): self
    {
        self::checkLines($lines, $currency);
        $note = mb_substr(trim((string) $note), 0, 500);
        $order = new self(Ids::new(), $shopId, $number, $channel, $buyer, $lines, $currency, $now, token: self::publicToken(), createdBy: $vendorId, note: $note === '' ? null : $note);
        $order->markPaid($now);

        return $order;
    }

    /** Unguessable: order status and receipt pages are public to whoever has the link. */
    public static function publicToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    public function subtotal(): Money
    {
        $total = new Money(0, $this->currency);
        foreach ($this->lines as $line) {
            $total = $total->plus($line->total());
        }

        return $total;
    }

    public function total(): Money
    {
        return $this->deliveryFee === null ? $this->subtotal() : $this->subtotal()->plus($this->deliveryFee);
    }

    /** The VAT included in the total (prices and delivery fee are tax-inclusive). */
    public function tax(): Money
    {
        $amount = 0;
        foreach ($this->lines as $line) {
            $amount += $line->tax()->amount;
        }
        if ($this->deliveryFee !== null) {
            $amount += Rate::vatIncluded($this->deliveryFee->amount, $this->deliveryTaxBp);
        }

        return new Money($amount, $this->currency);
    }

    public function units(): int
    {
        return array_sum(array_map(static fn (OrderLine $l): int => $l->quantity, $this->lines));
    }

    /** Inventory holds the units until `$expiresAt` (an earlier deadline of the order stays). */
    public function stockHeld(\DateTimeImmutable $expiresAt): void
    {
        if ($this->status === OrderStatus::PLACED) {
            $this->status = OrderStatus::AWAITING_PAYMENT;
            $this->expiresAt = $this->expiresAt === null || $expiresAt < $this->expiresAt ? $expiresAt : $this->expiresAt;
        }
    }

    /** @param list<array<string, mixed>> $shortages */
    public function stockRefused(array $shortages): void
    {
        if ($this->status === OrderStatus::PLACED) {
            [$this->status, $this->shortages, $this->closedReason] = [OrderStatus::OUT_OF_STOCK, $shortages, 'out_of_stock'];
        }
    }

    /** The customer pays by transfer: the units wait longer. True when the deadline moved. */
    public function extendHold(\DateTimeImmutable $until): bool
    {
        if ($this->status !== OrderStatus::AWAITING_PAYMENT || ($this->expiresAt !== null && $this->expiresAt >= $until)) {
            return false;
        }
        $this->expiresAt = $until;
        $this->record(new SalesEvent(SalesEvent::ORDER_HOLD_EXTENDED, $this->id, $this->shopId, ['expires_at' => $until->format(\DATE_ATOM)], $this->version + 1));

        return true;
    }

    public function canPay(\DateTimeImmutable $now): bool
    {
        return $this->status === OrderStatus::AWAITING_PAYMENT && !$this->isOverdue($now);
    }

    public function isOverdue(\DateTimeImmutable $now): bool
    {
        return $this->status->open() && $this->expiresAt !== null && $now >= $this->expiresAt;
    }

    /**
     * Money received. A paid order always becomes a sale, even if it expired or was cancelled in the meantime (the customer paid:
     * the owner sees it and decides, e.g. a refund).
     */
    public function markPaid(\DateTimeImmutable $now): void
    {
        if ($this->status === OrderStatus::PAID) {
            throw new InvalidOrderState('the order is already paid');
        }
        if ($this->status === OrderStatus::OUT_OF_STOCK) {
            throw new InvalidOrderState('the order was refused: out of stock');
        }
        [$this->status, $this->paidAt, $this->closedReason] = [OrderStatus::PAID, $now, null];
        $this->record(new SalesEvent(SalesEvent::ORDER_PAID, $this->id, $this->shopId, [
            'number' => $this->number,
            'channel' => $this->channel->value,
            'customer_id' => $this->buyer->customerId,
            'total' => $this->total()->toArray(),
            'lines' => array_map(static fn (OrderLine $l): array => $l->asEvent(), $this->lines),
        ], $this->version + 1));
    }

    /** Who delivers and what they are paid, before the courier's link exists. */
    public function assignCourier(string $phone, int $fee): void
    {
        if (!$this->payOnDelivery) {
            throw new SalesError('only an order paid on delivery has a courier', 'COURIER_NOT_APPLICABLE');
        }
        if (!$this->status->open()) {
            throw new InvalidOrderState("a {$this->status->value} order has no courier to change");
        }
        if ($fee < 0 || $fee > $this->total()->amount) {
            throw new SalesError("the courier's amount cannot exceed the order total", 'INVALID_COURIER_FEE');
        }
        [$this->courierPhone, $this->courierFee] = [$phone, $fee];
    }

    /**
     * The shop gave the carrier's tracking code (the customer is emailed). False when nothing changed, so a second click does not
     * send the same email again.
     */
    public function ship(string $carrier, string $trackingCode, ?string $trackingUrl, \DateTimeImmutable $now): bool
    {
        if ($this->status !== OrderStatus::PAID) {
            throw new InvalidOrderState('only a paid order can be shipped');
        }
        if ($this->delivery === null) {
            throw new SalesError('this order is not delivered', 'NOT_DELIVERED');
        }
        $carrier = mb_substr(trim($carrier), 0, 60);
        $code = mb_substr(trim($trackingCode), 0, 80);
        $url = trim((string) $trackingUrl);
        $url = $url === '' ? null : $url;
        if ($carrier === '' || $code === '') {
            throw new SalesError('give the carrier and the tracking code', 'TRACKING_REQUIRED');
        }
        if ($url !== null && (!str_starts_with($url, 'https://') || mb_strlen($url) > 300 || str_contains($url, ' '))) {
            throw new SalesError('the tracking link must be an https address', 'INVALID_TRACKING_URL');
        }
        if ([$carrier, $code, $url] === [$this->carrier, $this->trackingCode, $this->trackingUrl]) {
            return false;
        }
        [$this->carrier, $this->trackingCode, $this->trackingUrl, $this->shippedAt] = [$carrier, $code, $url, $now];
        $this->record(new SalesEvent(SalesEvent::ORDER_SHIPPED, $this->id, $this->shopId, [
            'number' => $this->number, 'carrier' => $carrier, 'tracking_code' => $code, 'tracking_url' => $url,
        ], $this->version + 1));

        return true;
    }

    /** The courier handed the order over. Only a paid order is delivered (cash is recorded as a payment first). False when already marked. */
    public function deliver(\DateTimeImmutable $now): bool
    {
        if (!$this->payOnDelivery) {
            throw new SalesError('only an order paid on delivery has a courier', 'COURIER_NOT_APPLICABLE');
        }
        if ($this->status !== OrderStatus::PAID) {
            throw new InvalidOrderState('the order must be paid before it is delivered');
        }
        if ($this->deliveredAt !== null) {
            return false;
        }
        $this->deliveredAt = $now;

        return true;
    }

    public function courierLinkReady(): bool
    {
        return $this->courierToken !== null && $this->courierPhone !== null && $this->courierFee !== null;
    }

    /** The shop paid the courier (the customer's payment must have arrived). */
    public function settleCourier(\DateTimeImmutable $now): void
    {
        if ($this->status !== OrderStatus::PAID) {
            throw new InvalidOrderState('the courier is paid once the customer has paid');
        }
        if ($this->courierFee === null || $this->courierPhone === null) {
            throw new SalesError('this order has no courier amount', 'COURIER_NOT_APPLICABLE');
        }
        if ($this->courierSettledAt !== null) {
            throw new InvalidOrderState('the courier was already paid');
        }
        $this->courierSettledAt = $now;
    }

    public function cancel(string $reason = 'cancelled'): void
    {
        if (!$this->status->open()) {
            throw new InvalidOrderState("a {$this->status->value} order cannot be cancelled");
        }
        $this->close(OrderStatus::CANCELLED, $reason);
    }

    public function expire(\DateTimeImmutable $now): void
    {
        if (!$this->isOverdue($now)) {
            throw new InvalidOrderState('the order is not overdue');
        }
        $this->close(OrderStatus::EXPIRED, 'expired');
    }

    private function close(OrderStatus $status, string $reason): void
    {
        [$this->status, $this->closedReason] = [$status, mb_substr($reason, 0, 200)];
        $this->record(new SalesEvent(SalesEvent::ORDER_CANCELLED, $this->id, $this->shopId, [
            'number' => $this->number,
            'reason' => $this->closedReason,
            'lines' => array_map(static fn (OrderLine $l): array => $l->asEvent(), $this->lines),
        ], $this->version + 1));
    }

    /** @param list<OrderLine> $lines */
    private static function checkLines(array $lines, Currency $currency): void
    {
        if (count($lines) < 1 || count($lines) > self::MAX_LINES) {
            throw new SalesError('an order has 1 to 50 lines', 'LINES_REQUIRED');
        }
        $seen = [];
        foreach ($lines as $line) {
            if ($line->quantity < 1 || $line->quantity > self::MAX_QUANTITY) {
                throw new SalesError('quantities go from 1 to 999', 'INVALID_QUANTITY');
            }
            if ($line->unitPrice->currency !== $currency) {
                throw new SalesError('every line is priced in the shop currency', 'INVALID_PRICE');
            }
            $seen[$line->variantId] = true;
        }
        if (count($seen) !== count($lines)) {
            throw new SalesError('one line per product', 'DUPLICATE_LINE');
        }
    }
}
