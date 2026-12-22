<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\ConsentSource;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\PayerInfo;
use Gnango\Sales\Domain\Phone;

/** The shop's customer book. Orders feed it (a customer per phone number); the shop can also edit it. */
final readonly class Customers
{
    public function __construct(private CustomerRepository $customers, private EventBus $events, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** Inside a transaction of the shop: the customer behind an order's buyer, created on the first order, completed on the next ones. */
    public function forBuyer(string $shopId, Buyer $buyer, Channel $channel, ?DeliveryAddress $delivery = null): Customer
    {
        $customer = $this->customers->byPhone($shopId, $buyer->phone, lock: true);
        $email = $buyer->email === null ? null : strtolower($buyer->email);
        $other = $email === null ? null : $this->customers->byEmail($shopId, $email);
        if ($customer === null) {
            $handle = Customer::cleanHandle($buyer->handle);
            $socials = $handle !== null && $channel->social() ? [$channel->value => $handle] : [];
            $customer = Customer::create($shopId, $buyer->phone, $buyer->name, $this->clock->now(), $other === null ? $email : null, $socials, null, $delivery?->country, $delivery?->city);
            $this->customers->add($customer);
        } else {
            $changed = $customer->learn($buyer->name, $channel, $buyer->handle);
            $changed = $customer->learnEmail($email, $other !== null && $other->id !== $customer->id) || $changed;
            $changed = $customer->learnPlace($delivery?->country, $delivery?->city) || $changed;
            if ($changed) {
                $this->customers->update($customer);
            }
        }
        $this->events->publish($customer->pullEvents());

        return $customer;
    }

    /** Inside a transaction of the shop: what the payment provider says about who paid completes the customer (name if unknown, email if free, where they live). */
    public function learnPayer(Order $order, PayerInfo $payer): void
    {
        if ($order->customerId === null || !$payer->known()) {
            return;
        }
        $customer = $this->customers->get($order->shopId, $order->customerId, lock: true);
        if ($customer === null) {
            return;
        }
        $other = $payer->email === null ? null : $this->customers->byEmail($order->shopId, $payer->email);
        $changed = $customer->learn($payer->name ?? '', Channel::WEB, null);
        $changed = $customer->learnEmail($payer->email, $other !== null && $other->id !== $customer->id) || $changed;
        $changed = $customer->learnPlace($payer->country, $payer->city) || $changed;
        if ($changed) {
            $this->customers->update($customer);
            $this->events->publish($customer->pullEvents());
        }
    }

    /** Inside a transaction of the shop: a paid order counts in its customer's totals. */
    public function recordPurchase(Order $order): void
    {
        if ($order->customerId === null) {
            return;
        }
        $customer = $this->customers->get($order->shopId, $order->customerId, lock: true);
        if ($customer === null) {
            return;
        }
        $customer->recordPurchase($order->total(), $order->paidAt() ?? $this->clock->now());
        $this->customers->update($customer);
    }

    /** @param array<string, string|null> $socials */
    public function create(Actor $actor, string $phone, string $name, ?string $email, array $socials, ?string $notes): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shop = $actor->shop();
        $phone = Phone::e164($phone);

        return $this->unitOfWork->transactional($shop, function () use ($shop, $phone, $name, $email, $socials, $notes): Customer {
            if (($existing = $this->customers->byPhone($shop, $phone)) !== null) {
                throw new AlreadyExists('a customer already has this phone number', 'PHONE_TAKEN', ['customer_id' => $existing->id]);
            }
            $customer = Customer::create($shop, $phone, $name, $this->clock->now(), $email, $socials, $notes);
            $this->customers->add($customer);
            $this->events->publish($customer->pullEvents());

            return $customer;
        });
    }

    /** @return list<Customer> */
    public function list(Actor $actor, ?string $search, int $limit = 50): array
    {
        $actor->require(Permission::CUSTOMERS_READ);
        $shop = $actor->shop();
        $search = $search === null || trim($search) === '' ? null : trim($search);

        return $this->unitOfWork->transactional($shop, fn (): array => $this->customers->list($shop, $search, max(1, min($limit, 200))));
    }

    public function get(Actor $actor, string $id): Customer
    {
        $actor->require(Permission::CUSTOMERS_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): Customer => $this->customers->get($shop, $id) ?? throw new NotFound('customer not found'));
    }

    /** @param array<string, string|null> $socials */
    public function update(Actor $actor, string $id, int $version, string $name, ?string $email, array $socials, ?string $notes): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $version, $name, $email, $socials, $notes): Customer {
            $customer = $this->customers->get($shop, $id, lock: true) ?? throw new NotFound('customer not found');
            if ($customer->version !== $version) {
                throw new VersionConflict('the customer changed since you read it: read it again');
            }
            $customer->update($name, $email, $socials, $notes);
            $this->customers->update($customer);
            $this->events->publish($customer->pullEvents());

            return $customer;
        });
    }

    /** The shop records that the customer agreed (or no longer agrees) to WhatsApp news. */
    public function setWhatsAppConsent(Actor $actor, string $id, bool $granted): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $granted): Customer {
            $customer = $this->customers->get($shop, $id, lock: true) ?? throw new NotFound('customer not found');
            $now = $this->clock->now();
            $changed = $granted ? $customer->agreeWhatsApp(ConsentSource::SHOP, $now) : $customer->refuseWhatsApp($now, stop: true);
            if ($changed) {
                $this->customers->update($customer);
                $this->events->publish($customer->pullEvents());
            }

            return $customer;
        });
    }
}
