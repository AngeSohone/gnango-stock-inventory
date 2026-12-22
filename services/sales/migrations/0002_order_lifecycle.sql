-- Orders: created -> paid -> shipped -> refunded. Numbers, receipts, VAT, delivery, buyer, the shop's settings.
ALTER TABLE orders DROP CONSTRAINT orders_status_check;
UPDATE orders SET status = 'created' WHERE status = 'pending';
ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('created', 'paid', 'shipped', 'refunded'));

ALTER TABLE orders
    ADD COLUMN number varchar(20) NOT NULL DEFAULT '',
    ADD COLUMN token varchar(40) NOT NULL DEFAULT '',
    ADD COLUMN channel varchar(12) NOT NULL DEFAULT 'store',
    ADD COLUMN receipt_number varchar(20),
    ADD COLUMN note varchar(500),
    ADD COLUMN buyer_name varchar(120) NOT NULL DEFAULT '',
    ADD COLUMN buyer_phone varchar(30) NOT NULL DEFAULT '',
    ADD COLUMN buyer_email varchar(200),
    ADD COLUMN buyer_handle varchar(200),
    ADD COLUMN delivery jsonb,
    ADD COLUMN delivery_fee bigint,
    ADD COLUMN delivery_option varchar(10) NOT NULL DEFAULT 'standard',
    ADD COLUMN delivery_tax_bp integer NOT NULL DEFAULT 0,
    ADD COLUMN carrier varchar(60),
    ADD COLUMN tracking_code varchar(80),
    ADD COLUMN tracking_url varchar(300),
    ADD COLUMN shipped_at timestamptz,
    ADD COLUMN refunded_at timestamptz,
    ADD COLUMN refund_reason varchar(200);
ALTER TABLE orders ALTER COLUMN number DROP DEFAULT, ALTER COLUMN token DROP DEFAULT,
    ALTER COLUMN buyer_name DROP DEFAULT, ALTER COLUMN buyer_phone DROP DEFAULT;
CREATE UNIQUE INDEX uq_orders_number ON orders (shop_id, number) WHERE number <> '';
CREATE UNIQUE INDEX uq_orders_token ON orders (token) WHERE token <> '';
CREATE UNIQUE INDEX uq_orders_receipt ON orders (shop_id, receipt_number) WHERE receipt_number IS NOT NULL;

ALTER TABLE order_lines ADD COLUMN tax_bp integer NOT NULL DEFAULT 0;

-- what sales knows of a shop: its name and currency (from account) and its own selling settings
CREATE TABLE shop_profiles (
    shop_id uuid PRIMARY KEY,
    name varchar(120) NOT NULL,
    currency char(3) NOT NULL,
    tax_bp integer NOT NULL DEFAULT 0 CHECK (tax_bp BETWEEN 0 AND 10000),
    delivery_fee bigint NOT NULL DEFAULT 0 CHECK (delivery_fee >= 0),
    free_delivery_from bigint,
    express_fee bigint,
    paypal varchar(200),
    bank jsonb
);

-- numbers per shop: orders (C-000042) and receipts per year (2026-000042)
CREATE TABLE counters (
    shop_id uuid NOT NULL,
    name varchar(12) NOT NULL,
    year smallint NOT NULL,
    last integer NOT NULL,
    PRIMARY KEY (shop_id, name, year)
);

ALTER TABLE shop_profiles ENABLE ROW LEVEL SECURITY;
ALTER TABLE shop_profiles FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON shop_profiles
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
ALTER TABLE counters ENABLE ROW LEVEL SECURITY;
ALTER TABLE counters FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON counters
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
