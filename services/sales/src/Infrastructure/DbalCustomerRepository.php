<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\VersionConflict;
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
            $this->connection->insert('customers', ['id' => $c->id, 'shop_id' => $c->shopId, 'phone' => $c->phone, 'created_at' => Rows::stamp($c->createdAt), 'version' => $c->version] + $this->values($c));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->conflict($e);
        }
    }

    public function save(Customer $c): void
    {
        $values = $this->values($c);
        try {
            $changed = $this->connection->executeStatement(
                'UPDATE customers SET '.implode(', ', array_map(static fn (string $k): string => $k.' = ?', array_keys($values))).', version = version + 1 WHERE shop_id = ? AND id = ? AND version = ?',
                [...array_values($values), $c->shopId, $c->id, $c->version],
            );
        } catch (UniqueConstraintViolationException $e) {
            throw $this->conflict($e);
        }
        if ($changed !== 1) {
            throw new VersionConflict('the customer was modified by someone else');
        }
        ++$c->version;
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

    public function search(string $shopId, ?string $q, ?string $after, int $limit): array
    {
        return $this->find('shop_id = ?', [$shopId], $q, $after, $limit);
    }

    public function withWhatsAppConsent(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS." FROM customers WHERE shop_id = ? AND whatsapp_consent = 'granted' ORDER BY id DESC LIMIT ".$limit, [$shopId]);

        return array_map($this->customer(...), $rows);
    }

    public function anyById(string $id): ?Customer
    {
        return $this->one('id = ?', [$id], false);
    }

    public function samePerson(string $phone): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM customers WHERE phone = ? ORDER BY id', [$phone]);

        return array_map($this->customer(...), $rows);
    }

    public function searchAll(?string $q, ?string $after, int $limit): array
    {
        return $this->find('true', [], $q, $after, $limit);
    }

    /**
     * @param list<string> $params
     *
     * @return list<Customer>
     */
    private function find(string $where, array $params, ?string $q, ?string $after, int $limit): array
    {
        if ($q !== null && $q !== '') {
            $like = '%'.addcslashes(str_replace(['%', '_'], '', $q), '\\').'%';
            $where .= ' AND (name ILIKE ? OR phone LIKE ? OR socials::text ILIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if ($after !== null) {
            $where .= ' AND id < ?';
            $params[] = $after;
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
            'socials' => Rows::json((object) $c->socials),
            'notes' => $c->notes,
            'whatsapp_consent' => $c->consent->value,
            'whatsapp_consent_at' => Rows::stamp($c->consentAt),
            'whatsapp_consent_source' => $c->consentSource?->value,
            'orders_count' => $c->ordersCount,
            'total_amount' => $c->totalSpent?->amount,
            'total_currency' => $c->totalSpent?->currency->value,
            'first_purchase_at' => Rows::stamp($c->firstPurchaseAt),
            'last_purchase_at' => Rows::stamp($c->lastPurchaseAt),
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
        /** @var array<string, string> $socials */
        $socials = json_decode((string) $row['socials'], true, 4, \JSON_THROW_ON_ERROR);

        return new Customer(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['phone'],
            (string) $row['name'],
            Rows::time($row['created_at']),
            Rows::string($row['email']),
            $row['country'] === null ? null : trim((string) $row['country']),
            Rows::string($row['city']),
            $socials,
            WhatsAppConsent::from((string) $row['whatsapp_consent']),
            Rows::optionalTime($row['whatsapp_consent_at']),
            $row['whatsapp_consent_source'] === null ? null : ConsentSource::from((string) $row['whatsapp_consent_source']),
            Rows::string($row['notes']),
            (int) $row['orders_count'],
            $row['total_amount'] === null ? null : Money::of((int) $row['total_amount'], trim((string) $row['total_currency'])),
            Rows::optionalTime($row['first_purchase_at']),
            Rows::optionalTime($row['last_purchase_at']),
            (int) $row['version'],
        );
    }
}
