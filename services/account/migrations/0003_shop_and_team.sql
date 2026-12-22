-- The shop profile (country, address, VAT, delivery, payments to the owner), its team and the invitations.
ALTER TABLE shops
    ADD COLUMN country char(2),
    ADD COLUMN slug varchar(40),
    ADD COLUMN tax_bp integer NOT NULL DEFAULT 0 CHECK (tax_bp BETWEEN 0 AND 10000),
    ADD COLUMN languages jsonb NOT NULL DEFAULT '["fr","en"]',
    ADD COLUMN return_window_days integer NOT NULL DEFAULT 7 CHECK (return_window_days BETWEEN 0 AND 90),
    ADD COLUMN delivery_fee bigint NOT NULL DEFAULT 0 CHECK (delivery_fee >= 0),
    ADD COLUMN free_delivery_from bigint CHECK (free_delivery_from > 0),
    ADD COLUMN express_fee bigint CHECK (express_fee > 0),
    ADD COLUMN logo varchar(512),
    ADD COLUMN siret char(14),
    ADD COLUMN manual_payments jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN product_types jsonb NOT NULL DEFAULT '[]';

-- shops opened before the profile existed: a country that fits their currency, and an address made from their id
UPDATE shops SET
    country = CASE currency WHEN 'XOF' THEN 'SN' WHEN 'EUR' THEN 'FR' ELSE 'US' END,
    tax_bp = CASE currency WHEN 'XOF' THEN 1800 WHEN 'EUR' THEN 2000 ELSE 0 END,
    slug = 'shop-' || substr(replace(id::text, '-', ''), 1, 12);
ALTER TABLE shops ALTER COLUMN country SET NOT NULL, ALTER COLUMN slug SET NOT NULL;
CREATE UNIQUE INDEX ux_shops_slug ON shops (slug);

CREATE TABLE shop_members (
    shop_id uuid NOT NULL REFERENCES shops (id),
    user_id uuid NOT NULL,
    email varchar(254) NOT NULL,
    role varchar(10) NOT NULL CHECK (role IN ('owner', 'vendor')),
    active boolean NOT NULL DEFAULT true,
    joined_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (shop_id, user_id)
);
CREATE INDEX ix_shop_members_user ON shop_members (user_id);

CREATE TABLE invitations (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL REFERENCES shops (id),
    email varchar(254) NOT NULL,
    role varchar(10) NOT NULL CHECK (role IN ('owner', 'vendor')),
    token varchar(64) NOT NULL UNIQUE,
    expires_at timestamptz NOT NULL,
    invited_by uuid NOT NULL,
    status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'accepted', 'revoked')),
    accepted_by uuid,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX ix_invitations_shop ON invitations (shop_id) WHERE status = 'pending';

ALTER TABLE shop_members ENABLE ROW LEVEL SECURITY;
ALTER TABLE shop_members FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON shop_members
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
ALTER TABLE invitations ENABLE ROW LEVEL SECURITY;
ALTER TABLE invitations FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON invitations
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
