<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

use Gnango\Catalog\Application\CategoryRepository;
use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Application\ProviderRepository;
use Gnango\Catalog\Application\ShopSettingsRepository;
use Gnango\Catalog\Domain\CatalogError;
use Gnango\Catalog\Domain\Category;
use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\Provider;
use Gnango\Catalog\Domain\Variant;
use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\DomainError;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/**
 * Import categories, providers and products from a CSV or Excel file. Headers are matched by synonyms (French or English,
 * accents and case ignored) and the owner can fix the mapping. The file is first *planned* against what the shop already has
 * (nothing is written): every row becomes create / update / skip / error with its line number. Only a plan without any error can
 * be applied, and it is applied in one transaction (all or nothing).
 *
 * So that importing again updates instead of duplicating, a product is found by the reference (SKU), then the barcode or QR code
 * of one of its rows, then its exact name; inside it, a variant by reference, then barcode, then identical attributes. Rows
 * sharing a product name are the variants of one product.
 *
 * `stock_initial` and `prix_achat` (opening stock and purchase cost) are not catalog data: they leave with the import as
 * `catalog.product.opening-stock.v1`, which inventory applies to variants that never had a stock movement.
 */
final readonly class CatalogImport
{
    public function __construct(
        private ProductRepository $products,
        private CategoryRepository $categories,
        private ProviderRepository $providers,
        private ShopSettingsRepository $settings,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * @param list<Table>                           $tables
     * @param ?array<string, array<string, string>> $mappings kind => header => field
     *
     * @return array{Plan, bool} the plan, and whether it was applied (only a plan with no error is, and only when asked)
     */
    public function __invoke(Actor $actor, array $tables, ?array $mappings, bool $apply): array
    {
        $actor->require(Permission::CATALOG_WRITE);
        foreach ($tables as $table) {
            if ($table->kind === Fields::PROVIDERS) {
                $actor->require(Permission::PROVIDERS_WRITE);
            }
        }
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $tables, $mappings, $apply): array {
            $plan = $this->plan($shop, $tables, $mappings);
            if (!$apply || !$plan->ok()) {
                return [$plan, false];
            }
            foreach ($plan->newCategories as $category) {
                $this->categories->add($category);
                $this->events->publish($category->pullEvents());
            }
            foreach ($plan->newProviders as $provider) {
                $this->providers->add($provider);
                $this->events->publish($provider->pullEvents());
            }
            foreach ($plan->changedProviders as $provider) {
                $this->providers->update($provider);
                $this->events->publish($provider->pullEvents());
            }
            foreach ($plan->newProducts as $product) {
                $this->products->add($product);
                $this->events->publish($product->pullEvents());
            }
            foreach ($plan->changedProducts as $product) {
                $this->products->update($product);
                $this->events->publish($product->pullEvents());
            }

            return [$plan, true];
        });
    }

    /**
     * @param list<Table>                           $tables
     * @param ?array<string, array<string, string>> $mappings
     */
    private function plan(string $shop, array $tables, ?array $mappings): Plan
    {
        $plan = new Plan();
        $settings = $this->settings->get($shop);
        $currency = $settings === null ? Currency::XOF : (Currency::tryFrom($settings['currency']) ?? Currency::XOF);
        $categories = [];
        foreach ($this->categories->all($shop) as $category) {
            $categories[Fields::fold($category->name())] = $category;
        }
        $providers = [];
        foreach ($this->providers->search($shop, null, null, 10_000) as $provider) {
            $providers[Fields::fold($provider->name())] = $provider;
        }
        $byKind = [];
        foreach ($tables as $table) {
            $byKind[$table->kind] = $table;
        }
        foreach (Fields::KINDS as $kind) { // later kinds may refer to earlier ones
            $table = $byKind[$kind] ?? null;
            if ($table === null) {
                continue;
            }
            $use = $mappings[$kind] ?? Fields::automap($kind, $table->headers);
            $plan->mappings[$kind] = $use;
            $plan->unmapped[$kind] = array_values(array_filter($table->headers, static fn (string $h): bool => !isset($use[$h])));
            if (!in_array(Fields::REQUIRED[$kind], $use, true)) {
                throw new CatalogError("no column for '".Fields::REQUIRED[$kind]."' in the {$kind} file: map one", 'INVALID_IMPORT_FILE');
            }
            $cells = $this->cells($table, $use);
            match ($kind) {
                Fields::CATEGORIES => $this->categoriesOf($shop, $plan, $categories, $cells),
                Fields::PROVIDERS => $this->providersOf($shop, $plan, $providers, $cells),
                default => $this->productsOf($shop, $plan, $currency, $categories, $providers, $cells),
            };
        }

        return $plan;
    }

    /**
     * @param array<string, string> $use
     *
     * @return list<array{int, array<string, string>}>
     */
    private function cells(Table $table, array $use): array
    {
        $out = [];
        foreach ($table->rows as $row) {
            $mapped = [];
            foreach ($row['cells'] as $header => $value) {
                if (isset($use[$header]) && $value !== '') {
                    $mapped[$use[$header]] = $value;
                }
            }
            $out[] = [$row['line'], $mapped];
        }

        return $out;
    }

    /**
     * @param array<string, Category>                 $categories
     * @param list<array{int, array<string, string>}> $cells
     */
    private function categoriesOf(string $shop, Plan $plan, array &$categories, array $cells): void
    {
        foreach ($cells as [$line, $row]) {
            $name = $row['categorie'] ?? '';
            try {
                if ($name === '') {
                    throw new CatalogError('category name is empty', 'NAME_REQUIRED');
                }
                $parent = null;
                if (isset($row['categorie_parente'])) {
                    $parent = $categories[Fields::fold($row['categorie_parente'])] ?? throw new CatalogError("parent category '{$row['categorie_parente']}' not found", 'NOT_FOUND');
                }
                if (isset($categories[Fields::fold($name)])) {
                    $plan->add(Fields::CATEGORIES, $line, $name, Plan::SKIP, 'already exists');
                    continue;
                }
                $category = Category::create($shop, $name, $parent);
            } catch (DomainError $e) {
                $plan->add(Fields::CATEGORIES, $line, $name, Plan::ERROR, $e->getMessage());
                continue;
            }
            $categories[Fields::fold($name)] = $category;
            $plan->newCategories[] = $category;
            $plan->add(Fields::CATEGORIES, $line, $name, Plan::CREATE);
        }
    }

    /**
     * @param array<string, Provider>                 $providers
     * @param list<array{int, array<string, string>}> $cells
     */
    private function providersOf(string $shop, Plan $plan, array &$providers, array $cells): void
    {
        $touched = [];
        foreach ($cells as [$line, $row]) {
            $name = $row['nom'] ?? '';
            try {
                if ($name === '') {
                    throw new CatalogError('provider name is empty', 'NAME_REQUIRED');
                }
                $details = $this->providerDetails($row);
                $existing = $providers[Fields::fold($name)] ?? null;
                if ($existing === null) {
                    $provider = Provider::create($shop, $name, $details);
                    $providers[Fields::fold($name)] = $provider;
                    $plan->newProviders[] = $provider;
                    $touched[$provider->id] = true;
                    $plan->add(Fields::PROVIDERS, $line, $name, Plan::CREATE);
                } elseif (isset($touched[$existing->id])) {
                    $plan->add(Fields::PROVIDERS, $line, $name, Plan::SKIP, 'listed twice in the file'); // the first row wins: one change, one version
                } elseif ($details !== []) {
                    $existing->update($details);
                    $plan->changedProviders[] = $existing;
                    $touched[$existing->id] = true;
                    $plan->add(Fields::PROVIDERS, $line, $name, Plan::UPDATE);
                } else {
                    $plan->add(Fields::PROVIDERS, $line, $name, Plan::SKIP, 'already exists');
                }
            } catch (DomainError $e) {
                $plan->add(Fields::PROVIDERS, $line, $name, Plan::ERROR, $e->getMessage());
            }
        }
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, mixed>
     */
    private function providerDetails(array $row): array
    {
        $details = [];
        foreach (['contact' => 'contact_name', 'telephone' => 'phone', 'email' => 'email', 'adresse' => 'address', 'conditions_paiement' => 'payment_terms', 'notes' => 'notes'] as $column => $attribute) {
            if (isset($row[$column])) {
                $details[$attribute] = $row[$column];
            }
        }
        if (isset($row['delai_livraison_jours'])) {
            $details['lead_time_days'] = Values::wholeNumber($row['delai_livraison_jours'], 'INVALID_LEAD_TIME', 'lead time is a whole number of days');
        }
        if (isset($row['actif'])) {
            $details['active'] = Values::bool($row['actif']);
        }

        return $details;
    }

    /**
     * @param array<string, Category>                 $categories
     * @param array<string, Provider>                 $providers
     * @param list<array{int, array<string, string>}> $cells
     */
    private function productsOf(string $shop, Plan $plan, Currency $currency, array &$categories, array $providers, array $cells): void
    {
        /** @var array<string, list<array{int, array<string, string>}>> $groups */
        $groups = [];
        foreach ($cells as [$line, $row]) {
            if (!isset($row['produit'])) {
                $plan->add(Fields::PRODUCTS, $line, '', Plan::ERROR, 'product name is empty');
                continue;
            }
            $groups[Fields::fold($row['produit'])][] = [$line, $row];
        }
        $matched = [];
        $usedSkus = [];
        foreach ($groups as $rows) {
            $name = $rows[0][1]['produit'];
            $lines = array_map(static fn (array $r): int => $r[0], $rows);
            try {
                $existing = $this->find($shop, $rows);
                $details = $this->details($shop, $plan, $categories, $providers, $rows[0][1]);
                $variants = [];
                if ($existing === null) {
                    $product = Product::create($shop, $name, array_map(fn (array $r): VariantSpec => $this->spec($currency, $r[1]), $rows), $this->clock->now(), $currency, $details);
                    $variants = $product->variants();
                    $action = Plan::CREATE;
                } else {
                    if (isset($matched[$existing->id])) {
                        throw new CatalogError("'{$existing->name()}' is already matched by another product of the file", 'DUPLICATE_PRODUCT');
                    }
                    $matched[$existing->id] = true;
                    $product = $existing;
                    $from = $product->version();
                    if ($details !== []) {
                        $product->update($details, $currency);
                    }
                    foreach ($rows as [, $row]) {
                        $variant = $this->matchVariant($product, $row);
                        $variants[] = $variant === null
                            ? $product->addVariant($this->spec($currency, $row), $currency)
                            : $product->updateVariant($variant->id, $this->spec($currency, $row, $variant), $currency);
                    }
                    $product->consolidate($from); // one announcement carrying the final state, not one per edit
                    $action = Plan::UPDATE;
                }
                $this->checkUnique($shop, $product, $usedSkus);
                $openings = [];
                foreach ($rows as $i => [, $row]) {
                    $opening = $this->opening($currency, $row, $variants[$i]);
                    if ($opening !== null) {
                        $openings[] = $opening;
                    }
                }
                if ($openings !== []) {
                    $product->declareOpeningStock($openings);
                    $plan->openingStock += count($openings);
                }
            } catch (DomainError $e) {
                foreach ($lines as $line) {
                    $plan->add(Fields::PRODUCTS, $line, $name, Plan::ERROR, $e->getMessage());
                }
                continue;
            }
            if ($action === Plan::CREATE) {
                $plan->newProducts[] = $product;
            } else {
                $plan->changedProducts[] = $product;
            }
            foreach ($lines as $line) {
                $plan->add(Fields::PRODUCTS, $line, $name, $action);
            }
        }
    }

    /** @param list<array{int, array<string, string>}> $rows */
    private function find(string $shop, array $rows): ?Product
    {
        $found = [];
        foreach ($rows as [, $row]) {
            foreach ([$row['reference'] ?? null, $row['code_barres'] ?? null, $row['qr_code'] ?? null] as $code) {
                if ($code !== null && ($product = $this->products->byCode($shop, $code)) !== null) {
                    $found[$product->id] = $product;
                }
            }
        }
        $name = $rows[0][1]['produit'];
        if ($found === []) {
            foreach ($this->products->search($shop, $name, null, null, null, 50) as $product) {
                if (Fields::fold($product->name()) === Fields::fold($name)) {
                    $found[$product->id] = $product;
                }
            }
        }
        if (count($found) > 1) {
            $names = array_map(static fn (Product $p): string => $p->name(), $found);
            sort($names);
            throw new CatalogError('the references of these rows belong to several existing products: '.implode(', ', $names), 'AMBIGUOUS_MATCH');
        }

        return $found === [] ? null : reset($found);
    }

    /** @param array<string, string> $row */
    private function spec(Currency $base, array $row, ?Variant $current = null): VariantSpec
    {
        $currency = isset($row['devise']) ? (Currency::tryFrom(strtoupper($row['devise'])) ?? throw new CatalogError("unsupported currency '{$row['devise']}'", 'INVALID_CURRENCY')) : $base;
        $prices = $current === null ? [] : array_values($current->prices);
        if (isset($row['prix_vente'])) {
            $prices = [...array_filter($prices, static fn (Money $p): bool => $p->currency !== $currency), Values::money($row['prix_vente'], $currency)];
        } elseif ($current === null) {
            throw new CatalogError('sale price is empty', 'PRICE_REQUIRED');
        }

        return new VariantSpec(
            $prices,
            $row['reference'] ?? $current?->sku->value,
            $row['code_barres'] ?? $current?->barcode?->value,
            Values::attributes($row) ?: ($current === null ? [] : $current->attributes),
            isset($row['stock_min']) ? Values::wholeNumber($row['stock_min'], 'INVALID_MIN_STOCK', 'minimum stock is a whole number') : ($current->minStock ?? 0),
            isset($row['actif']) ? Values::bool($row['actif']) : ($current->active ?? true),
            $row['qr_code'] ?? $current?->qrCode?->value,
            $current?->title,
        );
    }

    /**
     * Product-level fields the first row of the product sets (only those that are filled in).
     *
     * @param array<string, Category> $categories
     * @param array<string, Provider> $providers
     * @param array<string, string>   $row
     *
     * @return array<string, mixed>
     */
    private function details(string $shop, Plan $plan, array &$categories, array $providers, array $row): array
    {
        $details = [];
        if (isset($row['marque'])) {
            $details['brand'] = $row['marque'];
        }
        if (isset($row['description'])) {
            $details['description'] = $row['description'];
        }
        if (isset($row['unite'])) {
            $details['unit'] = Values::unit($row['unite']);
        }
        if (isset($row['tva'])) {
            $details['tax_rate'] = Values::decimal($row['tva']);
        }
        if (isset($row['categorie'])) {
            $key = Fields::fold($row['categorie']);
            if (!isset($categories[$key])) { // a category named only in the product file is created
                $categories[$key] = Category::create($shop, $row['categorie']);
                $plan->newCategories[] = $categories[$key];
            }
            $details['category_id'] = $categories[$key]->id;
        }
        if (isset($row['fournisseur'])) {
            $provider = $providers[Fields::fold($row['fournisseur'])] ?? throw new CatalogError("provider '{$row['fournisseur']}' does not exist: add it to the providers first", 'PROVIDER_NOT_FOUND');
            $details['provider_id'] = $provider->id;
        }

        return $details;
    }

    /** @param array<string, string> $row */
    private function matchVariant(Product $product, array $row): ?Variant
    {
        $sku = strtoupper(trim($row['reference'] ?? ''));
        foreach ($product->variants() as $variant) {
            if ($sku !== '' && $variant->sku->value === $sku) {
                return $variant;
            }
            if (isset($row['code_barres']) && $variant->barcode?->value === $row['code_barres']) {
                return $variant;
            }
        }
        if ($sku === '' && !isset($row['code_barres'])) {
            $wanted = array_change_key_case(Values::attributes($row));
            foreach ($product->variants() as $variant) {
                if ($variant->attributes == $wanted) {
                    return $variant;
                }
            }
        }

        return null;
    }

    /**
     * The stock on hand and purchase cost a row declares for its variant, if any.
     *
     * @param array<string, string> $row
     *
     * @return ?array{variant_id: string, quantity: ?int, unit_cost: ?array{amount: int, currency: string}}
     */
    private function opening(Currency $base, array $row, Variant $variant): ?array
    {
        if (!isset($row['stock_initial']) && !isset($row['prix_achat'])) {
            return null;
        }
        $quantity = isset($row['stock_initial']) ? Values::wholeNumber($row['stock_initial'], 'INVALID_STOCK', 'initial stock must be a whole number, zero or more') : null;
        $cost = null;
        if (isset($row['prix_achat'])) {
            $currency = isset($row['devise']) ? (Currency::tryFrom(strtoupper($row['devise'])) ?? $base) : $base;
            $cost = Values::money($row['prix_achat'], $currency)->toArray();
        }
        if (($quantity === null || $quantity === 0) && $cost === null) {
            return null;
        }

        return ['variant_id' => $variant->id, 'quantity' => $quantity, 'unit_cost' => $cost];
    }

    /** @param array<string, true> $used references already claimed by another product of the file */
    private function checkUnique(string $shop, Product $product, array &$used): void
    {
        $skus = $product->skus();
        $duplicated = array_values(array_filter($skus, static fn (string $s): bool => isset($used[$s])));
        if ($duplicated !== []) {
            throw new CatalogError('references listed in several products of the file: '.implode(', ', $duplicated), 'DUPLICATE_SKU');
        }
        $taken = $this->products->takenSkus($shop, $skus, $product->id);
        if ($taken !== []) {
            sort($taken);
            throw new CatalogError('references already used by another product: '.implode(', ', $taken), 'DUPLICATE_SKU');
        }
        $qr = $product->qrCodes();
        $takenQr = $qr === [] ? [] : $this->products->takenQrCodes($shop, $qr, $product->id);
        if ($takenQr !== []) {
            sort($takenQr);
            throw new CatalogError('QR codes already used by another product: '.implode(', ', $takenQr), 'DUPLICATE_QR_CODE');
        }
        foreach ($skus as $sku) {
            $used[$sku] = true;
        }
    }
}
