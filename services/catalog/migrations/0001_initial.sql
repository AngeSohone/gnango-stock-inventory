-- catalog: products and variants (one shop each, row-level security), outbox and inbox.
CREATE TABLE products (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(200) NOT NULL,
    version integer NOT NULL DEFAULT 1,
    created_at timestamptz NOT NULL
);
CREATE INDEX ix_products_shop ON products (shop_id, id DESC);

CREATE TABLE variants (
    id uuid PRIMARY KEY,
    product_id uuid NOT NULL REFERENCES products (id) ON DELETE CASCADE,
    shop_id uuid NOT NULL,
    sku varchar(40) NOT NULL,
    name varchar(120),
    price_amount bigint NOT NULL CHECK (price_amount >= 0),
    price_currency char(3) NOT NULL,
    position smallint NOT NULL,
    CONSTRAINT uq_variants_shop_sku UNIQUE (shop_id, sku)
);
CREATE INDEX ix_variants_product ON variants (product_id, position);

CREATE TABLE outbox (
    id uuid PRIMARY KEY,
    routing_key varchar(200) NOT NULL,
    envelope jsonb NOT NULL,
    attempts integer NOT NULL DEFAULT 0,
    last_error text,
    published_at timestamptz,
    created_at timestamptz NOT NULL
);
CREATE INDEX ix_outbox_unpublished ON outbox (created_at) WHERE published_at IS NULL;

CREATE TABLE inbox (
    message_id varchar(100) NOT NULL,
    consumer varchar(100) NOT NULL,
    message_type varchar(200) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (message_id, consumer)
);

-- Row-level security, same policy as the Python services: the shop set by the unit of work, or the system bypass.
-- FORCE applies it to the table owner too; the application must not connect as a superuser.
ALTER TABLE products ENABLE ROW LEVEL SECURITY;
ALTER TABLE products FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON products
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE variants ENABLE ROW LEVEL SECURITY;
ALTER TABLE variants FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON variants
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
