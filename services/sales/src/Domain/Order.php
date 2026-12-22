<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/**
 * A sale. created -> paid -> shipped, and paid or shipped -> refunded. Lines keep the price, VAT and label of
 * the moment: a later price change never rewrites a past order.
 */
final class Order extends AggregateRoot
{
    public const MAX_LINES = 50;
    public const MAX_QUANTITY = 999;

    /** @param list<OrderLine> $lines */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $number,
        public readonly string $token,
        public readonly Channel $channel,
        public readonly Buyer $buyer,
        public readonly array $lines,
        public readonly Currency $currency,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?string $createdBy,
        public readonly ?string $customerId,
        public readonly ?string $note,
        public readonly ?DeliveryAddress $delivery,
        public readonly ?Money $deliveryFee,
        public readonly DeliveryOption $deliveryOption,
        public readonly int $deliveryTaxBp,
        private OrderStatus $status,
        private ?PaymentMethod $method,
        private ?string $receiptNumber,
        private ?\DateTimeImmutable $paidAt,
        private ?string $carrier,
        private ?string $trackingCode,
        private ?string $trackingUrl,
        private ?\DateTimeImmutable $shippedAt,
        private ?\DateTimeImmutable $refundedAt,
        private ?string $refundReason,
        private int $version,
    ) {
    }

    /** @param list<OrderLine> $lines */
    public static function create(
        string $shopId,
        string $number,
        Channel $channel,
        Buyer $buyer,
        array $lines,
        Currency $currency,
        \DateTimeImmutable $now,
        ?string $createdBy = null,
        ?string $note = null,
        ?DeliveryAddress $delivery = null,
        ?Money $deliveryFee = null,
        DeliveryOption $deliveryOption = DeliveryOption::STANDARD,
        int $deliveryTaxBp = 0,
        ?string $customerId = null,
    ): self {
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw new InvalidValue('an order has 1 to '.self::MAX_LINES.' lines', 'lines');
        }
        $variants = array_map(static fn (OrderLine $l): string => $l->variantId, $lines);
        if (count($variants) !== count(array_unique($variants))) {
            throw new InvalidValue('a variant appears twice: add up its quantity', 'lines');
        }
        foreach ($lines as $line) {
            if ($line->quantity < 1 || $line->quantity > self::MAX_QUANTITY) {
                throw new InvalidValue('a quantity is between 1 and '.self::MAX_QUANTITY, 'quantity');
            }
            if ($line->unitPrice->currency !== $currency) {
                throw new InvalidValue('every line is priced in the shop currency', 'lines');
            }
        }
        if ($deliveryFee !== null && $deliveryFee->currency !== $currency) {
            throw new InvalidValue('the delivery fee is in the shop currency', 'delivery_fee');
        }
        $note = $note === null ? null : mb_substr(trim($note), 0, 500);
        $order = new self(
            Ids::new(), $shopId, $number, rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '='), $channel, $buyer, $lines, $currency, $now,
            $createdBy, $customerId, $note === '' ? null : $note, $delivery, $deliveryFee, $deliveryOption, $deliveryTaxBp,
            OrderStatus::CREATED, null, null, null, null, null, null, null, null, null, 1,
        );
        $total = $order->total();
        $order->record(new OrderCreated($order->id, $shopId, $number, $channel->value, $total->amount, $currency->value));

        return $order;
    }

    /**
     * Rebuilds a stored order: no validation and no event.
     *
     * @param list<OrderLine> $lines
     */
    public static function restore(
        string $id,
        string $shopId,
        string $number,
        string $token,
        Channel $channel,
        Buyer $buyer,
        array $lines,
        Currency $currency,
        \DateTimeImmutable $createdAt,
        ?string $createdBy,
        ?string $customerId,
        ?string $note,
        ?DeliveryAddress $delivery,
        ?Money $deliveryFee,
        DeliveryOption $deliveryOption,
        int $deliveryTaxBp,
        OrderStatus $status,
        ?PaymentMethod $method,
        ?string $receiptNumber,
        ?\DateTimeImmutable $paidAt,
        ?string $carrier,
        ?string $trackingCode,
        ?string $trackingUrl,
        ?\DateTimeImmutable $shippedAt,
        ?\DateTimeImmutable $refundedAt,
        ?string $refundReason,
        int $version,
    ): self {
        return new self(
            $id, $shopId, $number, $token, $channel, $buyer, $lines, $currency, $createdAt, $createdBy, $customerId, $note, $delivery, $deliveryFee,
            $deliveryOption, $deliveryTaxBp, $status, $method, $receiptNumber, $paidAt, $carrier, $trackingCode, $trackingUrl,
            $shippedAt, $refundedAt, $refundReason, $version,
        );
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function method(): ?PaymentMethod
    {
        return $this->method;
    }

    public function receiptNumber(): ?string
    {
        return $this->receiptNumber;
    }

    public function paidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function carrier(): ?string
    {
        return $this->carrier;
    }

    public function trackingCode(): ?string
    {
        return $this->trackingCode;
    }

    public function trackingUrl(): ?string
    {
        return $this->trackingUrl;
    }

    public function shippedAt(): ?\DateTimeImmutable
    {
        return $this->shippedAt;
    }

    public function refundedAt(): ?\DateTimeImmutable
    {
        return $this->refundedAt;
    }

    public function refundReason(): ?string
    {
        return $this->refundReason;
    }

    public function version(): int
    {
        return $this->version;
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
        $tax = new Money(0, $this->currency);
        foreach ($this->lines as $line) {
            $tax = $tax->plus($line->tax());
        }

        return $this->deliveryFee === null ? $tax : $tax->plus(OrderLine::vatIncluded($this->deliveryFee, $this->deliveryTaxBp));
    }

    public function units(): int
    {
        return array_sum(array_map(static fn (OrderLine $l): int => $l->quantity, $this->lines));
    }

    /** The customer chose how to pay (before the money arrives). */
    public function chooseMethod(PaymentMethod $method): void
    {
        $this->mustBe([OrderStatus::CREATED], 'a paid order has its payment already');
        $this->method = $method;
        ++$this->version;
    }

    /** Money received: the order becomes a sale with a numbered receipt, and the stock can go out. */
    public function markPaid(PaymentMethod $method, string $receiptNumber, \DateTimeImmutable $now): void
    {
        $this->mustBe([OrderStatus::CREATED], 'the order is already paid');
        $this->status = OrderStatus::PAID;
        $this->method = $method;
        $this->receiptNumber = $receiptNumber;
        $this->paidAt = $now;
        ++$this->version;
        $total = $this->total();
        $this->record(new OrderPaid(
            $this->id,
            $this->shopId,
            $this->number,
            $this->channel->value,
            $total->amount,
            $this->currency->value,
            $method->value,
            $receiptNumber,
            array_map(static fn (OrderLine $l): array => ['variant_id' => $l->variantId, 'sku' => $l->sku, 'quantity' => $l->quantity], $this->lines),
        ));
    }

    /** The shop handed the order to a carrier. Returns false when nothing changed (a second click). */
    public function ship(string $carrier, string $trackingCode, ?string $trackingUrl, \DateTimeImmutable $now): bool
    {
        if ($this->status === OrderStatus::SHIPPED) {
            $same = [trim($carrier), trim($trackingCode), $trackingUrl === null || trim($trackingUrl) === '' ? null : trim($trackingUrl)] === [$this->carrier, $this->trackingCode, $this->trackingUrl];
            if ($same) {
                return false;
            }
        }
        $this->mustBe([OrderStatus::PAID, OrderStatus::SHIPPED], 'only a paid order can be shipped');
        if ($this->delivery === null) {
            throw new InvalidValue('this order is not delivered', 'delivery');
        }
        $carrier = mb_substr(trim($carrier), 0, 60);
        $trackingCode = mb_substr(trim($trackingCode), 0, 80);
        $url = $trackingUrl === null || trim($trackingUrl) === '' ? null : trim($trackingUrl);
        if ($carrier === '' || $trackingCode === '') {
            throw new InvalidValue('give the carrier and the tracking code', 'carrier');
        }
        if ($url !== null && (!str_starts_with($url, 'https://') || mb_strlen($url) > 300 || str_contains($url, ' '))) {
            throw new InvalidValue('the tracking link must be an https address', 'tracking_url');
        }
        $this->status = OrderStatus::SHIPPED;
        [$this->carrier, $this->trackingCode, $this->trackingUrl, $this->shippedAt] = [$carrier, $trackingCode, $url, $now];
        ++$this->version;
        $this->record(new OrderShipped($this->id, $this->shopId, $this->number, $carrier, $trackingCode, $url));

        return true;
    }

    /** The sale is undone (returned goods, a mistake): the quantities come back to the stock. */
    public function refund(string $reason, \DateTimeImmutable $now): void
    {
        $this->mustBe([OrderStatus::PAID, OrderStatus::SHIPPED], 'only a paid or shipped order can be refunded');
        $reason = mb_substr(trim($reason), 0, 200);
        if ($reason === '') {
            throw new InvalidValue('give the reason of the refund', 'reason');
        }
        $this->status = OrderStatus::REFUNDED;
        $this->refundedAt = $now;
        $this->refundReason = $reason;
        ++$this->version;
        $total = $this->total();
        $this->record(new OrderRefunded(
            $this->id,
            $this->shopId,
            $this->number,
            $total->amount,
            $this->currency->value,
            $reason,
            array_map(static fn (OrderLine $l): array => ['variant_id' => $l->variantId, 'sku' => $l->sku, 'quantity' => $l->quantity], $this->lines),
        ));
    }

    /** @param list<OrderStatus> $allowed */
    private function mustBe(array $allowed, string $message): void
    {
        if (!in_array($this->status, $allowed, true)) {
            throw new InvalidOrderState("{$message} (the order is {$this->status->value})");
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'token' => $this->token,
            'status' => $this->status->value,
            'channel' => $this->channel->value,
            'customer_id' => $this->customerId,
            'buyer' => $this->buyer->toArray(),
            'lines' => array_map(static fn (OrderLine $l): array => $l->toArray(), $this->lines),
            'subtotal' => $this->subtotal()->toArray(),
            'delivery' => $this->delivery?->toArray(),
            'delivery_option' => $this->delivery === null ? null : $this->deliveryOption->value,
            'delivery_fee' => $this->deliveryFee?->toArray(),
            'tax' => $this->tax()->toArray(),
            'total' => $this->total()->toArray(),
            'note' => $this->note,
            'payment_method' => $this->method?->value,
            'receipt_number' => $this->receiptNumber,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'paid_at' => $this->paidAt?->format(\DATE_ATOM),
            'shipped_at' => $this->shippedAt?->format(\DATE_ATOM),
            'refunded_at' => $this->refundedAt?->format(\DATE_ATOM),
            'refund_reason' => $this->refundReason,
            'tracking' => $this->carrier === null ? null : ['carrier' => $this->carrier, 'code' => $this->trackingCode, 'url' => $this->trackingUrl],
            'version' => $this->version,
        ];
    }
}
