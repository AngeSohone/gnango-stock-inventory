-- catalog: the full model (categories, providers, product details, variants with several prices, barcode, QR code, cost),
-- PostgreSQL full-text search (accents ignored, prefixes, small typos through trigrams).
CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;
-- unaccent() is only STABLE (its dictionary could change); a generated column needs an IMMUTABLE function.
CREATE OR REPLACE FUNCTION gnango_unaccent(text) RETURNS text
LANGUAGE sql IMMUTABLE PARALLEL SAFE STRICT
AS $$ SELECT public.unaccent('public.unaccent'::regdictionary, $1) $$;

CREATE TABLE categories (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(80) NOT NULL,
    parent_id uuid REFERENCES categories (id),
    product_type varchar(20),
    version integer NOT NULL DEFAULT 1
);
CREATE INDEX ix_categories_shop ON categories (shop_id);

CREATE TABLE providers (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(120) NOT NULL,
    contact_name varchar(120),
    phone varchar(32),
    email varchar(254),
    address varchar(300),
    payment_terms varchar(120),
    lead_time_days integer NOT NULL DEFAULT 7,
    notes text,
    active boolean NOT NULL DEFAULT true,
    version integer NOT NULL DEFAULT 1,
    search tsvector GENERATED ALWAYS AS (
        setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(name, ''))), 'A')
        || setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(contact_name, ''))), 'B')
        || setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(phone, ''))), 'B')
        || setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(email, ''))), 'B')
        || setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(notes, ''))), 'C')
    ) STORED
);
CREATE INDEX ix_providers_shop ON providers (shop_id, id);
CREATE INDEX ix_providers_search ON providers USING gin (search);

ALTER TABLE products
    ADD COLUMN category_id uuid,
    ADD COLUMN brand varchar(80),
    ADD COLUMN description text,
    ADD COLUMN unit varchar(10) NOT NULL DEFAULT 'piece',
    ADD COLUMN tax_rate numeric(5, 2),
    ADD COLUMN discount jsonb,
    ADD COLUMN images jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN video varchar(512),
    ADD COLUMN active boolean NOT NULL DEFAULT true,
    ADD COLUMN published boolean NOT NULL DEFAULT true,
    ADD COLUMN provider_id uuid REFERENCES providers (id);
ALTER TABLE products ADD COLUMN search tsvector GENERATED ALWAYS AS (
    setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(name, ''))), 'A')
    || setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(brand, ''))), 'B')
    || setweight(to_tsvector('simple'::regconfig, gnango_unaccent(coalesce(description, ''))), 'C')
) STORED;
CREATE INDEX ix_products_search ON products USING gin (search);
CREATE INDEX ix_products_category ON products (category_id);
CREATE INDEX ix_products_provider ON products (provider_id);

ALTER TABLE variants
    ALTER COLUMN sku TYPE varchar(64),
    ADD COLUMN prices jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN barcode varchar(128),
    ADD COLUMN qr_code varchar(512),
    ADD COLUMN attributes jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN min_stock integer NOT NULL DEFAULT 0,
    ADD COLUMN active boolean NOT NULL DEFAULT true,
    ADD COLUMN cost_amount bigint,
    ADD COLUMN cost_currency char(3);
UPDATE variants SET prices = jsonb_build_array(jsonb_build_object('amount', price_amount, 'currency', trim(price_currency)));
ALTER TABLE variants ALTER COLUMN prices DROP DEFAULT;
ALTER TABLE variants DROP COLUMN price_amount, DROP COLUMN price_currency;
ALTER TABLE variants RENAME COLUMN name TO title;
CREATE UNIQUE INDEX uq_variants_shop_qr_code ON variants (shop_id, qr_code) WHERE qr_code IS NOT NULL;
CREATE INDEX ix_variants_shop_barcode ON variants (shop_id, barcode);

ALTER TABLE shop_settings ADD COLUMN tax_rate numeric(5, 2) NOT NULL DEFAULT 0;

ALTER TABLE categories ENABLE ROW LEVEL SECURITY;
ALTER TABLE categories FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON categories
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE providers ENABLE ROW LEVEL SECURITY;
ALTER TABLE providers FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON providers
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
