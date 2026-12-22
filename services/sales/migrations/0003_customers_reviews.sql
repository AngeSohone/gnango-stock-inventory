-- The customer book (one per shop, a customer per phone number) and the reviews of paid orders.
CREATE TABLE customers (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    phone varchar(20) NOT NULL,
    name varchar(120) NOT NULL,
    email varchar(200),
    country char(2),
    city varchar(120),
    socials jsonb NOT NULL DEFAULT '{}',
    notes varchar(2000),
    whatsapp_consent varchar(10) NOT NULL DEFAULT 'unknown' CHECK (whatsapp_consent IN ('unknown', 'requested', 'granted', 'declined', 'withdrawn')),
    whatsapp_consent_at timestamptz,
    whatsapp_consent_source varchar(10),
    orders_count integer NOT NULL DEFAULT 0,
    total_amount bigint,
    total_currency char(3),
    first_purchase_at timestamptz,
    last_purchase_at timestamptz,
    created_at timestamptz NOT NULL,
    version integer NOT NULL DEFAULT 1,
    CONSTRAINT uq_customers_phone UNIQUE (shop_id, phone)
);
CREATE UNIQUE INDEX uq_customers_email ON customers (shop_id, email) WHERE email IS NOT NULL;
CREATE INDEX ix_customers_shop ON customers (shop_id, id DESC);

ALTER TABLE orders ADD COLUMN customer_id uuid;
CREATE INDEX ix_orders_customer ON orders (shop_id, customer_id) WHERE customer_id IS NOT NULL;
ALTER TABLE order_lines ADD COLUMN product_id uuid;
ALTER TABLE variant_refs ADD COLUMN product_name varchar(200) NOT NULL DEFAULT '';

-- what a customer who paid thinks of a product, or of the shop itself (product_id is then the shop's id):
-- one per order and subject, they may edit it
CREATE TABLE reviews (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    product_id uuid NOT NULL,
    order_id uuid NOT NULL,
    author varchar(60) NOT NULL,
    rating smallint NOT NULL CHECK (rating BETWEEN 1 AND 5),
    comment varchar(1000),
    hidden boolean NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL,
    CONSTRAINT uq_reviews_order_product UNIQUE (order_id, product_id)
);
CREATE INDEX ix_reviews_product ON reviews (shop_id, product_id, id DESC);
CREATE INDEX ix_reviews_shop ON reviews (shop_id, id DESC);

ALTER TABLE customers ENABLE ROW LEVEL SECURITY;
ALTER TABLE customers FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON customers
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE reviews ENABLE ROW LEVEL SECURITY;
ALTER TABLE reviews FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON reviews
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
