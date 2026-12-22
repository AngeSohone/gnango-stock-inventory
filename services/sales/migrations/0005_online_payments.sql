-- Online payments: the provider accounts and the plan (from account), and the payment attempts.
ALTER TABLE shop_profiles
    ADD COLUMN stripe_account_id varchar(100),
    ADD COLUMN paypal_merchant_id varchar(100),
    ADD COLUMN spi_merchant_id varchar(100),
    ADD COLUMN features jsonb,
    ADD COLUMN plan_blocked boolean NOT NULL DEFAULT false,
    ADD COLUMN subscription_version integer NOT NULL DEFAULT 0;

CREATE TABLE payments (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    order_id uuid NOT NULL,
    method varchar(20) NOT NULL CHECK (method IN ('spi', 'card', 'paypal_checkout')),
    amount bigint NOT NULL CHECK (amount >= 0),
    currency char(3) NOT NULL,
    status varchar(10) NOT NULL CHECK (status IN ('pending', 'confirmed', 'failed')),
    provider_ref varchar(100),
    checkout_url varchar(500),
    qr_payload varchar(1000),
    failure_reason varchar(200),
    created_at timestamptz NOT NULL,
    confirmed_at timestamptz,
    version integer NOT NULL DEFAULT 1
);
CREATE INDEX ix_payments_order ON payments (shop_id, order_id, created_at);
ALTER TABLE payments ENABLE ROW LEVEL SECURITY;
ALTER TABLE payments FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON payments
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
