<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\Catalog;
use Gnango\Sales\Application\OrderView;
use Gnango\Sales\Application\Storefront;
use Gnango\Sales\Application\StorefrontVariant;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\Expense;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentStatus;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\Promo;
use Gnango\Sales\Domain\Rate;
use Gnango\Sales\Domain\Review;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

/** The JSON of every sales response, in the shape of the Python service's OpenAPI contract. */
final class Render
{
    /** Pydantic's way: UTC, microseconds only when there are some, a `Z`. */
    public static function time(?\DateTimeImmutable $time): ?string
    {
        if ($time === null) {
            return null;
        }
        $utc = $time->setTimezone(new \DateTimeZone('UTC'));

        return $utc->format($utc->format('u') === '000000' ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i:s.u').'Z';
    }

    /** @return ?array{amount: int, currency: string} */
    public static function money(?Money $money): ?array
    {
        return $money?->toArray();
    }

    /** @return array<string, mixed> */
    public static function customer(Customer $c): array
    {
        return [
            'id' => $c->id,
            'phone' => $c->phone,
            'name' => $c->name,
            'email' => $c->email,
            'country' => $c->country,
            'city' => $c->city,
            'socials' => (object) array_replace(['facebook' => null, 'instagram' => null, 'whatsapp' => null, 'tiktok' => null], $c->socials),
            'notes' => $c->notes,
            'whatsapp_consent' => $c->consent->value,
            'whatsapp_consent_at' => self::time($c->consentAt),
            'whatsapp_consent_source' => $c->consentSource?->value,
            'created_at' => self::time($c->createdAt),
            'orders_count' => $c->ordersCount,
            'total_spent' => self::money($c->totalSpent),
            'first_purchase_at' => self::time($c->firstPurchaseAt),
            'last_purchase_at' => self::time($c->lastPurchaseAt),
            'version' => $c->version,
        ];
    }

    /** @return array<string, mixed> */
    public static function adminCustomer(Customer $c, string $shopName): array
    {
        return self::customer($c) + ['shop_id' => $c->shopId, 'shop_name' => $shopName, 'person_id' => $c->personId()];
    }

    /** @return array<string, mixed> */
    public static function line(OrderLine $l): array
    {
        return [
            'variant_id' => $l->variantId,
            'product_id' => $l->productId,
            'label' => $l->label,
            'quantity' => $l->quantity,
            'unit_price' => $l->unitPrice->toArray(),
            'total' => $l->total()->toArray(),
            'image' => $l->image,
            'tax_rate' => Rate::format($l->taxBp),
            'tax' => $l->taxBp !== 0 ? $l->tax()->toArray() : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function buyer(Buyer $b, bool $public = false): array
    {
        return [
            'customer_id' => $b->customerId,
            'name' => $b->name,
            'phone' => $public ? Phone::mask($b->phone) : $b->phone,
            'social_handle' => $public ? null : $b->socialHandle,
            'email' => $public ? null : $b->email,
        ];
    }

    /** @return ?array<string, string|null> */
    public static function delivery(?DeliveryAddress $d): ?array
    {
        return $d?->toArray();
    }

    /** @return array<string, mixed> */
    public static function payment(Payment $p): array
    {
        return [
            'id' => $p->id,
            'order_id' => $p->orderId,
            'method' => $p->method->value,
            'status' => $p->status->value,
            'amount' => $p->amount->toArray(),
            'created_at' => self::time($p->createdAt),
            'confirmed_at' => self::time($p->confirmedAt),
            'checkout_url' => $p->status === PaymentStatus::PENDING ? $p->checkoutUrl : null,
            'failure_reason' => $p->failureReason,
        ];
    }

    /** @return array<string, mixed> */
    public static function sale(Sale $s, bool $public = false): array
    {
        return [
            'id' => $s->id,
            'order_id' => $s->orderId,
            'order_number' => $s->orderNumber,
            'receipt_number' => $s->receiptNumber,
            'receipt_token' => $s->token,
            'channel' => $s->channel->value,
            'buyer' => self::buyer($s->buyer, $public),
            'lines' => array_map(self::line(...), $s->lines),
            'delivery_fee' => self::money($s->deliveryFee),
            'tax' => $s->tax()->amount !== 0 ? $s->tax()->toArray() : null,
            'delivery_option' => $s->deliveryOption->value,
            'total' => $s->total->toArray(),
            'payment_method' => $s->paymentMethod->value,
            'paid_at' => self::time($s->paidAt),
            'campaign_id' => $public ? null : $s->campaignId,
            'sold_by' => $public ? null : $s->soldBy,
        ];
    }

    /** @return array<string, mixed> */
    public static function order(Order $o): array
    {
        return [
            'id' => $o->id,
            'number' => $o->number,
            'status' => $o->status->value,
            'channel' => $o->channel->value,
            'buyer' => self::buyer($o->buyer),
            'lines' => array_map(self::line(...), $o->lines),
            'subtotal' => $o->subtotal()->toArray(),
            'delivery_fee' => self::money($o->deliveryFee),
            'tax' => $o->tax()->amount !== 0 ? $o->tax()->toArray() : null,
            'delivery_option' => $o->deliveryOption->value,
            'total' => $o->total()->toArray(),
            'units' => $o->units(),
            'created_at' => self::time($o->createdAt),
            'expires_at' => self::time($o->expiresAt),
            'paid_at' => self::time($o->paidAt),
            'campaign_id' => $o->campaignId,
            'created_by' => $o->createdBy,
            'note' => $o->note,
            'closed_reason' => $o->closedReason,
            'shortages' => $o->shortages,
            'delivery' => self::delivery($o->delivery),
            'pay_on_delivery' => $o->payOnDelivery,
            'carrier' => $o->carrier,
            'tracking_code' => $o->trackingCode,
            'tracking_url' => $o->trackingUrl,
            'shipped_at' => self::time($o->shippedAt),
            'delivered_at' => self::time($o->deliveredAt),
            'version' => $o->version,
        ];
    }

    /** @return array<string, mixed> */
    public static function orderDetail(OrderView $v): array
    {
        $o = $v->order;

        return self::order($o) + [
            'payments' => array_map(self::payment(...), $v->payments),
            'sale' => $v->sale === null ? null : self::sale($v->sale),
            'courier_token' => $o->courierLinkReady() ? $o->courierToken : null,
            'courier_phone' => $o->courierPhone,
            'courier_fee' => $o->courierFee === null ? null : (new Money($o->courierFee, $o->currency))->toArray(),
            'courier_settled_at' => self::time($o->courierSettledAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function shopCheckout(Order $o): array
    {
        return self::order($o) + ['token' => $o->token, 'courier_token' => $o->courierLinkReady() ? $o->courierToken : null];
    }

    /** @return array<string, mixed> */
    public static function shop(ShopProfile $s): array
    {
        return ['id' => $s->shopId, 'name' => $s->name, 'currency' => $s->currency?->value, 'country' => $s->country, 'logo' => $s->logo];
    }

    /** @return ?array<string, mixed> */
    public static function promo(?Promo $p): ?array
    {
        return $p === null ? null : ['percent' => $p->percent, 'label' => $p->label, 'ends_at' => self::time($p->endsAt)];
    }

    /** @return array<string, mixed> */
    public static function variant(StorefrontVariant $v): array
    {
        return ['variant_id' => $v->variantId, 'label' => $v->label, 'price' => self::money($v->price), 'compare_at' => self::money($v->compareAt), 'available' => $v->available];
    }

    /**
     * @param list<PaymentMethod> $methods
     *
     * @return array<string, mixed> the fees and options the public pages share
     */
    private static function terms(ShopProfile $shop, array $methods): array
    {
        $fee = static fn (?int $amount): ?array => $amount !== null && $amount !== 0 && $shop->currency !== null ? (new Money($amount, $shop->currency))->toArray() : null;

        return [
            'delivery_fee' => $fee($shop->deliveryFee),
            'free_delivery_from' => $fee($shop->freeDeliveryFrom),
            'express_fee' => $fee($shop->expressFee),
            'pay_on_delivery' => $shop->offersPayOnDelivery() && in_array(PaymentMethod::SPI, $methods, true),
            'collects_email' => $shop->collectsEmail(),
        ];
    }

    /** @return array<string, mixed> */
    public static function storefront(Storefront $s): array
    {
        $p = $s->product;

        return [
            'shop' => self::shop($s->shop),
            'product_id' => $p->productId,
            'name' => $p->name,
            'description' => $p->description,
            'brand' => $p->brand,
            'images' => array_slice($p->images, 0, 4),
            'video' => $p->video,
            'sale' => self::promo($s->sale),
            'variants' => array_map(self::variant(...), $s->variants),
            'methods' => array_map(static fn (PaymentMethod $m): string => $m->value, $s->methods),
            'max_quantity' => $s->maxQuantity,
        ] + self::terms($s->shop, $s->methods);
    }

    /** @return array<string, mixed> */
    public static function catalog(Catalog $c): array
    {
        $items = [];
        foreach ($c->items as $i) {
            $prices = [];
            foreach ($i->variants as $v) {
                if ($v->price !== null) {
                    $prices[$v->price->amount] = true;
                }
            }
            $items[] = [
                'product_id' => $i->product->productId,
                'name' => $i->product->name,
                'brand' => $i->product->brand,
                'image' => $i->product->images[0] ?? null,
                'price_from' => self::money($i->priceFrom),
                'several_prices' => count($prices) > 1,
                'sale' => self::promo($i->sale),
                'available' => $i->available,
                'category_id' => $i->category?->categoryId,
                'rating' => $i->reviews['average'] ?? null,
                'review_count' => $i->reviews['count'] ?? 0,
                'variants' => array_map(self::variant(...), $i->variants),
            ];
        }

        return [
            'rating' => $c->reviews['average'] ?? null,
            'review_count' => $c->reviews['count'] ?? 0,
            'shop' => self::shop($c->shop),
            'items' => $items,
            'categories' => array_map(static fn ($x): array => ['id' => $x->categoryId, 'name' => $x->name, 'parent_id' => $x->parentId], $c->categories),
            'methods' => array_map(static fn (PaymentMethod $m): string => $m->value, $c->methods),
            'max_units' => 20,
        ] + self::terms($c->shop, $c->methods);
    }

    /** @return array<string, mixed> */
    public static function publicOrder(OrderView $v, \DateTimeImmutable $now): array
    {
        $o = $v->order;
        $last = $v->payments === [] ? null : $v->payments[array_key_last($v->payments)];

        return [
            'token' => $o->token,
            'number' => $o->number,
            'status' => $o->status->value,
            'channel' => $o->channel->value,
            'shop' => self::shop($v->shop),
            'buyer_name' => $o->buyer->name,
            'lines' => array_map(self::line(...), $o->lines),
            'delivery_fee' => self::money($o->deliveryFee),
            'tax' => $o->tax()->amount !== 0 ? $o->tax()->toArray() : null,
            'delivery_option' => $o->deliveryOption->value,
            'pay_on_delivery' => $o->payOnDelivery,
            'carrier' => $o->carrier,
            'tracking_code' => $o->trackingCode,
            'tracking_url' => $o->trackingUrl,
            'shipped_at' => self::time($o->shippedAt),
            'delivered_at' => self::time($o->deliveredAt),
            'total' => $o->total()->toArray(),
            'expires_at' => self::time($o->expiresAt),
            'seconds_left' => $o->expiresAt !== null && $o->canPay($now) ? max(0, $o->expiresAt->getTimestamp() - $now->getTimestamp()) : null,
            'shortages' => $o->shortages,
            'delivery' => self::delivery($o->delivery),
            'methods' => array_map(static fn (PaymentMethod $m): string => $m->value, $v->methods),
            'payment' => $last === null ? null : self::payment($last),
            'manual_details' => self::manualDetails($v),
            'receipt_token' => $v->sale?->token,
        ];
    }

    /** @return ?array<string, mixed> */
    private static function manualDetails(OrderView $v): ?array
    {
        $last = $v->payments === [] ? null : $v->payments[array_key_last($v->payments)];
        if ($last === null || $last->status !== PaymentStatus::PENDING || !$last->method->manual()) {
            return null;
        }
        $d = $v->shop->manualPayments;
        if ($last->method === PaymentMethod::PAYPAL) {
            return ['reference' => $v->order->number, 'paypal' => $d['paypal'] ?? null, 'holder' => null, 'account' => null, 'bic' => null, 'bank_name' => null];
        }
        $bank = is_array($d['bank'] ?? null) ? $d['bank'] : [];

        return ['reference' => $v->order->number, 'paypal' => null, 'holder' => $bank['holder'] ?? null, 'account' => $bank['account'] ?? null, 'bic' => $bank['bic'] ?? null, 'bank_name' => $bank['name'] ?? null];
    }

    /** @return array<string, mixed> */
    public static function courier(OrderView $v, \DateTimeImmutable $now): array
    {
        $o = $v->order;
        $confirmed = null;
        foreach ($v->payments as $p) {
            if ($p->status === PaymentStatus::CONFIRMED) {
                $confirmed = $p->method->value;
                break;
            }
        }

        return [
            'number' => $o->number,
            'status' => $o->status->value,
            'shop_name' => $v->shop->name,
            'customer_name' => $o->buyer->name,
            'customer_phone' => $o->buyer->phone,
            'delivery' => self::delivery($o->delivery),
            'lines' => array_map(self::line(...), $o->lines),
            'delivery_fee' => self::money($o->deliveryFee),
            'delivery_option' => $o->deliveryOption->value,
            'tax' => $o->tax()->amount !== 0 ? $o->tax()->toArray() : null,
            'total' => $o->total()->toArray(),
            'note' => $o->note,
            'can_pay' => $o->canPay($now),
            'paid_at' => self::time($o->paidAt),
            'delivered_at' => self::time($o->deliveredAt),
            'payment_method' => $confirmed,
        ];
    }

    /** @return array<string, mixed> */
    public static function review(Review $r): array
    {
        return ['id' => $r->id, 'author' => $r->author, 'rating' => $r->rating, 'comment' => $r->comment, 'created_at' => self::time($r->createdAt)];
    }

    /** @return array<string, mixed> */
    public static function expense(Expense $e): array
    {
        return ['id' => $e->id, 'spent_on' => $e->spentOn->format('Y-m-d'), 'category' => $e->category->value, 'label' => $e->label, 'amount' => $e->amount->toArray()];
    }
}
