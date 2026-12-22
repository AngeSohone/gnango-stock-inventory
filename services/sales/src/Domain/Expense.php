<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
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
        public ?string $createdBy,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    public static function record(string $shopId, \DateTimeImmutable $spentOn, ExpenseCategory $category, string $label, Money $amount, ?string $by, \DateTimeImmutable $now): self
    {
        if ($amount->amount <= 0) {
            throw new InvalidValue('the amount of a charge must be positive', 'amount');
        }
        $label = mb_substr(trim($label), 0, 120);

        return new self(Ids::new(), $shopId, $spentOn->setTime(0, 0), $category, $label === '' ? $category->value : $label, $amount, $by, $now);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'spent_on' => $this->spentOn->format('Y-m-d'),
            'category' => $this->category->value,
            'label' => $this->label,
            'amount' => $this->amount->toArray(),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
