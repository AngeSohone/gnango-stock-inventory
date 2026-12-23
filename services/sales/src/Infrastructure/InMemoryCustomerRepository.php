<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Sales\Application\CustomerRepository;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\WhatsAppConsent;

final class InMemoryCustomerRepository implements CustomerRepository
{
    /** @var array<string, Customer> */
    private array $customers = [];
    /** @var array<string, int> the version stored, by id */
    private array $stored = [];

    public function add(Customer $customer): void
    {
        $this->check($customer);
        $this->customers[$customer->id] = $customer;
        $this->stored[$customer->id] = $customer->version;
    }

    public function save(Customer $customer): void
    {
        if (($this->stored[$customer->id] ?? null) !== $customer->version) {
            throw new VersionConflict('the customer was modified by someone else');
        }
        $this->check($customer);
        $this->customers[$customer->id] = $customer;
        $this->stored[$customer->id] = ++$customer->version;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Customer
    {
        $c = $this->customers[$id] ?? null;

        return $c !== null && $c->shopId === $shopId ? $c : null;
    }

    public function byPhone(string $shopId, string $phone, bool $lock = false): ?Customer
    {
        foreach ($this->customers as $c) {
            if ($c->shopId === $shopId && $c->phone === $phone) {
                return $c;
            }
        }

        return null;
    }

    public function byEmail(string $shopId, string $email): ?Customer
    {
        foreach ($this->customers as $c) {
            if ($c->shopId === $shopId && $c->email === strtolower($email)) {
                return $c;
            }
        }

        return null;
    }

    public function byIds(string $shopId, array $ids): array
    {
        return array_filter($this->customers, static fn (Customer $c): bool => $c->shopId === $shopId && in_array($c->id, $ids, true));
    }

    public function search(string $shopId, ?string $q, ?string $after, int $limit): array
    {
        return $this->find(static fn (Customer $c): bool => $c->shopId === $shopId, $q, $after, $limit);
    }

    public function withWhatsAppConsent(string $shopId, int $limit): array
    {
        return $this->find(static fn (Customer $c): bool => $c->shopId === $shopId && $c->consent === WhatsAppConsent::GRANTED, null, null, $limit);
    }

    public function anyById(string $id): ?Customer
    {
        return $this->customers[$id] ?? null;
    }

    public function samePerson(string $phone): array
    {
        return array_values(array_filter($this->customers, static fn (Customer $c): bool => $c->phone === $phone));
    }

    public function searchAll(?string $q, ?string $after, int $limit): array
    {
        return $this->find(static fn (Customer $c): bool => true, $q, $after, $limit);
    }

    /**
     * @param callable(Customer): bool $scope
     *
     * @return list<Customer>
     */
    private function find(callable $scope, ?string $q, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->customers, static fn (Customer $c): bool => $scope($c)
            && ($q === null || $q === '' || stripos($c->name.' '.$c->phone.' '.json_encode($c->socials), str_replace(['%', '_'], '', $q)) !== false)
            && ($after === null || $c->id < $after)));
        usort($found, static fn (Customer $a, Customer $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }

    private function check(Customer $customer): void
    {
        foreach ($this->customers as $c) {
            if ($c->id === $customer->id || $c->shopId !== $customer->shopId) {
                continue;
            }
            if ($c->phone === $customer->phone) {
                throw new AlreadyExists('a customer already has this phone number', 'PHONE_TAKEN');
            }
            if ($customer->email !== null && $c->email === $customer->email) {
                throw new AlreadyExists('another customer has this email address', 'EMAIL_TAKEN');
            }
        }
    }
}
