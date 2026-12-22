<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Expense;
use Gnango\Sales\Domain\ExpenseCategory;

/** The shop's charges: the owner's eyes only. */
final readonly class Expenses
{
    public const PAGE_MAX = 500;

    public function __construct(private ExpenseRepository $expenses, private ProfileRepository $profiles, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    public function record(Actor $actor, \DateTimeImmutable $spentOn, ExpenseCategory $category, string $label, int $amount): Expense
    {
        $actor->require(Permission::COSTS_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $spentOn, $category, $label, $amount): Expense {
            $profile = $this->profiles->get($shop) ?? throw new NotFound('this shop is not known to sales yet');
            $expense = Expense::record($shop, $spentOn, $category, $label, new Money($amount, $profile->currency), $actor->userId, $this->clock->now());
            $this->expenses->add($expense);

            return $expense;
        });
    }

    /** @return list<Expense> from `$from` to `$to` (both included) */
    public function list(Actor $actor, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $actor->require(Permission::COSTS_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): array => $this->expenses->between($shop, $from, $to->modify('+1 day'), self::PAGE_MAX));
    }

    public function delete(Actor $actor, string $id): void
    {
        $actor->require(Permission::COSTS_READ);
        $shop = $actor->shop();
        $this->unitOfWork->transactional($shop, function () use ($shop, $id): void {
            $this->expenses->delete($shop, $id) || throw new NotFound('charge not found');
        });
    }
}
