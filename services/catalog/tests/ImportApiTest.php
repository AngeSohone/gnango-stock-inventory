<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Application\Import\Values;
use Gnango\Catalog\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Tests\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;

final class ImportApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.shop.created.v1'](['id' => 'e1', 'data' => ['shop_id' => self::SHOP, 'name' => 'Awa', 'currency' => 'XOF']]);
    }

    /**
     * @param array<string, string> $query
     *
     * @return array{int, array<string, mixed>}
     */
    private function upload(string $file, string $content, array $query = [], string $role = 'owner'): array
    {
        $uri = '/api/v1/imports?'.http_build_query(['filename' => $file] + $query);
        $server = ['CONTENT_TYPE' => 'application/octet-stream'];
        foreach ($this->as($role, self::SHOP) as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $response = $this->kernel->handle(Request::create($uri, 'POST', [], [], [], $server, $content));
        $decoded = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), is_array($decoded) ? $decoded : []];
    }

    private const PRODUCTS = "Produit;Référence;Prix de vente;Couleur;Catégorie;Stock;Prix d'achat;Marque\n"
        ."Wax Hollandais;WAX-1;15 000;Bleu;Tissus;20;9000;Vlisco\n"
        ."Wax Hollandais;WAX-2;16000;Rouge;Tissus;5;;\n"
        ."Pagne;PAG-1;5000;;;;;\n";

    /** @return array<string, mixed> */
    private function products(string $query = ''): array
    {
        return $this->call('GET', '/api/v1/products'.$query, null, $this->as('owner', self::SHOP))[1];
    }

    public function testThePlanWritesNothingUntilItIsApplied(): void
    {
        [$status, $plan] = $this->upload('produits.csv', self::PRODUCTS);
        self::assertSame(200, $status);
        self::assertSame([false, true, 0, 2], [$plan['applied'], $plan['ok'], $plan['errors'], $plan['opening_stock']]);
        self::assertSame(['products' => ['create' => 3]], $plan['counts']);
        self::assertSame('produit', $plan['mappings']['products']['Produit']);
        self::assertSame([], $this->products()['items']);
        self::assertContains('prix_vente', $plan['fields']['products']);
    }

    public function testApplyingCreatesProductsVariantsCategoriesAndTheOpeningStockEvent(): void
    {
        [, $result] = $this->upload('produits.csv', self::PRODUCTS, ['apply' => 'true']);
        self::assertTrue($result['applied']);
        $items = $this->products()['items'];
        self::assertCount(2, $items);
        $wax = array_values(array_filter($items, static fn (array $p): bool => $p['name'] === 'Wax Hollandais'))[0];
        self::assertSame(['WAX-1', 'WAX-2'], array_column($wax['variants'], 'sku'));
        self::assertSame([15000, 16000], array_map(static fn (array $v): int => $v['prices'][0]['amount'], $wax['variants']));
        self::assertSame(['couleur' => 'Bleu'], $wax['variants'][0]['attributes']);
        self::assertSame('Vlisco', $wax['brand']);

        $categories = $this->call('GET', '/api/v1/categories', null, $this->as('owner', self::SHOP))[1]['items'];
        self::assertSame(['Tissus'], array_column($categories, 'name'));
        self::assertSame($categories[0]['id'], $wax['category_id']);

        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertContains('catalog.product.opening-stock.v1', $types);
        $opening = array_values(array_filter($this->events()->published(), static fn ($e): bool => $e->type() === 'catalog.product.opening-stock.v1'))[0];
        self::assertSame(
            [['variant_id' => $wax['variants'][0]['id'], 'quantity' => 20, 'unit_cost' => ['amount' => 9000, 'currency' => 'XOF']], ['variant_id' => $wax['variants'][1]['id'], 'quantity' => 5, 'unit_cost' => null]],
            $opening->data()['lines'],
        );
    }

    public function testImportingAgainUpdatesInsteadOfDuplicating(): void
    {
        $this->upload('produits.csv', self::PRODUCTS, ['apply' => 'true']);
        $again = "Produit;Référence;Prix de vente\nWax Hollandais;WAX-1;17000\nWax Hollandais;WAX-3;18000\n";
        [, $result] = $this->upload('produits.csv', $again, ['apply' => 'true']);
        self::assertSame(['products' => ['update' => 2]], $result['counts']);
        $items = $this->products()['items'];
        self::assertCount(2, $items);
        $wax = array_values(array_filter($items, static fn (array $p): bool => $p['name'] === 'Wax Hollandais'))[0];
        self::assertSame(['WAX-1', 'WAX-2', 'WAX-3'], array_column($wax['variants'], 'sku'));
        self::assertSame(17000, $wax['variants'][0]['prices'][0]['amount']);
        self::assertSame(2, $wax['version'], 'two edits, one announcement, one version');
    }

    public function testAnyErrorStopsTheWholeImport(): void
    {
        $file = "Produit;Référence;Prix de vente\nBon;OK-1;100\nSans prix;KO-1;\nPrix absurde;KO-2;abc\n";
        [$status, $result] = $this->upload('p.csv', $file, ['apply' => 'true']);
        self::assertSame(200, $status);
        self::assertSame([false, false, 2], [$result['applied'], $result['ok'], $result['errors']]);
        $errors = array_values(array_filter($result['rows'], static fn (array $r): bool => $r['action'] === 'error'));
        self::assertSame([3, 4], array_column($errors, 'line'));
        self::assertSame('sale price is empty', $errors[0]['message']);
        self::assertSame([], $this->products()['items'], 'all or nothing');
    }

    public function testAColumnCanBeMappedByHand(): void
    {
        $file = "Libellé court;Tarif\nBoubou;25000\n";
        [$status, $plan] = $this->upload('x.csv', $file, ['kind' => 'products']);
        self::assertSame(422, $status, 'Tarif is not a known synonym of the price');
        $mapping = json_encode(['products' => ['Libellé court' => 'produit', 'Tarif' => 'prix_vente']], JSON_THROW_ON_ERROR);
        [$status, $plan] = $this->upload('x.csv', $file, ['kind' => 'products', 'mapping' => $mapping, 'apply' => 'true']);
        self::assertSame([200, true], [$status, $plan['applied']]);
        self::assertSame(25000, $this->products()['items'][0]['variants'][0]['prices'][0]['amount']);
    }

    public function testCategoriesAndProvidersFiles(): void
    {
        [, $categories] = $this->upload('c.csv', "Catégorie;Catégorie parente\nTissus;\nWax;Tissus\nTissus;\n", ['apply' => 'true']);
        self::assertSame(['categories' => ['create' => 2, 'skip' => 1]], $categories['counts']);
        [, $providers] = $this->upload('f.csv', "Fournisseur;Téléphone;Délai livraison\nGrossiste;+22507000000;4\n", ['apply' => 'true']);
        self::assertTrue($providers['applied']);
        $list = $this->call('GET', '/api/v1/providers', null, $this->as('vendor', self::SHOP))[1]['items'];
        self::assertSame([4, '+22507000000'], [$list[0]['lead_time_days'], $list[0]['phone']]);

        $withProvider = "Produit;Prix;Fournisseur\nCoupon;500;Grossiste\nAutre;100;Inconnu\n";
        [, $plan] = $this->upload('p.csv', $withProvider);
        self::assertSame('error', $plan['rows'][1]['action']);
        self::assertStringContainsString("provider 'Inconnu' does not exist", $plan['rows'][1]['message']);
    }

    public function testOnlyTheOwnerImports(): void
    {
        [$status] = $this->upload('p.csv', self::PRODUCTS, [], 'vendor');
        self::assertSame(403, $status);
    }

    public function testBadFilesAreRefusedWithAClearCode(): void
    {
        foreach ([['p.pdf', 'x'], ['p.csv', '   '], ['p.csv', "foo;bar\n1;2\n"], ['p.xlsx', 'not a zip']] as [$name, $content]) {
            [$status, $error] = $this->upload($name, $content);
            self::assertSame([422, 'INVALID_IMPORT_FILE'], [$status, $error['code']], $name);
        }
        [$status] = $this->upload('p.csv', 'x', ['kind' => 'orders']);
        self::assertSame(422, $status);
        $rows = "Produit;Prix\n".str_repeat("Article;100\n", 2001);
        [, $error] = $this->upload('p.csv', $rows);
        self::assertStringContainsString('at most 2000 rows', $error['message']);
    }

    public function testAWindows1252CsvWithCommasIsRead(): void
    {
        $file = mb_convert_encoding("Produit,Prix\nCafé moulu,1500\n", 'Windows-1252', 'UTF-8');
        [$status, $plan] = $this->upload('p.csv', $file, ['apply' => 'true']);
        self::assertSame([200, true], [$status, $plan['applied']]);
        self::assertSame('Café moulu', $this->products()['items'][0]['name']);
    }

    public function testAnExcelWorkbookWithTheTemplateSheets(): void
    {
        $xlsx = $this->xlsx([
            'Catégories' => [['Catégorie'], ['Tissus']],
            'Fournisseurs' => [['Nom', 'Téléphone'], ['Grossiste', 22507000000]],
            'Produits' => [['Produit', 'Référence', 'Prix de vente', 'Catégorie', 'Fournisseur', 'Stock'], ['Wax', 'WAX-1', 12500, 'Tissus', 'Grossiste', 3]],
        ]);
        [$status, $result] = $this->upload('modele.xlsx', $xlsx, ['apply' => 'true']);
        self::assertSame(200, $status, json_encode($result));
        self::assertSame(['categories' => ['create' => 1], 'providers' => ['create' => 1], 'products' => ['create' => 1]], $result['counts']);
        $product = $this->products()['items'][0];
        self::assertSame(12500, $product['variants'][0]['prices'][0]['amount']);
        self::assertNotNull($product['provider_id']);
        self::assertNotNull($product['category_id']);
    }

    public function testNumbersAndMoneyAreParsedTheWayPeopleWriteThem(): void
    {
        self::assertSame('1234.50', Values::decimal('1 234,50 €'));
        self::assertSame('1234.5', Values::decimal('1.234,5'));
        self::assertSame('1234.5', Values::decimal('1,234.5'));
        self::assertSame(1250, Values::money('12,5', Currency::EUR)->amount);
        self::assertSame(1001, Values::money('10.005', Currency::EUR)->amount, 'rounded half up');
        self::assertSame(15000, Values::money('15000 FCFA', Currency::XOF)->amount);
        self::assertSame(3, Values::wholeNumber('3.0', 'X', 'x'));
        self::assertTrue(Values::bool('Oui'));
        self::assertFalse(Values::bool('non'));
        $this->expectException(\Gnango\Catalog\Domain\CatalogError::class);
        Values::decimal('abc');
    }

    /** @param array<string, list<list<string|int>>> $sheets */
    private function xlsx(array $sheets): string
    {
        $path = tempnam(sys_get_temp_dir(), 'x');
        self::assertNotFalse($path);
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $workbook = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rels = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $n = 0;
        foreach ($sheets as $name => $rows) {
            ++$n;
            $workbook .= sprintf('<sheet name="%s" sheetId="%d" r:id="rId%d"/>', htmlspecialchars($name), $n, $n);
            $rels .= sprintf('<Relationship Id="rId%d" Target="worksheets/sheet%d.xml"/>', $n, $n);
            $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
            foreach ($rows as $r => $row) {
                $xml .= sprintf('<row r="%d">', $r + 1);
                foreach ($row as $c => $value) {
                    $ref = chr(65 + $c).($r + 1);
                    $xml .= is_int($value)
                        ? sprintf('<c r="%s"><v>%d</v></c>', $ref, $value)
                        : sprintf('<c r="%s" t="inlineStr"><is><t>%s</t></is></c>', $ref, htmlspecialchars($value));
                }
                $xml .= '</row>';
            }
            $zip->addFromString("xl/worksheets/sheet{$n}.xml", $xml.'</sheetData></worksheet>');
        }
        $zip->addFromString('xl/workbook.xml', $workbook.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', $rels.'</Relationships>');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
