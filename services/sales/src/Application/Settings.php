<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\ShopProfile;

/** The shop's selling settings: VAT, delivery fees, how the owner is paid directly. */
final readonly class Settings
{
    public function __construct(private ProfileRepository $profiles, private UnitOfWork $unitOfWork)
    {
    }

    public function get(Actor $actor): ShopProfile
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): ShopProfile => $this->profiles->get($shop) ?? throw new NotFound('this shop is not known to sales yet'));
    }

    /** @param array{holder?: string, account?: string, bic?: string}|null $bank */
    public function update(Actor $actor, int $taxBp, int $deliveryFee, ?int $freeDeliveryFrom, ?int $expressFee, ?string $paypal, ?array $bank): ShopProfile
    {
        $actor->require(Permission::SALES_MANAGE);
        $shop = $actor->shop();
        if ($taxBp < 0 || $taxBp > 10000) {
            throw new InvalidValue('the VAT rate is between 0 and 100 %', 'tax_rate');
        }
        foreach (['delivery_fee' => $deliveryFee, 'free_delivery_from' => $freeDeliveryFrom, 'express_fee' => $expressFee] as $field => $amount) {
            if ($amount !== null && $amount < 0) {
                throw new InvalidValue("{$field} cannot be negative", $field);
            }
        }
        $paypal = $paypal === null ? null : trim($paypal);
        if ($paypal === '') {
            $paypal = null;
        }
        // a paypal.me style link (https) or the PayPal email address
        if ($paypal !== null && (mb_strlen($paypal) > 200 || (!str_starts_with($paypal, 'https://') && filter_var($paypal, FILTER_VALIDATE_EMAIL) === false))) {
            throw new InvalidValue('paypal is an https link or an email address', 'paypal');
        }
        if ($bank !== null) {
            $bank = ['holder' => mb_substr(trim($bank['holder'] ?? ''), 0, 70), 'account' => strtoupper((string) preg_replace('/\s+/', '', $bank['account'] ?? '')), 'bic' => strtoupper(trim($bank['bic'] ?? ''))];
            if ($bank['account'] === '' || mb_strlen($bank['account']) > 40) {
                $bank = null;
            }
        }

        return $this->unitOfWork->transactional($shop, function () use ($shop, $taxBp, $deliveryFee, $freeDeliveryFrom, $expressFee, $paypal, $bank): ShopProfile {
            $current = $this->profiles->get($shop) ?? throw new NotFound('this shop is not known to sales yet');
            $next = new ShopProfile($shop, $current->name, $current->currency, $taxBp, $deliveryFee, $freeDeliveryFrom, $expressFee, $paypal, $bank);
            $this->profiles->updateSettings($next);

            return $next;
        });
    }
}
