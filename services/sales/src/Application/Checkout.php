<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Application\Payments\PaymentMethods;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\ConsentSource;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\SalesError;
use Gnango\Sales\Domain\ShopProfile;

/**
 * Placing orders. Online (the public payment page): the customer gives their phone number, name and social account; inventory holds
 * the units (`sales.order.placed.v1`); the customer pays; the confirmed payment turns the order into a sale with a numbered receipt.
 * In the shop: a vendor records the sale with the customer's phone number, paid at once, or rings it up for the customer to pay online.
 */
final readonly class Checkout
{
    public const MAX_ONLINE_UNITS = 20; // per online order: a public page must not let anyone hold the whole stock

    public function __construct(
        private ShopRepository $shops,
        private ProductRepository $products,
        private CustomerRepository $customerRepository,
        private OrderRepository $orders,
        private SaleRepository $sales,
        private PaymentRepository $payments,
        private IdempotencyStore $idempotency,
        private Customers $customers,
        private Completion $completion,
        private PaymentMethods $methods,
        private Numbers $numbers,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * An online order from the public page.
     *
     * With an idempotency key a replay returns the first order.
     *
     * @param list<array{variant_id: string, quantity: int}> $items
     *
     * @return array{0: Order, 1: bool} the order, and whether it is the answer of an earlier request
     */
    public function place(
        string $shopId,
        string $key,
        array $items,
        string $phone,
        string $name,
        Channel $channel,
        DeliveryAddress $delivery,
        ?string $socialHandle = null,
        ?string $campaignId = null,
        bool $whatsappConsent = false,
        DeliveryOption $deliveryOption = DeliveryOption::STANDARD,
        bool $payOnDelivery = false,
        ?string $email = null,
        string $language = 'fr',
    ): array {
        if ($channel === Channel::STORE) {
            throw new SalesError('online orders come from a channel, not the shop', 'INVALID_CHANNEL');
        }
        $wanted = [];
        foreach ($items as $item) {
            $wanted[$item['variant_id']] = ($wanted[$item['variant_id']] ?? 0) + $item['quantity']; // the same article twice: one line
        }
        if ($wanted === [] || min($wanted) < 1 || array_sum($wanted) > self::MAX_ONLINE_UNITS) {
            throw new SalesError('order 1 to '.self::MAX_ONLINE_UNITS.' units online', 'INVALID_QUANTITY', ['max' => self::MAX_ONLINE_UNITS]);
        }
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $key, $wanted, $phone, $name, $channel, $delivery, $socialHandle, $campaignId, $whatsappConsent, $deliveryOption, $payOnDelivery, $email, $language, $now): array {
            $first = $this->idempotency->find($shopId, 'sales.public.order', $key);
            if ($first !== null && ($known = $this->orders->get($shopId, (string) $first['order_id'])) !== null) {
                return [$known, true];
            }
            $shop = $this->shop($shopId);
            if ($this->methods->for($shop, $now) === []) {
                // no stock is held, and no customer data kept, for an order that could never be paid
                throw new PaymentUnavailable('this shop does not take online payments yet');
            }
            $this->checkPayOnDelivery($shop, $now, $payOnDelivery);
            $address = self::cleanEmail($email);
            if ($shop->collectsEmail() && $address === null) {
                throw new SalesError('give an email address for the order\'s emails', 'EMAIL_REQUIRED');
            }
            $lines = [];
            foreach ($wanted as $variantId => $quantity) {
                $lines[] = $this->line($this->products->byVariant($shopId, (string) $variantId), (string) $variantId, $quantity, $shop, null, $now);
            }
            $subtotal = self::subtotal($lines, $shop);
            $handle = self::handle($channel, $socialHandle);
            $customer = $this->customers->customerFor($shop, $phone, $name, $channel, $handle, $address, $delivery->country, $delivery->city);
            if ($whatsappConsent && $customer->agreeWhatsApp(ConsentSource::CHECKOUT, $now)) {
                $this->customerRepository->save($customer); // ticked on the payment page: their own act
                $this->events->publish($customer->pullEvents());
            }
            $order = Order::place(
                $shopId, $this->numbers->order($shopId), $channel, self::buyer($customer, $name, $channel, $handle, $address), $lines, $shop->currency ?? throw new NotFound('shop not found'), $now,
                campaignId: $campaignId, delivery: $delivery, deliveryFee: $shop->deliveryFeeFor($subtotal, $deliveryOption), deliveryOption: $deliveryOption,
                deliveryTaxBp: $shop->taxBp, payOnDelivery: $payOnDelivery, language: $language,
            );
            $this->orders->add($order);
            $this->events->publish($order->pullEvents());
            $this->idempotency->remember($shopId, 'sales.public.order', $key, ['order_id' => $order->id], $now);

            return [$order, false];
        });
    }

    /**
     * A sale made in the shop (or an order taken by phone / WhatsApp and paid directly to the shop). With an idempotency key a replay
     * returns the first sale.
     *
     * @param list<ShopSaleLine> $lines
     *
     * @return array{0: Sale, 1: bool} the sale, and whether it is the answer of an earlier request
     */
    public function recordSale(Actor $actor, string $key, array $lines, string $phone, string $name, PaymentMethod $method, Channel $channel = Channel::STORE, ?string $socialHandle = null, ?string $note = null): array
    {
        $actor->require(Permission::SALE_CREATE);
        $shopId = $actor->shop();
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($shopId, function () use ($actor, $shopId, $key, $lines, $phone, $name, $method, $channel, $socialHandle, $note, $now): array {
            $first = $this->idempotency->find($shopId, 'sales.sale', $key);
            if ($first !== null) {
                // the sale of the first request: the order it made points to it
                $sale = $this->sales->get($shopId, (string) $first['sale_id']);
                if ($sale !== null) {
                    return [$sale, true];
                }
            }
            $shop = $this->shop($shopId);
            $orderLines = $this->shopLines($lines, $shop, $now);
            $handle = self::handle($channel, $socialHandle);
            $customer = $this->customers->customerFor($shop, $phone, $name, $channel, $handle);
            $order = Order::inShop($shopId, $this->numbers->order($shopId), $channel, self::buyer($customer, $name, $channel, $handle), $orderLines, $shop->currency ?? throw new NotFound('shop not found'), $now, $actor->userId, $note);
            $payment = Payment::inShop($order, $method, $now);
            $sale = $this->completion->complete($order, $payment, $now);
            $this->orders->add($order);
            $this->payments->add($payment);
            $this->idempotency->remember($shopId, 'sales.sale', $key, ['sale_id' => $sale->id], $now);

            return [$sale, false];
        });
    }

    /**
     * A vendor rings up products and quantities and the customer pays online (wallet, card, QR code): the units are held like an online
     * order. Paid -> a sale and the units leave the stock; the payment fails or the time runs out -> the hold is released.
     *
     * @param list<ShopSaleLine> $lines
     *
     * @return array{0: Order, 1: bool}
     */
    public function startShopCheckout(
        Actor $actor,
        string $key,
        array $lines,
        string $phone,
        string $name,
        Channel $channel = Channel::STORE,
        ?string $socialHandle = null,
        ?string $note = null,
        ?DeliveryAddress $delivery = null,
        DeliveryOption $deliveryOption = DeliveryOption::STANDARD,
        bool $payOnDelivery = false,
        ?string $courierPhone = null,
        ?int $courierFee = null,
        ?string $email = null,
        string $language = 'fr',
    ): array {
        $actor->require(Permission::SALE_CREATE);
        $shopId = $actor->shop();
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($shopId, function () use ($actor, $shopId, $key, $lines, $phone, $name, $channel, $socialHandle, $note, $delivery, $deliveryOption, $payOnDelivery, $courierPhone, $courierFee, $email, $language, $now): array {
            $first = $this->idempotency->find($shopId, 'sales.checkout', $key);
            if ($first !== null) {
                $order = $this->orders->get($shopId, (string) $first['order_id']);
                if ($order !== null) {
                    return [$order, true];
                }
            }
            $shop = $this->shop($shopId);
            if ($this->methods->for($shop, $now) === []) {
                throw new PaymentUnavailable('this shop does not take online payments yet');
            }
            $this->checkPayOnDelivery($shop, $now, $payOnDelivery);
            if ($payOnDelivery && ($courierPhone === null || $courierPhone === '' || $courierFee === null)) {
                throw new SalesError("give the courier's phone and amount before the link", 'COURIER_REQUIRED');
            }
            $orderLines = $this->shopLines($lines, $shop, $now);
            $address = self::cleanEmail($email);
            $handle = self::handle($channel, $socialHandle);
            $customer = $this->customers->customerFor($shop, $phone, $name, $channel, $handle, $address, $delivery?->country, $delivery?->city);
            $order = Order::place(
                $shopId, $this->numbers->order($shopId), $channel, self::buyer($customer, $name, $channel, $handle, $address), $orderLines, $shop->currency ?? throw new NotFound('shop not found'), $now,
                createdBy: $actor->userId, note: $note, delivery: $delivery, deliveryFee: $delivery !== null ? $shop->deliveryFeeFor(self::subtotal($orderLines, $shop), $deliveryOption) : null,
                deliveryOption: $deliveryOption, deliveryTaxBp: $shop->taxBp, payOnDelivery: $payOnDelivery,
                courierPhone: $courierPhone !== null && $courierPhone !== '' ? Phone::normalise($courierPhone, $shop->country) : null, courierFee: $payOnDelivery ? $courierFee : null, language: $language,
            );
            $this->orders->add($order);
            $this->events->publish($order->pullEvents());
            $this->idempotency->remember($shopId, 'sales.checkout', $key, ['order_id' => $order->id], $now);

            return [$order, false];
        });
    }

    private function shop(string $shopId): ShopProfile
    {
        $shop = $this->shops->get($shopId);
        if ($shop === null || !$shop->ready()) {
            throw new NotFound('shop not found');
        }

        return $shop;
    }

    /** Payment on delivery: where the shop offers it; the courier collects by SPI, so SPI must work. */
    private function checkPayOnDelivery(ShopProfile $shop, \DateTimeImmutable $now, bool $wanted): void
    {
        if ($wanted && (!$shop->offersPayOnDelivery() || !in_array(PaymentMethod::SPI, $this->methods->for($shop, $now), true))) {
            throw new SalesError('this shop does not offer payment on delivery', 'PAY_ON_DELIVERY_UNAVAILABLE');
        }
    }

    /**
     * @param list<ShopSaleLine> $lines
     *
     * @return list<OrderLine>
     */
    private function shopLines(array $lines, ShopProfile $shop, \DateTimeImmutable $now): array
    {
        return array_map(fn (ShopSaleLine $x): OrderLine => $this->line($this->products->byVariant($shop->shopId, $x->variantId), $x->variantId, $x->quantity, $shop, $x->unitPrice, $now), $lines);
    }

    private function line(?ProductRef $product, string $variantId, int $quantity, ShopProfile $shop, ?Money $price, \DateTimeImmutable $now): OrderLine
    {
        $variant = $product !== null && $product->active ? ($product->variants[$variantId] ?? null) : null;
        if ($product === null || $variant === null) {
            throw new SalesError('this product is not on sale', 'PRODUCT_UNAVAILABLE', ['variant_id' => $variantId]);
        }
        $unit = $price ?? $product->priceAt($variantId, $shop->currency, $now);
        if ($unit === null) {
            throw new SalesError('this product has no price in the shop currency', 'PRODUCT_UNAVAILABLE', ['variant_id' => $variantId]);
        }

        return new OrderLine($variantId, $product->productId, $product->title($variantId), $quantity, $unit, $product->taxBp ?? $shop->taxBp, $product->images[0] ?? null);
    }

    /** @param list<OrderLine> $lines */
    private static function subtotal(array $lines, ShopProfile $shop): Money
    {
        $total = new Money(0, $shop->currency ?? throw new NotFound('shop not found'));
        foreach ($lines as $line) {
            $total = $total->plus($line->total());
        }

        return $total;
    }

    /** Social orders keep the buyer's account: required on Facebook, Instagram and TikTok; on WhatsApp the phone number is the account. */
    private static function handle(Channel $channel, ?string $handle): ?string
    {
        $handle = Customer::cleanHandle($handle);
        if ($channel->social() && $channel !== Channel::WHATSAPP && $handle === null) {
            throw new SalesError("give the customer's {$channel->value} account", 'SOCIAL_ACCOUNT_REQUIRED', ['channel' => $channel->value]);
        }

        return $handle;
    }

    private static function buyer(Customer $customer, string $name, Channel $channel, ?string $handle, ?string $email = null): Buyer
    {
        if ($channel === Channel::WHATSAPP && $handle === null) {
            $handle = $customer->phone;
        }

        return new Buyer($customer->id, trim($name) !== '' ? trim($name) : $customer->name, $customer->phone, $handle, $email ?? $customer->email);
    }

    /** A usable address, lowercased; empty -> null. */
    public static function cleanEmail(?string $raw): ?string
    {
        $value = strtolower(trim((string) $raw));
        if ($value === '') {
            return null;
        }
        [$local, $domain] = array_pad(explode('@', $value, 2), 2, '');
        if ($local === '' || !str_contains($domain, '.') || mb_strlen($value) > 200 || str_contains($value, ' ')) {
            throw new SalesError('invalid email address', 'INVALID_EMAIL');
        }

        return $value;
    }
}
