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
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\PayerInfo;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\SalesError;
use Gnango\Sales\Domain\ShopProfile;

/** The shop's customer book: one per shop, a customer per phone number, with their social accounts. */
final readonly class Customers
{
    public const MAX_PAGE = 100;

    public function __construct(
        private CustomerRepository $customers,
        private ShopRepository $shops,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * Inside a transaction of the shop: the customer with this phone number, created on their first order; the order fills the gaps
     * (name, the social account it came from, email, where they live).
     */
    public function customerFor(ShopProfile $shop, string $phone, string $name, Channel $channel, ?string $handle, ?string $email = null, ?string $country = null, ?string $city = null): Customer
    {
        $e164 = Phone::normalise($phone, $shop->country);
        $customer = $this->customers->byPhone($shop->shopId, $e164, lock: true);
        $email = $email === null || trim($email) === '' ? null : strtolower(trim($email));
        $taken = $email !== null && ($other = $this->customers->byEmail($shop->shopId, $email)) !== null && $other->id !== $customer?->id;
        if ($customer === null) {
            $handle = Customer::cleanHandle($handle);
            $customer = Customer::create($shop->shopId, $e164, $name === '' ? $e164 : $name, $this->clock->now(), $taken ? null : $email, $handle !== null && $channel->social() ? [$channel->value => $handle] : []);
            $customer->learnPayer(new PayerInfo(null, null, $country, $city));
            $this->customers->add($customer);
        } else {
            $changed = $customer->learn($name, $channel, $handle);
            $changed = $customer->learnPayer(new PayerInfo(null, $email, $country, $city), $taken) || $changed;
            if ($changed) {
                $this->customers->save($customer);
            }
        }
        $this->events->publish($customer->pullEvents());

        return $customer;
    }

    /** Inside a transaction of the shop: what the payment provider says about who paid completes the customer. */
    public function learnPayer(string $shopId, string $customerId, PayerInfo $payer): void
    {
        if (!$payer->known()) {
            return;
        }
        $customer = $this->customers->get($shopId, $customerId, lock: true);
        if ($customer === null) {
            return;
        }
        $other = $payer->email === null ? null : $this->customers->byEmail($shopId, $payer->email);
        if ($customer->learnPayer($payer, $other !== null && $other->id !== $customer->id)) {
            $this->customers->save($customer);
            $this->events->publish($customer->pullEvents());
        }
    }

    /** Inside a transaction of the shop: a paid order counts in its customer's totals. */
    public function recordPurchase(string $shopId, string $customerId, \Gnango\Kernel\Money\Money $total, \DateTimeImmutable $at): void
    {
        $customer = $this->customers->get($shopId, $customerId, lock: true);
        if ($customer === null) {
            return;
        }
        $customer->recordPurchase($total, $at);
        $this->customers->save($customer);
    }

    /** @param array<string, string|null> $socials */
    public function create(Actor $actor, string $phone, string $name, ?string $email, array $socials, ?string $notes): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $phone, $name, $email, $socials, $notes): Customer {
            $e164 = Phone::normalise($phone, $this->shops->get($shopId)?->country);
            if (($existing = $this->customers->byPhone($shopId, $e164)) !== null) {
                throw new AlreadyExists('a customer already has this phone number', 'PHONE_TAKEN', ['customer_id' => $existing->id]);
            }
            $this->requireFreeEmail($shopId, $email, null);
            $customer = Customer::create($shopId, $e164, $name, $this->clock->now(), $email, $socials, $notes);
            $this->customers->add($customer);
            $this->events->publish($customer->pullEvents());

            return $customer;
        });
    }

    /** @return list<Customer> */
    public function list(Actor $actor, ?string $q, ?string $after, int $limit): array
    {
        $actor->require(Permission::CUSTOMERS_READ);
        $shopId = $actor->shop();
        $q = trim((string) $q);

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $q, $after, $limit): array {
            if ($q !== '' && preg_match('/\d/', $q) === 1 && preg_match('/\p{L}/u', $q) !== 1) {
                try { // typed the local way: its E.164 form (else a partial number)
                    $q = Phone::normalise($q, $this->shops->get($shopId)?->country);
                } catch (SalesError) {
                }
            }

            return $this->customers->search($shopId, $q === '' ? null : $q, $after, self::page($limit));
        });
    }

    public function get(Actor $actor, string $id): Customer
    {
        $actor->require(Permission::CUSTOMERS_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): Customer => $this->customers->get($shopId, $id) ?? throw new NotFound('customer not found'));
    }

    /** @param array<string, string|null> $socials */
    public function update(Actor $actor, string $id, int $version, string $name, ?string $email, array $socials, ?string $notes): Customer
    {
        $actor->require(Permission::CUSTOMERS_WRITE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $version, $name, $email, $socials, $notes): Customer {
            $customer = $this->customers->get($shopId, $id, lock: true) ?? throw new NotFound('customer not found');
            if ($customer->version !== $version) {
                throw new VersionConflict('the customer was modified by someone else');
            }
            $this->requireFreeEmail($shopId, $email, $customer->id);
            $customer->update($name, $email, $socials, $notes);
            $this->customers->save($customer);
            $this->events->publish($customer->pullEvents());

            return $customer;
        });
    }

    public static function page(int $limit): int
    {
        return max(1, min($limit, self::MAX_PAGE));
    }

    /** One customer per email in a shop: a second one would split the history of the same person. */
    private function requireFreeEmail(string $shopId, ?string $email, ?string $ownId): void
    {
        $mail = strtolower(trim((string) $email));
        if ($mail !== '' && ($other = $this->customers->byEmail($shopId, $mail)) !== null && $other->id !== $ownId) {
            throw new AlreadyExists('another customer has this email', 'EMAIL_TAKEN', ['customer_id' => $other->id]);
        }
    }
}
