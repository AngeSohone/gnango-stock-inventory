<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

enum Role: string
{
    case ADMIN = 'admin';   // platform operator, no shop
    case OWNER = 'owner';
    case VENDOR = 'vendor';

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::ADMIN => [Permission::SHOPS_MANAGE],
            self::OWNER => [Permission::SHOP_READ, Permission::SHOP_WRITE, Permission::MEMBERS_MANAGE, Permission::PAYOUTS_MANAGE, Permission::BILLING_MANAGE, Permission::CATALOG_READ, Permission::CATALOG_WRITE, Permission::COST_READ, Permission::PROVIDERS_READ, Permission::PROVIDERS_WRITE, Permission::STOCK_READ, Permission::STOCK_ADJUST, Permission::SUPPLY_WRITE, Permission::SUPPLY_RECEIVE, Permission::LOCATIONS_MANAGE, Permission::STOCK_COUNT, Permission::STOCK_TRANSFER, Permission::STOCK_RESERVE, Permission::CAMPAIGNS_PUBLISH, Permission::CHANNELS_MANAGE, Permission::SALES_READ, Permission::SALE_CREATE, Permission::ORDERS_MANAGE, Permission::CUSTOMERS_READ, Permission::CUSTOMERS_WRITE],
            self::VENDOR => [Permission::SHOP_READ, Permission::CATALOG_READ, Permission::PROVIDERS_READ, Permission::STOCK_READ, Permission::SUPPLY_WRITE, Permission::SUPPLY_RECEIVE, Permission::STOCK_COUNT, Permission::STOCK_TRANSFER, Permission::STOCK_RESERVE, Permission::SALES_READ, Permission::SALE_CREATE, Permission::ORDERS_MANAGE, Permission::CUSTOMERS_READ, Permission::CUSTOMERS_WRITE],
        };
    }
}
