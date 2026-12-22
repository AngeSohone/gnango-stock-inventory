<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Domain\CatalogError;
use Gnango\Catalog\Domain\Discount;
use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    private function spec(?string $sku = null, int $price = 15000, ?string $qr = null): VariantSpec
    {
        return new VariantSpec([Money::of($price, 'XOF')], $sku, qrCode: $qr);
    }

    public function testAProductRecordsItsCreationAndNormalisesReferences(): void
    {
        $product = Product::create('shop-1', 'Wax', [$this->spec(' wax-1 ')], new \DateTimeImmutable(), Currency::XOF);
        self::assertSame(['WAX-1'], $product->skus());
        $event = $product->pullEvents()[0];
        self::assertSame('catalog.product.created.v1', $event->type());
        self::assertSame(1, $product->version());
        // the legacy fields sales and inventory read are still there
        $data = $event->data();
        self::assertSame($product->id, $data['product_id']);
        self::assertSame('WAX-1', $data['variants'][0]['sku']);
    }

    public function testAReferenceIsGeneratedWhenMissing(): void
    {
        $product = Product::create('shop-1', 'Wax Hollandais', [$this->spec()], new \DateTimeImmutable(), Currency::XOF);
        self::assertMatchesRegularExpression('/^WAXH-[A-Z0-9]{5}$/', $product->skus()[0]);
    }

    public function testNeedsAVariantAndUniqueReferences(): void
    {
        $this->expectException(CatalogError::class);
        Product::create('shop-1', 'Wax', [], new \DateTimeImmutable(), Currency::XOF);
    }

    public function testDuplicateReferencesInOneProduct(): void
    {
        $this->expectException(AlreadyExists::class);
        Product::create('shop-1', 'Wax', [$this->spec('A1'), $this->spec('a1')], new \DateTimeImmutable(), Currency::XOF);
    }

    public function testThePriceInTheShopCurrencyIsRequired(): void
    {
        $this->expectException(CatalogError::class);
        Product::create('shop-1', 'Wax', [new VariantSpec([Money::of(10, 'EUR')])], new \DateTimeImmutable(), Currency::XOF);
    }

    public function testUpdatesBumpTheVersionAndAnnounce(): void
    {
        $product = Product::create('shop-1', 'Wax', [$this->spec('A1')], new \DateTimeImmutable(), Currency::XOF);
        $product->pullEvents();
        $product->update(['name' => 'Wax Vlisco', 'brand' => 'Vlisco', 'tax_rate' => 18, 'discount' => ['percent' => 10]], Currency::XOF);
        self::assertSame(2, $product->version());
        self::assertSame('18.00', $product->taxRate());
        self::assertSame('catalog.product.updated.v1', $product->pullEvents()[0]->type());
    }

    public function testUnknownFieldsAndTooManyImagesAreRefused(): void
    {
        $product = Product::create('shop-1', 'Wax', [$this->spec('A1')], new \DateTimeImmutable(), Currency::XOF);
        try {
            $product->update(['colour' => 'red']);
            self::fail('unknown field');
        } catch (CatalogError $e) {
            self::assertSame('UNKNOWN_FIELD', $e->code());
        }
        $this->expectException(CatalogError::class);
        $product->update(['images' => ['a', 'b', 'c', 'd', 'e']]);
    }

    public function testACostRecordedByStockDoesNotBumpTheVersion(): void
    {
        $product = Product::create('shop-1', 'Wax', [$this->spec('A1')], new \DateTimeImmutable(), Currency::XOF);
        $variantId = $product->variants()[0]->id;
        self::assertTrue($product->recordCost($variantId, Money::of(9000, 'XOF')));
        self::assertFalse($product->recordCost($variantId, Money::of(9000, 'XOF')));
        self::assertSame(1, $product->version());
        self::assertNull($product->toArray(false)['variants'][0]['cost_price']);
        self::assertSame(['amount' => 9000, 'currency' => 'XOF'], $product->toArray(true)['variants'][0]['cost_price']);
    }

    public function testArchiveKeepsTheProductButDeactivatesIt(): void
    {
        $product = Product::create('shop-1', 'Wax', [$this->spec('A1')], new \DateTimeImmutable(), Currency::XOF);
        $product->pullEvents();
        $product->archive();
        self::assertFalse($product->active());
        self::assertSame('catalog.product.archived.v1', $product->pullEvents()[0]->type());
    }

    public function testADiscountIsAPercentBetween1And100(): void
    {
        self::assertSame(25, Discount::check(['percent' => 25])['percent']);
        $this->expectException(CatalogError::class);
        Discount::check(['percent' => 120]);
    }
}
