<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\CustomerRepository;
use Gnango\Sales\Domain\ConsentSource;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\WhatsAppConsent;

final readonly class DbalCustomerRepository implements CustomerRepository
{
    private const COLUMNS = 'id, shop_id, phone, name, email, country, city, socials, notes, whatsapp_consent, whatsapp_consent_at, whatsapp_consent_source,
        orders_count, total_amount, total_currency, first_purchase_at, last_purchase_at, created_at, version';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Customer $c): void
    {
        try {
            $this->connection->insert('customers', ['id' => $c->id, 'shop_id' => $c->shopId, 'phone' => $c->phone, 'created_at' => $c->createdAt->format('Y-m-d H:i:sP')] + $this->values($c));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->conflict($e);
        }
    }

    public function update(Customer $c): void
    {
        $values = $this->values($c);
        try {
            $this->connection->executeStatement(
                'UPDATE customers SET '.implode(', ', array_map(static fn (string $k): string => $k.' = ?', array_keys($values))).' WHERE shop_id = ? AND id = ?',
                [...array_values($values), $c->shopId, $c->id],
            );
        } catch (UniqueConstraintViolationException $e) {
            throw $this->conflict($e);
        }
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Customer
    {
        return $this->one('shop_id = ? AND id = ?', [$shopId, $id], $lock);
    }

    public function byPhone(string $shopId, string $phone, bool $lock = false): ?Customer
    {
        return $this->one('shop_id = ? AND phone = ?', [$shopId, $phone], $lock);
    }

    public function byEmail(string $shopId, string $email): ?Customer
    {
        return $this->one('shop_id = ? AND email = ?', [$shopId, strtolower($email)], false);
    }

    public function byIds(string $shopId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM customers WHERE shop_id = ? AND id IN ('.implode(',', array_fill(0, count($ids), '?')).')',
            [$shopId, ...$ids],
        );
        $found = [];
        foreach ($rows as $row) {
            $customer = $this->customer($row);
            $found[$customer->id] = $customer;
        }

        return $found;
    }

    public function list(string $shopId, ?string $search, int $limit): array
    {
        $where = 'shop_id = ?';
        $params = [$shopId];
        if ($search !== null) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $where .= ' AND (name ILIKE ? OR phone LIKE ? OR email ILIKE ?)';
            array_push($params, $like, $like, $like);
        }
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM customers WHERE '.$where.' ORDER BY id DESC LIMIT '.$limit, $params);

        return array_map($this->customer(...), $rows);
    }

    /** @return array<string, mixed> */
    private function values(Customer $c): array
    {
        return [
            'name' => $c->name,
            'email' => $c->email,
            'country' => $c->country,
            'city' => $c->city,
            'socials' => json_encode((object) $c->socials, JSON_THROW_ON_ERROR),
            'notes' => $c->notes,
            'whatsapp_consent' => $c->consent->value,
            'whatsapp_consent_at' => $c->consentAt?->format('Y-m-d H:i:sP'),
            'whatsapp_consent_source' => $c->consentSource?->value,
            'orders_count' => $c->ordersCount,
            'total_amount' => $c->totalSpent?->amount,
            'total_currency' => $c->totalSpent?->currency->value,
            'first_purchase_at' => $c->firstPurchaseAt?->format('Y-m-d H:i:sP'),
            'last_purchase_at' => $c->lastPurchaseAt?->format('Y-m-d H:i:sP'),
            'version' => $c->version,
        ];
    }

    /** @param list<mixed> $params */
    private function one(string $where, array $params, bool $lock): ?Customer
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM customers WHERE '.$where.($lock ? ' FOR UPDATE' : ''), $params);

        return $row === false ? null : $this->customer($row);
    }

    private function conflict(UniqueConstraintViolationException $e): AlreadyExists
    {
        return str_contains($e->getMessage(), 'uq_customers_email')
            ? new AlreadyExists('another customer has this email address', 'EMAIL_TAKEN')
            : new AlreadyExists('a customer already has this phone number', 'PHONE_TAKEN');
    }

    /** @param array<string, mixed> $row */
    private function customer(array $row): Customer
    {
        $date = static fn (mixed $v): ?\DateTimeImmutable => $v === null ? null : new \DateTimeImmutable((string) $v);
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
        /** @var array<string, string> $socials */
        $socials = json_decode((string) $row['socials'], true, 4, JSON_THROW_ON_ERROR);

        return Customer::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['phone'],
            new \DateTimeImmutable((string) $row['created_at']),
            (string) $row['name'],
            $text($row['email']),
            $text($row['country']) === null ? null : trim((string) $row['country']),
            $text($row['city']),
            $socials,
            $text($row['notes']),
            WhatsAppConsent::from((string) $row['whatsapp_consent']),
            $date($row['whatsapp_consent_at']),
            $row['whatsapp_consent_source'] === null ? null : ConsentSource::from((string) $row['whatsapp_consent_source']),
            (int) $row['orders_count'],
            $row['total_amount'] === null ? null : Money::of((int) $row['total_amount'], trim((string) $row['total_currency'])),
            $date($row['first_purchase_at']),
            $date($row['last_purchase_at']),
            (int) $row['version'],
        );
    }
}
