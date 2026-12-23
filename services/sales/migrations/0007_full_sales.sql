-- sales, complete: the Python service's model. Orders wait for their stock (placed -> awaiting_payment -> paid / expired / cancelled /
-- out_of_stock), a paid order becomes a sale with a numbered receipt, couriers, shipments, products, categories and availability
-- known from other services, idempotency keys. 0001..0006 stay as they were applied; this one reshapes what they made.

-- --- what sales knows of a shop -----------------------------------------------------------------------------------------------------
ALTER TABLE shop_profiles
    ADD COLUMN country char(2),
    ADD COLUMN market varchar(20),
    ADD COLUMN plan_ends_at timestamptz,
    ADD COLUMN slug varchar(40),
    ADD COLUMN logo varchar(512),
    ADD COLUMN manual_payments jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN tax_rate numeric(5, 2) NOT NULL DEFAULT 0;
UPDATE shop_profiles SET
    tax_rate = tax_bp / 100.0,
    manual_payments = jsonb_strip_nulls(jsonb_build_object('paypal', paypal, 'bank', bank, 'paypal_merchant_id', paypal_merchant_id)),
    features = COALESCE(features, '[]'::jsonb);
ALTER TABLE shop_profiles
    ALTER COLUMN currency DROP NOT NULL,
    ALTER COLUMN name SET DEFAULT '',
    ALTER COLUMN features SET NOT NULL,
    ALTER COLUMN features SET DEFAULT '[]',
    DROP COLUMN tax_bp,
    DROP COLUMN paypal,
    DROP COLUMN bank,
    DROP COLUMN paypal_merchant_id,
    DROP COLUMN profile_version;
ALTER TABLE shop_profiles RENAME COLUMN plan_blocked TO blocked;
CREATE INDEX ix_shop_profiles_slug ON shop_profiles (slug);

-- --- products, categories and availability, from catalog and inventory --------------------------------------------------------------
CREATE TABLE product_refs (
    product_id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(200) NOT NULL,
    description text,
    brand varchar(120),
    images jsonb NOT NULL DEFAULT '[]',
    video varchar(512),
    active boolean NOT NULL DEFAULT true,
    published boolean NOT NULL DEFAULT true,
    variants jsonb NOT NULL DEFAULT '{}',
    version integer NOT NULL DEFAULT 0,
    tax_rate numeric(5, 2),
    category_id uuid,
    discount jsonb
);
CREATE INDEX ix_product_refs_shop ON product_refs (shop_id);
CREATE INDEX ix_product_refs_category ON product_refs (category_id);

-- what the old table knew becomes a product with its variants
INSERT INTO product_refs (product_id, shop_id, name, variants)
SELECT product_id, shop_id, max(product_name),
       jsonb_object_agg(variant_id::text, jsonb_build_object('sku', sku, 'attributes', '{}'::jsonb, 'title', NULL,
           'prices', jsonb_build_array(jsonb_build_object('amount', price_amount, 'currency', price_currency))))
FROM variant_refs
GROUP BY product_id, shop_id;
ALTER TABLE variant_refs DROP COLUMN sku, DROP COLUMN label, DROP COLUMN price_amount, DROP COLUMN price_currency, DROP COLUMN product_name;
CREATE INDEX ix_variant_refs_product ON variant_refs (product_id);

CREATE TABLE category_refs (
    category_id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(80) NOT NULL,
    parent_id uuid,
    version integer NOT NULL DEFAULT 0
);
CREATE INDEX ix_category_refs_shop ON category_refs (shop_id);

CREATE TABLE availability (
    variant_id uuid NOT NULL,
    location_id uuid NOT NULL,
    shop_id uuid NOT NULL,
    available integer NOT NULL DEFAULT 0,
    version integer NOT NULL DEFAULT 0,
    PRIMARY KEY (variant_id, location_id)
);
CREATE INDEX ix_availability_shop ON availability (shop_id);

-- --- orders -------------------------------------------------------------------------------------------------------------------------
ALTER TABLE orders
    ADD COLUMN lines jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN expires_at timestamptz,
    ADD COLUMN campaign_id uuid,
    ADD COLUMN closed_reason varchar(200),
    ADD COLUMN shortages jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN pay_on_delivery boolean NOT NULL DEFAULT false,
    ADD COLUMN courier_token varchar(64),
    ADD COLUMN courier_phone varchar(20),
    ADD COLUMN courier_fee bigint,
    ADD COLUMN courier_settled_at timestamptz,
    ADD COLUMN language varchar(5) NOT NULL DEFAULT 'fr',
    ADD COLUMN delivered_at timestamptz,
    ADD COLUMN review_invited_at timestamptz;

-- an order that predates the customer book gets the nil customer: the buyer snapshot keeps the name and phone
UPDATE orders SET customer_id = '00000000-0000-0000-0000-000000000000' WHERE customer_id IS NULL;
ALTER TABLE orders ALTER COLUMN customer_id SET NOT NULL;

-- the lines move into the order, in the shape the Python service keeps them
UPDATE orders o SET lines = COALESCE((
    SELECT jsonb_agg(jsonb_build_object(
        'variant_id', l.variant_id, 'product_id', l.product_id, 'label', l.label, 'quantity', l.quantity,
        'unit_price', jsonb_build_object('amount', l.unit_amount, 'currency', o.currency),
        'tax_bp', l.tax_bp, 'image', NULL) ORDER BY l.position)
    FROM order_lines l WHERE l.order_id = o.id), '[]'::jsonb);

