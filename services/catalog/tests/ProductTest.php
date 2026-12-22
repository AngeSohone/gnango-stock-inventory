<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\Variant;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Money;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    private function variant(string $sku): Variant
    {
        return Variant::create($sku, null, Money::of(15000, 'XOF'));
    }

    public function testAProductRecordsItsCreationAndNormalisesReferences(): void
    {
        $product = Product::create('shop-1', 'Wax', [$this->variant(' wax-1 ')], new \DateTimeImmutable());
        self::assertSame(['WAX-1'], $product->skus());
        self::assertSame('catalog.product.created.v1', $product->pullEvents()[0]->type());
    }

    public function testNeedsAVariantAndUniqueReferences(): void
    {
        $this->expectException(InvalidValue::class);
        Product::create('shop-1', 'Wax', [], new \DateTimeImmutable());
    }

    public function testDuplicateReferences(): void
    {
        $this->expectException(InvalidValue::class);
        Product::create('shop-1', 'Wax', [$this->variant('A1'), $this->variant('a1')], new \DateTimeImmutable());
    }
}
