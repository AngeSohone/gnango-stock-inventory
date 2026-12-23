<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Expense;
use Gnango\Sales\Domain\ExpenseCategory;

/** The shop's charges (rent, salaries, transport...): what the owner spends besides the stock, so the monthly report shows the result after charges. Business plan, owner only. */
final readonly class Expenses
{
    public const PAGE_MAX = 500;

    public function __construct(private ExpenseRepository $expenses, private Analytics $analytics, private UnitOfWork $unitOfWork)
    {
    }

    public function record(Actor $actor, \DateTimeImmutable $spentOn, ExpenseCategory $category, string $label, int $amount): Expense
    {
        $actor->require(Permission::COST_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($actor, $shopId, $spentOn, $category, $label, $amount): Expense {
            $currency = $this->analytics->requireAnalytics($shopId);
            $expense = Expense::record($shopId, $spentOn, $category, $label, new Money($amount, $currency), $actor->userId);
            $this->expenses->add($expense);

            return $expense;
        });
    }

    /** @return list<Expense> from `$from` (included) to `$to` (excluded), newest first */
    public function list(Actor $actor, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $actor->require(Permission::COST_READ);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $from, $to): array {
            $this->analytics->requireAnalytics($shopId);

            return $this->expenses->between($shopId, $from, $to, self::PAGE_MAX);
        });
    }

    public function delete(Actor $actor, string $id): void
    {
        $actor->require(Permission::COST_READ);
        $shopId = $actor->shop();
        $this->unitOfWork->transactional($shopId, function () use ($shopId, $id): void {
            $this->analytics->requireAnalytics($shopId);
            if ($this->expenses->get($shopId, $id) === null) {
                throw new NotFound('charge not found');
            }
            $this->expenses->delete($shopId, $id);
        });
    }
}
