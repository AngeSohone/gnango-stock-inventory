<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Customer;

interface CustomerRepository
{
    /** @throws \Gnango\Kernel\Error\AlreadyExists PHONE_TAKEN or EMAIL_TAKEN */
    public function add(Customer $customer): void;

    /** @throws \Gnango\Kernel\Error\AlreadyExists EMAIL_TAKEN */
    public function update(Customer $customer): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Customer;

    public function byPhone(string $shopId, string $phone, bool $lock = false): ?Customer;

    public function byEmail(string $shopId, string $email): ?Customer;

    /**
     * @param list<string> $ids
     *
     * @return array<string, Customer> by id
     */
    public function byIds(string $shopId, array $ids): array;

    /** @return list<Customer> newest first; `$search` matches the name, phone or email */
    public function list(string $shopId, ?string $search, int $limit): array;
}
