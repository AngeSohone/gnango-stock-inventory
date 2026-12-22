-- inventory, complete: shop settings, costs, supplies, reservations, counts, transfers and idempotency keys.
CREATE TABLE shop_settings (
    shop_id uuid PRIMARY KEY,
    currency char(3) NOT NULL,
    allow_negative_stock boolean NOT NULL DEFAULT false
);

ALTER TABLE variant_refs ALTER COLUMN sku DROP NOT NULL;
ALTER TABLE variant_refs ADD COLUMN min_stock integer NOT NULL DEFAULT 0;
ALTER TABLE variant_refs ADD COLUMN active boolean NOT NULL DEFAULT true;
ALTER TABLE variant_refs ADD COLUMN category_id uuid;

ALTER TABLE stock_items ADD COLUMN avg_cost_amount bigint;
ALTER TABLE stock_items ADD COLUMN avg_cost_currency char(3);
ALTER TABLE stock_items ADD COLUMN category_id uuid;
CREATE INDEX ix_stock_items_location ON stock_items (shop_id, location_id);

ALTER TABLE stock_movements ADD COLUMN unit_cost_amount bigint;
ALTER TABLE stock_movements ADD COLUMN unit_cost_currency char(3);
ALTER TABLE stock_movements ADD COLUMN provider_id uuid;
CREATE INDEX ix_stock_movements_shop ON stock_movements (shop_id, id DESC);

CREATE TABLE supplies (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    status varchar(30) NOT NULL,
    currency char(3) NOT NULL,
    provider_id uuid,
    reference varchar(100),
    notes varchar(1000),
    lines jsonb NOT NULL,
    fees bigint NOT NULL DEFAULT 0,
    discount bigint NOT NULL DEFAULT 0,
    location_id uuid,
    received_at timestamptz,
    version integer NOT NULL DEFAULT 1
);
CREATE INDEX ix_supplies_shop ON supplies (shop_id, id DESC);
CREATE INDEX ix_supplies_received ON supplies (shop_id, received_at) WHERE received_at IS NOT NULL;

CREATE TABLE reservations (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    reference varchar(100) NOT NULL,
    status varchar(20) NOT NULL,
    lines jsonb NOT NULL,
    created_at timestamptz NOT NULL,
    expires_at timestamptz NOT NULL,
    version integer NOT NULL DEFAULT 1,
    CONSTRAINT uq_reservations_reference UNIQUE (shop_id, reference)
);
CREATE INDEX ix_reservations_expiry ON reservations (expires_at) WHERE status = 'active';

CREATE TABLE stock_counts (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    location_id uuid NOT NULL,
    name varchar(80) NOT NULL DEFAULT '',
    category_id uuid,
    status varchar(20) NOT NULL,
    lines jsonb NOT NULL,
    created_at timestamptz NOT NULL,
    created_by varchar(100) NOT NULL,
    validated_at timestamptz,
    validated_by varchar(100),
    version integer NOT NULL DEFAULT 1
);
CREATE INDEX ix_stock_counts_shop ON stock_counts (shop_id, id DESC);

CREATE TABLE transfers (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    from_location_id uuid NOT NULL,
    to_location_id uuid NOT NULL,
    lines jsonb NOT NULL,
    occurred_at timestamptz NOT NULL,
    by_user varchar(100) NOT NULL,
    note varchar(500)
);
CREATE INDEX ix_transfers_shop ON transfers (shop_id, id DESC);

CREATE TABLE idempotency_keys (
    shop_id uuid NOT NULL,
    scope varchar(150) NOT NULL,
    key varchar(200) NOT NULL,
    response jsonb NOT NULL,
    created_at timestamptz NOT NULL,
    PRIMARY KEY (shop_id, scope, key)
);

ALTER TABLE shop_settings ENABLE ROW LEVEL SECURITY;
ALTER TABLE shop_settings FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON shop_settings
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE supplies ENABLE ROW LEVEL SECURITY;
ALTER TABLE supplies FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON supplies
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE reservations ENABLE ROW LEVEL SECURITY;
ALTER TABLE reservations FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON reservations
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE stock_counts ENABLE ROW LEVEL SECURITY;
ALTER TABLE stock_counts FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON stock_counts
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE transfers ENABLE ROW LEVEL SECURITY;
ALTER TABLE transfers FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON transfers
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE idempotency_keys ENABLE ROW LEVEL SECURITY;
ALTER TABLE idempotency_keys FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON idempotency_keys
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
