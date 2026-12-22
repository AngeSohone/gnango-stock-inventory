-- The shop's charges (rent, salaries, transport...): what the owner spends besides the stock.
CREATE TABLE expenses (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    spent_on date NOT NULL,
    category varchar(10) NOT NULL CHECK (category IN ('rent', 'salaries', 'transport', 'marketing', 'utilities', 'taxes', 'other')),
    label varchar(120) NOT NULL,
    amount bigint NOT NULL CHECK (amount > 0),
    currency char(3) NOT NULL,
    created_by uuid,
    created_at timestamptz NOT NULL
);
CREATE INDEX ix_expenses_shop_date ON expenses (shop_id, spent_on);
ALTER TABLE expenses ENABLE ROW LEVEL SECURITY;
ALTER TABLE expenses FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON expenses
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
