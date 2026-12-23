-- marketing, complete: the shop's plan features and social accounts (ids and sealed tokens), the catalog projection, campaigns,
-- and the owner's own posts with photos and links.
ALTER TABLE shop_profiles
    ALTER COLUMN name SET DEFAULT '',
    ALTER COLUMN currency DROP NOT NULL,
    ADD COLUMN features jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN facebook_catalog_id varchar(64),
    ADD COLUMN whatsapp_catalog_id varchar(64),
    ADD COLUMN tiktok_shop_id varchar(64),
    ADD COLUMN login_verified jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN whatsapp_group_link varchar(300),
    ADD COLUMN whatsapp_channel_id varchar(100),
    ADD COLUMN social_profiles jsonb NOT NULL DEFAULT '{}',
    ADD COLUMN meta_token_sealed text,
    ADD COLUMN meta_token_hint varchar(16),
    ADD COLUMN meta_token_expires_at timestamptz,
    ADD COLUMN tiktok_token_sealed text,
    ADD COLUMN tiktok_token_expires_at timestamptz,
    ADD COLUMN page_token_sealed text,
    ADD COLUMN version integer NOT NULL DEFAULT 1;

-- a catalogue or TikTok shop belongs to one Gnango shop only: two shops claiming it at once end here
CREATE UNIQUE INDEX ux_shop_profiles_facebook_catalog ON shop_profiles (facebook_catalog_id) WHERE facebook_catalog_id IS NOT NULL;
CREATE UNIQUE INDEX ux_shop_profiles_whatsapp_catalog ON shop_profiles (whatsapp_catalog_id) WHERE whatsapp_catalog_id IS NOT NULL;
CREATE UNIQUE INDEX ux_shop_profiles_tiktok_shop ON shop_profiles (tiktok_shop_id) WHERE tiktok_shop_id IS NOT NULL;
CREATE INDEX ix_shop_profiles_meta_expiry ON shop_profiles (meta_token_expires_at) WHERE meta_token_sealed IS NOT NULL AND meta_token_expires_at IS NOT NULL;
CREATE INDEX ix_shop_profiles_tiktok_expiry ON shop_profiles (tiktok_token_expires_at) WHERE tiktok_token_sealed IS NOT NULL AND tiktok_token_expires_at IS NOT NULL;

ALTER TABLE social_posts
    ADD COLUMN images jsonb NOT NULL DEFAULT '[]',
    ADD COLUMN link varchar(1000),
    ADD COLUMN product_id uuid;

CREATE TABLE product_refs (
    product_id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    name varchar(250) NOT NULL,
    description text,
    brand varchar(200),
    images jsonb NOT NULL DEFAULT '[]',
    active boolean NOT NULL DEFAULT true,
    version integer NOT NULL DEFAULT 0
);
CREATE INDEX ix_product_refs_shop ON product_refs (shop_id, name) WHERE active;

CREATE TABLE variant_refs (
    variant_id uuid PRIMARY KEY,
    product_id uuid NOT NULL REFERENCES product_refs (product_id) ON DELETE CASCADE,
    shop_id uuid NOT NULL,
    sku varchar(100) NOT NULL DEFAULT '',
    name varchar(250),
    attributes jsonb NOT NULL DEFAULT '[]',
    prices jsonb NOT NULL DEFAULT '[]'
);
CREATE INDEX ix_variant_refs_product ON variant_refs (product_id);

CREATE TABLE campaigns (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    supply_id uuid,
    product_id uuid,
    catalog boolean NOT NULL DEFAULT false,
    status varchar(12) NOT NULL CHECK (status IN ('draft', 'published')),
    items jsonb NOT NULL DEFAULT '[]',
    publications jsonb NOT NULL DEFAULT '[]',
    created_at timestamptz NOT NULL,
    version integer NOT NULL DEFAULT 1,
    CHECK ((supply_id IS NOT NULL)::int + (product_id IS NOT NULL)::int + catalog::int = 1)
);
CREATE UNIQUE INDEX ux_campaigns_supply ON campaigns (supply_id) WHERE supply_id IS NOT NULL;
CREATE UNIQUE INDEX ux_campaigns_product ON campaigns (product_id) WHERE product_id IS NOT NULL;
CREATE UNIQUE INDEX ux_campaigns_catalog ON campaigns (shop_id) WHERE catalog;
CREATE INDEX ix_campaigns_shop ON campaigns (shop_id, id DESC);

ALTER TABLE product_refs ENABLE ROW LEVEL SECURITY;
ALTER TABLE product_refs FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON product_refs
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE variant_refs ENABLE ROW LEVEL SECURITY;
ALTER TABLE variant_refs FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON variant_refs
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE campaigns ENABLE ROW LEVEL SECURITY;
ALTER TABLE campaigns FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON campaigns
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
