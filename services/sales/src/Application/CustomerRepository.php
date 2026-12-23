<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Customer;

interface CustomerRepository
{
    /** @throws \Gnango\Kernel\Error\AlreadyExists PHONE_TAKEN or EMAIL_TAKEN */
    public function add(Customer $customer): void;

    /**
     * Writes the customer and adds one to its version.
     *
     * @throws \Gnango\Kernel\Error\VersionConflict modified by someone else
     * @throws \Gnango\Kernel\Error\AlreadyExists   EMAIL_TAKEN
     */
    public function save(Customer $customer): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Customer;

    public function byPhone(string $shopId, string $phone, bool $lock = false): ?Customer;

    public function byEmail(string $shopId, string $email): ?Customer;

    /**
     * @param list<string> $ids
     *
     * @return array<string, Customer> by id
     */
    public function byIds(string $shopId, array $ids): array;

    /** @return list<Customer> newest first; `$q` matches the name, the phone or a social account */
    public function search(string $shopId, ?string $q, ?string $after, int $limit): array;

    /** @return list<Customer> the customers whose WhatsApp consent is `granted`, newest first */
    public function withWhatsAppConsent(string $shopId, int $limit): array;

    /** Platform administrators (system unit of work): a customer of any shop. */
    public function anyById(string $id): ?Customer;

    /** @return list<Customer> every shop's record of this phone number (system unit of work) */
    public function samePerson(string $phone): array;

    /** @return list<Customer> newest first, of every shop (system unit of work) */
    public function searchAll(?string $q, ?string $after, int $limit): array;
}
