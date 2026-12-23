<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Identity;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\SalesError;

/**
 * Platform administrators: the customers of every shop. Each shop keeps its own customer records; the same person (same phone number)
 * can be a customer of several shops. Read only, in a system unit of work. Shop owners and sellers never get this view.
 */
final readonly class AdminCustomers
{
    public function __construct(private CustomerRepository $customers, private ShopRepository $shops, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<array{customer: Customer, shop_name: string}> */
    public function list(Identity $operator, ?string $q, ?string $after, int $limit): array
    {
        self::requireAdmin($operator);
        $q = trim((string) $q);
        if (str_starts_with($q, '+') && preg_match('/\p{L}/u', $q) !== 1) {
            try { // else a partial number: searched as typed
                $q = Phone::normalise($q, null);
            } catch (SalesError) {
            }
        }

        return $this->unitOfWork->system(fn (): array => array_map(
            fn (Customer $c): array => ['customer' => $c, 'shop_name' => $this->shopName($c->shopId)],
            $this->customers->searchAll($q === '' ? null : $q, $after, Customers::page($limit)),
        ));
    }

    /** @return array{customer: Customer, shop_name: string, other_shops: list<array{customer: Customer, shop_name: string}>} */
    public function get(Identity $operator, string $id): array
    {
        self::requireAdmin($operator);

        return $this->unitOfWork->system(function () use ($id): array {
            $customer = $this->customers->anyById($id) ?? throw new NotFound('customer not found');
            $others = array_values(array_filter($this->customers->samePerson($customer->phone), static fn (Customer $c): bool => $c->id !== $customer->id));

            return [
                'customer' => $customer,
                'shop_name' => $this->shopName($customer->shopId),
                'other_shops' => array_map(fn (Customer $c): array => ['customer' => $c, 'shop_name' => $this->shopName($c->shopId)], $others),
            ];
        });
    }

    private static function requireAdmin(Identity $operator): void
    {
        if (!$operator->isAdmin) {
            throw new PermissionDenied('platform administrators only');
        }
    }

    private function shopName(string $shopId): string
    {
        return $this->shops->get($shopId)->name ?? '';
    }
}
