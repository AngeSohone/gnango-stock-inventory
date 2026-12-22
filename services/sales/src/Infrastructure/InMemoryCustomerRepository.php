<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Sales\Application\CustomerRepository;
use Gnango\Sales\Domain\Customer;

final class InMemoryCustomerRepository implements CustomerRepository
{
    /** @var array<string, Customer> */
    private array $customers = [];

    public function add(Customer $customer): void
    {
        $this->check($customer);
        $this->customers[$customer->id] = $customer;
    }

    public function update(Customer $customer): void
    {
        $this->check($customer);
        $this->customers[$customer->id] = $customer;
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

    public function list(string $shopId, ?string $search, int $limit): array
    {
        $mine = array_values(array_filter($this->customers, static fn (Customer $c): bool => $c->shopId === $shopId
            && ($search === null || stripos($c->name.' '.$c->phone.' '.($c->email ?? ''), $search) !== false)));
        usort($mine, static fn (Customer $a, Customer $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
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
