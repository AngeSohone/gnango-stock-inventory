<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

enum Permission: string
{
    case SHOPS_MANAGE = 'account.shops.manage';
    case CATALOG_READ = 'catalog.read';
    case CATALOG_WRITE = 'catalog.write';
    case STOCK_READ = 'inventory.stock.read';
    case STOCK_WRITE = 'inventory.stock.write';
    case SOCIAL_READ = 'marketing.social.read';
    case SOCIAL_WRITE = 'marketing.social.write';
    case SALES_READ = 'sales.orders.read';
    case SALES_WRITE = 'sales.orders.write';
    case COSTS_READ = 'sales.costs.read'; // charges, profit: the owner's eyes only
    case CUSTOMERS_READ = 'sales.customers.read';
    case CUSTOMERS_WRITE = 'sales.customers.write';
    case SALES_MANAGE = 'sales.manage'; // settings, confirming a payment, refunding: the owner only
}
