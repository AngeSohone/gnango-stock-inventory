<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Account\Application\PlanCatalogue;
use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Domain\Member;
use Gnango\Account\Domain\PendingPayout;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\SubscriptionStatus;
use Gnango\Account\Domain\Suspension;
use Gnango\Account\Domain\SuspensionReason;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Security\Role;

final readonly class DbalShopRepository implements ShopRepository
{
    private const COLUMNS = 'id, created_at, country, name, slug, currency, tax_bp, languages, return_window_days, delivery_fee, free_delivery_from, express_fee, logo, siret, manual_payments, product_types, version, plan, status, ends_at, subscription_version, stripe_account_id, spi_merchant_id, paypal_merchant_id, period_start, overrides, suspension_reason, suspension_since, suspension_by, suspension_note, pending_provider, pending_account, pending_hash, pending_expires_at, pending_submitted_at, pending_submitted_by, stripe_onboarding_id';

    private PlanCatalogue $plans;

    public function __construct(private Connection $connection, ?PlanCatalogue $plans = null)
    {
        $this->plans = $plans ?? new InMemoryPlanCatalogue();
    }

    public function add(Shop $shop): void
    {
        try {
            $this->connection->insert('shops', ['id' => $shop->id, 'created_at' => $shop->createdAt->format('Y-m-d H:i:sP'), 'country' => $shop->country] + $this->values($shop));
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this address is already taken', 'SLUG_TAKEN');
        }
        $this->saveMembers($shop);
    }

    public function update(Shop $shop): void
    {
        $values = $this->values($shop);
        try {
            $this->connection->executeStatement(
                'UPDATE shops SET '.implode(', ', array_map(static fn (string $k): string => $k.' = ?', array_keys($values))).' WHERE id = ?',
                [...array_values($values), $shop->id],
            );
        } catch (UniqueConstraintViolationException) {
            throw new AlreadyExists('this address is already taken', 'SLUG_TAKEN');
        }
        $this->saveMembers($shop);
    }

    public function get(string $id, bool $lock = false): ?Shop
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shops WHERE id = ?'.($lock ? ' FOR UPDATE' : ''), [$id]);

        return $row === false ? null : $this->shop($row, $this->members([$id])[$id] ?? []);
    }

    public function all(): array
    {
        $ids = array_map('strval', $this->connection->fetchFirstColumn('SELECT id FROM shops ORDER BY created_at, id'));
        $members = $this->members($ids);
        $shops = [];
        foreach ($this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM shops ORDER BY created_at, id') as $row) {
            $shops[] = $this->shop($row, $members[(string) $row['id']] ?? []);
        }

        return $shops;
    }

    public function slugTaken(string $slug, ?string $excluding = null): bool
    {
        return (bool) $this->connection->fetchOne('SELECT 1 FROM shops WHERE slug = ? AND (?::uuid IS NULL OR id <> ?::uuid)', [$slug, $excluding, $excluding]);
    }

    public function forUser(string $userId): array
    {
        $ids = $this->connection->fetchFirstColumn('SELECT shop_id FROM shop_members WHERE user_id = ? ORDER BY joined_at', [$userId]);
        if ($ids === []) {
            return [];
        }
        $ids = array_map('strval', $ids);
        $members = $this->members($ids);
        $shops = [];
        foreach ($ids as $id) {
            $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM shops WHERE id = ?', [$id]);
            if ($row !== false) {
                $shops[] = $this->shop($row, $members[$id] ?? []);
            }
        }

        return $shops;
    }

    /** @return array<string, mixed> */
    private function values(Shop $shop): array
    {
        return [
            'name' => $shop->name(),
            'slug' => $shop->slug(),
            'currency' => $shop->currency()->value,
            'tax_bp' => $shop->taxBp(),
            'languages' => json_encode($shop->languages(), JSON_THROW_ON_ERROR),
            'return_window_days' => $shop->returnWindowDays(),
            'delivery_fee' => $shop->deliveryFee(),
            'free_delivery_from' => $shop->freeDeliveryFrom(),
            'express_fee' => $shop->expressFee(),
            'logo' => $shop->logo(),
            'siret' => $shop->siret(),
            'manual_payments' => json_encode($shop->manualPayments() === [] ? new \stdClass() : $shop->manualPayments(), JSON_THROW_ON_ERROR),
            'product_types' => json_encode($shop->productTypes(), JSON_THROW_ON_ERROR),
            'version' => $shop->version(),
            'plan' => $shop->plan()->value,
            'status' => $shop->status()->value,
            'ends_at' => $shop->endsAt()?->format('Y-m-d H:i:sP'),
            'subscription_version' => $shop->subscriptionVersion(),
            'stripe_account_id' => $shop->stripeAccountId(),
            'spi_merchant_id' => $shop->spiMerchantId(),
            'paypal_merchant_id' => $shop->paypalMerchantId(),
            'period_start' => $shop->periodStart()?->format('Y-m-d H:i:sP'),
            'overrides' => json_encode($shop->overrides() === [] ? new \stdClass() : $shop->overrides(), JSON_THROW_ON_ERROR),
            'suspension_reason' => $shop->suspension()?->reason->value,
            'suspension_since' => $shop->suspension()?->since->format('Y-m-d H:i:sP'),
            'suspension_by' => $shop->suspension()?->by,
            'suspension_note' => $shop->suspension()?->note,
            'pending_provider' => $shop->pendingPayout()?->provider,
            'pending_account' => $shop->pendingPayout()?->accountId,
            'pending_hash' => $shop->pendingPayout()?->hash,
            'pending_expires_at' => $shop->pendingPayout()?->expiresAt->format('Y-m-d H:i:sP'),
            'pending_submitted_at' => $shop->pendingPayout()?->submittedAt->format('Y-m-d H:i:sP'),
            'pending_submitted_by' => $shop->pendingPayout()?->submittedBy,
            'stripe_onboarding_id' => $shop->stripeOnboardingId(),
        ];
    }

    private function saveMembers(Shop $shop): void
    {
        foreach ($shop->members() as $member) {
            $this->connection->executeStatement(
                'INSERT INTO shop_members (shop_id, user_id, email, role, active) VALUES (?, ?, ?, ?, ?::boolean)
                 ON CONFLICT (shop_id, user_id) DO UPDATE SET email = EXCLUDED.email, role = EXCLUDED.role, active = EXCLUDED.active',
                [$shop->id, $member->userId, $member->email, $member->role->value, $member->active ? 'true' : 'false'],
            );
        }
    }

    /**
     * @param list<string> $shopIds
     *
     * @return array<string, list<Member>>
     */
    private function members(array $shopIds): array
    {
        $found = [];
        foreach ($shopIds as $shopId) {
            foreach ($this->connection->fetchAllAssociative('SELECT user_id, email, role, active FROM shop_members WHERE shop_id = ? ORDER BY joined_at, user_id', [$shopId]) as $row) {
                $found[$shopId][] = new Member((string) $row['user_id'], (string) $row['email'], Role::from((string) $row['role']), (bool) $row['active']);
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Member>         $members
     */
    private function shop(array $row, array $members): Shop
    {
        $text = static fn (mixed $v): ?string => $v === null ? null : (string) $v;
        $number = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        /** @var list<string> $languages */
        $languages = json_decode((string) $row['languages'], true, 4, JSON_THROW_ON_ERROR);
        /** @var list<string> $productTypes */
        $productTypes = json_decode((string) $row['product_types'], true, 4, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $manual */
        $manual = json_decode((string) $row['manual_payments'], true, 8, JSON_THROW_ON_ERROR);
        /** @var array<string, bool> $overrides */
        $overrides = json_decode((string) $row['overrides'], true, 4, JSON_THROW_ON_ERROR);
        $plan = Plan::from((string) $row['plan']);
        $pending = $row['pending_provider'] === null ? null : new PendingPayout((string) $row['pending_provider'], (string) $row['pending_account'], trim((string) $row['pending_hash']), new \DateTimeImmutable((string) $row['pending_expires_at']), new \DateTimeImmutable((string) $row['pending_submitted_at']), (string) $row['pending_submitted_by']);
        $suspension = $row['suspension_reason'] === null ? null : new Suspension(SuspensionReason::from((string) $row['suspension_reason']), new \DateTimeImmutable((string) $row['suspension_since']), (string) $row['suspension_by'], $text($row['suspension_note']));

        return Shop::restore(
            (string) $row['id'],
            new \DateTimeImmutable((string) $row['created_at']),
            trim((string) $row['country']),
            (string) $row['name'],
            (string) $row['slug'],
            trim((string) $row['currency']),
            (int) $row['tax_bp'],
            $languages,
            (int) $row['return_window_days'],
            (int) $row['delivery_fee'],
            $number($row['free_delivery_from']),
            $number($row['express_fee']),
            $text($row['logo']),
            $text($row['siret']),
            $manual,
            $productTypes,
            $members,
            (int) $row['version'],
            $plan,
            SubscriptionStatus::from((string) $row['status']),
            $row['ends_at'] === null ? null : new \DateTimeImmutable((string) $row['ends_at']),
            (int) $row['subscription_version'],
            $text($row['stripe_account_id']),
            $text($row['spi_merchant_id']),
            $text($row['paypal_merchant_id']),
            $this->plans->spec($plan),
            $row['period_start'] === null ? null : new \DateTimeImmutable((string) $row['period_start']),
            $overrides,
            $suspension,
            $pending,
            $text($row['stripe_onboarding_id']),
        );
    }
}
