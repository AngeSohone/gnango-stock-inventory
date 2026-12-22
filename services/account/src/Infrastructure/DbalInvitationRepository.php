<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\InvitationRepository;
use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\InvitationStatus;
use Gnango\Kernel\Security\Role;

final readonly class DbalInvitationRepository implements InvitationRepository
{
    private const COLUMNS = 'id, shop_id, email, role, token, expires_at, invited_by, status, accepted_by';

    public function __construct(private Connection $connection)
    {
    }

    public function add(Invitation $invitation): void
    {
        $this->connection->insert('invitations', [
            'id' => $invitation->id,
            'shop_id' => $invitation->shopId,
            'email' => $invitation->email,
            'role' => $invitation->role->value,
            'token' => $invitation->token,
            'expires_at' => $invitation->expiresAt->format('Y-m-d H:i:sP'),
            'invited_by' => $invitation->invitedBy,
            'status' => $invitation->status()->value,
        ]);
    }

    public function get(string $id): ?Invitation
    {
        return $this->one('id = ?', $id);
    }

    public function byToken(string $token): ?Invitation
    {
        return $this->one('token = ?', $token);
    }

    public function pendingForShop(string $shopId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS." FROM invitations WHERE shop_id = ? AND status = 'pending' ORDER BY created_at", [$shopId]);

        return array_map($this->build(...), $rows);
    }

    public function save(Invitation $invitation): void
    {
        $this->connection->executeStatement('UPDATE invitations SET status = ?, accepted_by = ? WHERE id = ?', [$invitation->status()->value, $invitation->acceptedBy(), $invitation->id]);
    }

    private function one(string $where, string $value): ?Invitation
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM invitations WHERE '.$where, [$value]);

        return $row === false ? null : $this->build($row);
    }

    /** @param array<string, mixed> $row */
    private function build(array $row): Invitation
    {
        return Invitation::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['email'],
            Role::from((string) $row['role']),
            (string) $row['token'],
            new \DateTimeImmutable((string) $row['expires_at']),
            (string) $row['invited_by'],
            InvitationStatus::from((string) $row['status']),
            $row['accepted_by'] === null ? null : (string) $row['accepted_by'],
        );
    }
}
