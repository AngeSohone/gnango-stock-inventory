<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\ReservationRepository;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Inventory\Domain\ReservationLine;
use Gnango\Inventory\Domain\ReservationStatus;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\VersionConflict;

final readonly class DbalReservationRepository implements ReservationRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Reservation
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM reservations WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function byReference(string $shopId, string $reference): ?Reservation
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM reservations WHERE shop_id = ? AND reference = ? FOR UPDATE', [$shopId, $reference]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function add(Reservation $r): void
    {
        try {
            $this->connection->executeStatement(
                'INSERT INTO reservations (id, shop_id, reference, status, lines, created_at, expires_at, version) VALUES (?, ?, ?, ?, ?::jsonb, ?, ?, ?)',
                [$r->id, $r->shopId, $r->reference, $r->status()->value, $this->lines($r), Rows::stamp($r->createdAt), Rows::stamp($r->expiresAt()), $r->version()],
            );
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this order already has a reservation', 'RESERVATION_EXISTS');
        }
    }

    public function update(Reservation $r): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE reservations SET status = ?, expires_at = ?, version = ? WHERE id = ? AND shop_id = ? AND version = ?',
            [$r->status()->value, Rows::stamp($r->expiresAt()), $r->version(), $r->id, $r->shopId, $r->version() - 1],
        );
        if ($changed === 0) {
            throw new VersionConflict('the resource was modified by someone else');
        }
    }

    public function expired(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT shop_id, id FROM reservations WHERE status = 'active' AND expires_at <= :now ORDER BY expires_at LIMIT :limit",
            ['now' => Rows::stamp($now), 'limit' => $limit],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $r): array => [(string) $r['shop_id'], (string) $r['id']], $rows);
    }

    private function lines(Reservation $r): string
    {
        return Rows::json(array_map(static fn (ReservationLine $l): array => ['variant_id' => $l->variantId, 'location_id' => $l->locationId, 'quantity' => $l->quantity], $r->lines));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Reservation
    {
        $lines = array_map(static fn (array $l): ReservationLine => new ReservationLine((string) $l['variant_id'], (string) $l['location_id'], (int) $l['quantity']), Rows::lines($row['lines']));

        return Reservation::restore((string) $row['id'], (string) $row['shop_id'], (string) $row['reference'], $lines, Rows::time($row['created_at']), Rows::time($row['expires_at']), ReservationStatus::from((string) $row['status']), (int) $row['version']);
    }
}
