<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** A paid order and its receipt: numbered per shop and year (2026-000042), shareable by link. */
final class Sale extends AggregateRoot
{
    /** @param list<OrderLine> $lines */
    public function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $orderId,
        public readonly string $orderNumber,
        public readonly string $receiptNumber,
        public readonly Channel $channel,
        public readonly Buyer $buyer,
        public readonly array $lines,
        public readonly Money $total,
        public readonly PaymentMethod $paymentMethod,
        public readonly \DateTimeImmutable $paidAt,
        public readonly ?string $campaignId = null,
        public readonly ?string $soldBy = null,
        public readonly string $token = '',
        public readonly ?Money $deliveryFee = null,
        public readonly DeliveryOption $deliveryOption = DeliveryOption::STANDARD,
        public readonly int $deliveryTaxBp = 0,
        public int $version = 1,
    ) {
    }

    public static function of(Order $order, Payment $payment, string $receiptNumber): self
    {
        if ($order->status !== OrderStatus::PAID || $order->paidAt === null) {
            throw new InvalidOrderState('only a paid order makes a sale');
        }
        $sale = new self(
            Ids::new(), $order->shopId, $order->id, $order->number, $receiptNumber, $order->channel, $order->buyer, $order->lines, $order->total(),
            $payment->method, $order->paidAt, $order->campaignId, $order->createdBy, Order::publicToken(), $order->deliveryFee, $order->deliveryOption, $order->deliveryTaxBp,
        );
        $sale->record(new SalesEvent(SalesEvent::SALE_COMPLETED, $sale->id, $sale->shopId, [
            'order_id' => $order->id,
            'receipt_number' => $receiptNumber,
            'channel' => $order->channel->value,
            'customer_id' => $order->buyer->customerId,
            'campaign_id' => $order->campaignId,
            'payment_method' => $payment->method->value,
            'total' => $sale->total->toArray(),
            'lines' => array_map(static fn (OrderLine $l): array => [
                'variant_id' => $l->variantId, 'product_id' => $l->productId, 'quantity' => $l->quantity, 'unit_price' => $l->unitPrice->toArray(),
            ], $order->lines),
        ]));

        return $sale;
    }

    /** The VAT included in the total. */
    public function tax(): Money
    {
        $amount = 0;
        foreach ($this->lines as $line) {
            $amount += $line->tax()->amount;
        }
        if ($this->deliveryFee !== null) {
            $amount += Rate::vatIncluded($this->deliveryFee->amount, $this->deliveryTaxBp);
        }

        return new Money($amount, $this->total->currency);
    }
}
