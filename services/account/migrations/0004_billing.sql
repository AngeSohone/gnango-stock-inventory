-- Billing: what a shop pays for its plan, what an administrator edited in the plans, suspension and per-shop features.
ALTER TABLE shops
    ADD COLUMN period_start timestamptz,
    ADD COLUMN overrides jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN suspension_reason varchar(20) CHECK (suspension_reason IN ('non_payment', 'other')),
    ADD COLUMN suspension_since timestamptz,
    ADD COLUMN suspension_by uuid,
    ADD COLUMN suspension_note varchar(500);

CREATE TABLE subscription_payments (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL REFERENCES shops (id),
    plan varchar(10) NOT NULL CHECK (plan IN ('standard', 'business')),
    months integer NOT NULL CHECK (months BETWEEN 1 AND 24),
    amount_minor bigint NOT NULL CHECK (amount_minor > 0),
    currency char(3) NOT NULL,
    method varchar(20) NOT NULL CHECK (method IN ('spi', 'stripe', 'mobile_money', 'bank_transfer', 'cash')),
    status varchar(10) NOT NULL CHECK (status IN ('pending', 'paid', 'failed')),
    created_at timestamptz NOT NULL,
    created_by uuid NOT NULL,
    reference varchar(120),
    provider_ref varchar(100),
    checkout_url varchar(500),
    paid_at timestamptz,
    version integer NOT NULL DEFAULT 0
);
CREATE INDEX ix_subscription_payments_shop ON subscription_payments (shop_id, created_at DESC);
CREATE INDEX ix_subscription_payments_paid ON subscription_payments (paid_at) WHERE status = 'paid';
ALTER TABLE subscription_payments ENABLE ROW LEVEL SECURITY;
ALTER TABLE subscription_payments FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON subscription_payments
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

-- The plans as an administrator edited them (features, limits, monthly prices); a plan never edited keeps the code's defaults.
-- Platform configuration, not tenant data: no row-level security.
CREATE TABLE plan_settings (
    plan varchar(10) PRIMARY KEY CHECK (plan IN ('starter', 'standard', 'business')),
    data jsonb NOT NULL,
    updated_by uuid NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);
