<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** A charge of the shop (rent, salaries, transport...), entered by the owner: the "charges" of the monthly report. Supplies are not entered here, they come from the stock. */
final readonly class Expense
{
    public function __construct(
        public string $id,
        public string $shopId,
        public \DateTimeImmutable $spentOn,
        public ExpenseCategory $category,
        public string $label,
        public Money $amount,
        public ?string $createdBy = null,
    ) {
    }

    public static function record(string $shopId, \DateTimeImmutable $spentOn, ExpenseCategory $category, string $label, Money $amount, string $by): self
    {
        if ($amount->amount <= 0) {
            throw SalesError::field('the amount of a charge must be positive', 'INVALID_EXPENSE', 'amount_minor');
        }
        $label = mb_substr(trim($label), 0, 120);

        return new self(Ids::new(), $shopId, $spentOn->setTime(0, 0), $category, $label === '' ? $category->value : $label, $amount, $by);
    }
}
