<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

/** The columns the importer understands, and the synonyms (French or English, accents and case ignored) that map a header to them. */
final class Fields
{
    public const CATEGORIES = 'categories';
    public const PROVIDERS = 'providers';
    public const PRODUCTS = 'products';
    public const KINDS = [self::CATEGORIES, self::PROVIDERS, self::PRODUCTS];

    public const REQUIRED = [self::CATEGORIES => 'categorie', self::PROVIDERS => 'nom', self::PRODUCTS => 'produit'];
    /** The sheets of Gnango's Excel template, as folded names. */
    public const SHEETS = [self::CATEGORIES => 'categories', self::PROVIDERS => 'fournisseurs', self::PRODUCTS => 'produits'];

    private const SYNONYMS = [
        self::CATEGORIES => [
            'categorie' => ['categorie', 'category', 'nom', 'name', 'famille', 'rayon'],
            'categorie_parente' => ['categorie_parente', 'parent', 'parent_category', 'categorie_mere'],
        ],
        self::PROVIDERS => [
            'nom' => ['nom', 'name', 'fournisseur', 'supplier', 'provider', 'vendor', 'raison_sociale'],
            'contact' => ['contact', 'contact_name', 'personne', 'interlocuteur'],
            'telephone' => ['telephone', 'tel', 'phone', 'mobile', 'whatsapp'],
            'email' => ['email', 'e_mail', 'mail', 'courriel'],
            'adresse' => ['adresse', 'address'],
            'conditions_paiement' => ['conditions_paiement', 'payment_terms', 'paiement'],
            'delai_livraison_jours' => ['delai_livraison_jours', 'delai_livraison', 'delai', 'lead_time'],
            'notes' => ['notes', 'note', 'remarques', 'comment', 'comments'],
            'actif' => ['actif', 'active'],
        ],
        self::PRODUCTS => [
            'produit' => ['produit', 'nom', 'nom_du_produit', 'name', 'product', 'product_name', 'product_title', 'title', 'titre', 'designation', 'article', 'libelle'],
            'categorie' => ['categorie', 'category', 'famille', 'rayon'],
            'marque' => ['marque', 'brand'],
            'description' => ['description', 'desc', 'details'],
            'unite' => ['unite', 'unit'],
            'reference' => ['reference', 'ref', 'sku', 'seller_sku', 'sku_id', 'code_article', 'code'],
            'code_barres' => ['code_barres', 'code_barre', 'codebarres', 'barcode', 'ean', 'gtin', 'upc'],
            'qr_code' => ['qr_code', 'qr'],
            'taille' => ['taille', 'size'],
            'couleur' => ['couleur', 'color', 'colour'],
            'autres_attributs' => ['autres_attributs', 'attributs', 'attributes'],
            'prix_vente' => ['prix_vente', 'prix_de_vente', 'prix', 'pv', 'price', 'sale_price', 'selling_price', 'retail_price'],
            'devise' => ['devise', 'currency', 'monnaie'],
            'prix_achat' => ['prix_achat', 'prix_d_achat', 'pa', 'cost', 'cost_price', 'purchase_price'],
            'stock_initial' => ['stock_initial', 'stock', 'quantite', 'quantity', 'qty', 'inventory'],
            'stock_min' => ['stock_min', 'stock_minimum', 'seuil', 'min_stock', 'reorder_level'],
            'fournisseur' => ['fournisseur', 'supplier', 'provider', 'vendor'],
            'tva' => ['tva', 'vat', 'tax', 'tax_rate'],
            'actif' => ['actif', 'active'],
        ],
    ];

    /** Lower case, no accents, every run of non-alphanumerics becomes `_`. */
    public static function fold(string $text): string
    {
        $plain = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($text));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $plain), '_');
    }

    /** @return array<string, list<string>> kind => the fields a header can be mapped to */
    public static function all(): array
    {
        return array_map(static fn (array $fields): array => array_keys($fields), self::SYNONYMS);
    }

    /**
     * @param list<string> $headers
     *
     * @return array<string, string> header => field; the first header wins a field, unmatched headers are left out
     */
    public static function automap(string $kind, array $headers): array
    {
        $mapping = [];
        $taken = [];
        foreach ($headers as $header) {
            $key = self::fold($header);
            foreach (self::SYNONYMS[$kind] as $field => $synonyms) {
                if (!isset($taken[$field]) && in_array($key, $synonyms, true)) {
                    $mapping[$header] = $field;
                    $taken[$field] = true;
                    break;
                }
            }
        }

        return $mapping;
    }

    /** @param list<string> $headers */
    public static function detectKind(array $headers): ?string
    {
        $folded = array_map(self::fold(...), $headers);
        $has = static fn (array $names): bool => array_intersect($folded, $names) !== [];

        return match (true) {
            $has([...self::SYNONYMS[self::PRODUCTS]['prix_vente'], 'produit', 'product', 'sku', 'reference']) => self::PRODUCTS,
            $has(['categorie_parente', 'parent_category']) => self::CATEGORIES,
            $has(['telephone', 'phone', 'email', 'contact', 'adresse', 'address']) => self::PROVIDERS,
            $has(self::SYNONYMS[self::CATEGORIES]['categorie']) => self::CATEGORIES,
            default => null,
        };
    }
}
