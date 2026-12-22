-- inventory: locations, the variants known from catalog, stock levels and their movements, outbox and inbox.
CREATE TABLE locations (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(80) NOT NULL,
    is_default boolean NOT NULL DEFAULT false,
    version integer NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX uq_locations_default ON locations (shop_id) WHERE is_default;

-- what catalog told us about each variant (catalog.product.created.v1)
CREATE TABLE variant_refs (
    variant_id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    product_id uuid NOT NULL,
    sku varchar(40) NOT NULL,
    label varchar(250) NOT NULL
);
CREATE INDEX ix_variant_refs_shop ON variant_refs (shop_id);

CREATE TABLE stock_items (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    variant_id uuid NOT NULL,
    location_id uuid NOT NULL REFERENCES locations (id),
    label varchar(250) NOT NULL,
    on_hand integer NOT NULL CHECK (on_hand >= 0),
    reserved integer NOT NULL DEFAULT 0 CHECK (reserved >= 0),
    min_level integer NOT NULL DEFAULT 0,
    version integer NOT NULL DEFAULT 1,
    CONSTRAINT uq_stock_variant_location UNIQUE (shop_id, variant_id, location_id)
);
CREATE INDEX ix_stock_items_shop ON stock_items (shop_id, id DESC);

CREATE TABLE stock_movements (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    variant_id uuid NOT NULL,
    location_id uuid NOT NULL,
    quantity integer NOT NULL CHECK (quantity <> 0),
    reason varchar(20) NOT NULL,
    on_hand_after integer NOT NULL,
    occurred_at timestamptz NOT NULL,
    reference varchar(100),
    note varchar(500),
    actor_id uuid
);
CREATE INDEX ix_stock_movements_variant ON stock_movements (shop_id, variant_id, id DESC);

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

ALTER TABLE locations ENABLE ROW LEVEL SECURITY;
ALTER TABLE locations FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON locations
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE variant_refs ENABLE ROW LEVEL SECURITY;
ALTER TABLE variant_refs FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON variant_refs
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE stock_items ENABLE ROW LEVEL SECURITY;
ALTER TABLE stock_items FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON stock_items
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE stock_movements ENABLE ROW LEVEL SECURITY;
ALTER TABLE stock_movements FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON stock_movements
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
