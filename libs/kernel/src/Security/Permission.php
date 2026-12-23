<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

enum Permission: string
{
    case SHOPS_MANAGE = 'account.shops.manage';
    case SHOP_READ = 'account.shop.read';
    case SHOP_WRITE = 'account.shop.write';
    case MEMBERS_MANAGE = 'account.members.manage'; // team and invitations: the owner only
    case PAYOUTS_MANAGE = 'account.payouts.manage'; // where the shop is paid: the owner only
    case BILLING_MANAGE = 'account.billing.manage'; // the plan and its payments: the owner only
    case CATALOG_READ = 'catalog.read';
    case CATALOG_WRITE = 'catalog.write';
    case COST_READ = 'catalog.cost.read'; // purchase prices on variants: the owner only
    case PROVIDERS_READ = 'catalog.providers.read';
    case PROVIDERS_WRITE = 'catalog.providers.write';
    case STOCK_READ = 'inventory.stock.read';
    case STOCK_ADJUST = 'inventory.stock.adjust'; // manual adjustments, losses, validating a count, supplier returns: the owner only
    case SUPPLY_WRITE = 'inventory.supply.write';
    case SUPPLY_RECEIVE = 'inventory.supply.receive';
    case LOCATIONS_MANAGE = 'inventory.locations.manage';
    case STOCK_COUNT = 'inventory.stock.count'; // start a count and enter quantities
    case STOCK_TRANSFER = 'inventory.stock.transfer'; // move goods between locations
    case STOCK_RESERVE = 'inventory.stock.reserve'; // hold units for an order being paid
    case CAMPAIGNS_PUBLISH = 'marketing.campaigns.publish'; // public posts and campaigns speak for the shop: the owner only
    case CHANNELS_MANAGE = 'marketing.channels.manage'; // link the shop's catalogues, TikTok Shop and Page: the owner only
    case SALES_READ = 'sales.orders.read';
    case SALES_WRITE = 'sales.orders.write';
    case COSTS_READ = 'sales.costs.read'; // charges, profit: the owner's eyes only
    case CUSTOMERS_READ = 'sales.customers.read';
    case CUSTOMERS_WRITE = 'sales.customers.write';
    case SALES_MANAGE = 'sales.manage'; // settings, confirming a payment, refunding: the owner only
}
