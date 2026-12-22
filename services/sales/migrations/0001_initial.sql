-- sales: the variants and prices known from catalog, orders and their lines, outbox and inbox.
CREATE TABLE variant_refs (
    variant_id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    product_id uuid NOT NULL,
    sku varchar(40) NOT NULL,
    label varchar(250) NOT NULL,
    price_amount bigint NOT NULL CHECK (price_amount >= 0),
    price_currency char(3) NOT NULL
);
CREATE INDEX ix_variant_refs_shop ON variant_refs (shop_id);

CREATE TABLE orders (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    status varchar(10) NOT NULL CHECK (status IN ('pending', 'paid', 'cancelled')),
    currency char(3) NOT NULL,
    total_amount bigint NOT NULL CHECK (total_amount >= 0),
    payment_method varchar(20),
    created_by uuid,
    created_at timestamptz NOT NULL,
    paid_at timestamptz,
    version integer NOT NULL DEFAULT 1
);
CREATE INDEX ix_orders_shop ON orders (shop_id, id DESC);

-- a line keeps the sku, label and price of the moment: a later price change never rewrites a past order
CREATE TABLE order_lines (
    order_id uuid NOT NULL REFERENCES orders (id) ON DELETE CASCADE,
    position smallint NOT NULL,
    shop_id uuid NOT NULL,
    variant_id uuid NOT NULL,
    sku varchar(40) NOT NULL,
    label varchar(250) NOT NULL,
    quantity integer NOT NULL CHECK (quantity > 0),
    unit_amount bigint NOT NULL CHECK (unit_amount >= 0),
    PRIMARY KEY (order_id, position)
);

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

ALTER TABLE variant_refs ENABLE ROW LEVEL SECURITY;
ALTER TABLE variant_refs FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON variant_refs
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE orders ENABLE ROW LEVEL SECURITY;
ALTER TABLE orders FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON orders
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE order_lines ENABLE ROW LEVEL SECURITY;
ALTER TABLE order_lines FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON order_lines
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