-- sales: a paid order and its receipt (what the old orders table carried as receipt_number)
CREATE TABLE sales (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    order_id uuid NOT NULL UNIQUE,
    order_number varchar(20) NOT NULL,
    receipt_number varchar(20) NOT NULL,
    token varchar(64) NOT NULL UNIQUE,
    channel varchar(20) NOT NULL,
    customer_id uuid NOT NULL,
    buyer jsonb NOT NULL,
    lines jsonb NOT NULL,
    total_amount bigint NOT NULL,
    currency char(3) NOT NULL,
    payment_method varchar(20) NOT NULL,
    paid_at timestamptz NOT NULL,
    campaign_id uuid,
    sold_by uuid,
    delivery_fee_amount bigint NOT NULL DEFAULT 0,
    delivery_option varchar(10) NOT NULL DEFAULT 'standard',
    delivery_tax_bp integer NOT NULL DEFAULT 0,
    version integer NOT NULL DEFAULT 1,
    CONSTRAINT uq_sales_receipt UNIQUE (shop_id, receipt_number)
);
CREATE INDEX ix_sales_shop_id ON sales (shop_id, id DESC);
CREATE INDEX ix_sales_shop_paid ON sales (shop_id, paid_at);
CREATE INDEX ix_sales_customer ON sales (shop_id, customer_id);

INSERT INTO sales (id, shop_id, order_id, order_number, receipt_number, token, channel, customer_id, buyer, lines, total_amount, currency,
                   payment_method, paid_at, sold_by, delivery_fee_amount, delivery_option, delivery_tax_bp)
SELECT gen_random_uuid(), o.shop_id, o.id, o.number, o.receipt_number, replace(gen_random_uuid()::text, '-', ''), o.channel, o.customer_id,
       jsonb_build_object('customer_id', o.customer_id, 'name', o.buyer_name, 'phone', o.buyer_phone, 'social_handle', o.buyer_handle, 'email', o.buyer_email),
       o.lines, o.total_amount, o.currency, COALESCE(o.payment_method, 'cash'), o.paid_at, o.created_by,
       COALESCE(o.delivery_fee, 0), o.delivery_option, o.delivery_tax_bp
FROM orders o
WHERE o.receipt_number IS NOT NULL AND o.paid_at IS NOT NULL;

-- statuses: a created order waited for its payment; shipped is a paid order with a tracking code; refunded was paid and is closed
ALTER TABLE orders DROP CONSTRAINT orders_status_check;
ALTER TABLE orders ALTER COLUMN status TYPE varchar(20);
UPDATE orders SET status = 'awaiting_payment', expires_at = created_at + interval '20 minutes' WHERE status = 'created';
UPDATE orders SET status = 'paid' WHERE status = 'shipped';
UPDATE orders SET status = 'cancelled', closed_reason = COALESCE(refund_reason, 'refunded') WHERE status = 'refunded';
ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('placed', 'awaiting_payment', 'paid', 'out_of_stock', 'cancelled', 'expired'));
ALTER TABLE orders ALTER COLUMN channel TYPE varchar(20);
ALTER TABLE orders ALTER COLUMN token TYPE varchar(64);

DROP TABLE order_lines;
ALTER TABLE orders DROP COLUMN payment_method, DROP COLUMN receipt_number, DROP COLUMN refunded_at, DROP COLUMN refund_reason;
CREATE UNIQUE INDEX uq_orders_courier_token ON orders (courier_token) WHERE courier_token IS NOT NULL;
CREATE INDEX ix_orders_open ON orders (expires_at) WHERE status IN ('placed', 'awaiting_payment');
CREATE INDEX ix_orders_status ON orders (shop_id, status);
CREATE INDEX ix_orders_created ON orders (shop_id, created_at);

-- --- payments: the shop's own methods are recorded too ------------------------------------------------------------------------------
ALTER TABLE payments DROP CONSTRAINT payments_method_check;
ALTER TABLE payments ADD CONSTRAINT payments_method_check CHECK (method IN ('spi', 'card', 'cash', 'mobile_money', 'paypal', 'bank_transfer', 'paypal_checkout'));
CREATE INDEX ix_payments_shop_id ON payments (shop_id, id DESC);

-- --- answers kept under an Idempotency-Key ------------------------------------------------------------------------------------------
CREATE TABLE idempotency_keys (
    shop_id uuid NOT NULL,
    scope varchar(150) NOT NULL,
    key varchar(200) NOT NULL,
    response jsonb NOT NULL,
    created_at timestamptz NOT NULL,
    PRIMARY KEY (shop_id, scope, key)
);

-- --- row-level security on what is new ----------------------------------------------------------------------------------------------
ALTER TABLE product_refs ENABLE ROW LEVEL SECURITY;
ALTER TABLE product_refs FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON product_refs
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
ALTER TABLE category_refs ENABLE ROW LEVEL SECURITY;
ALTER TABLE category_refs FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON category_refs
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
ALTER TABLE availability ENABLE ROW LEVEL SECURITY;
ALTER TABLE availability FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON availability
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
ALTER TABLE sales ENABLE ROW LEVEL SECURITY;
ALTER TABLE sales FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON sales
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
ALTER TABLE idempotency_keys ENABLE ROW LEVEL SECURITY;
ALTER TABLE idempotency_keys FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON idempotency_keys
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
