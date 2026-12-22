-- marketing: what we know of each shop (from account's events) and its own posts for Facebook and Instagram.
CREATE TABLE shop_profiles (
    shop_id uuid PRIMARY KEY,
    name varchar(120) NOT NULL,
    currency char(3) NOT NULL,
    page_id varchar(64),
    page_name varchar(200),
    instagram_id varchar(64),
    instagram_name varchar(200)
);

CREATE TABLE social_posts (
    id uuid PRIMARY KEY,
    shop_id uuid NOT NULL,
    text text NOT NULL,
    networks jsonb NOT NULL,
    status varchar(12) NOT NULL CHECK (status IN ('draft', 'scheduled', 'published', 'partial', 'failed')),
    scheduled_at timestamptz,
    published_at timestamptz,
    results jsonb NOT NULL DEFAULT '[]',
    created_by uuid,
    created_at timestamptz NOT NULL,
    version integer NOT NULL DEFAULT 1
);
CREATE INDEX ix_social_posts_shop ON social_posts (shop_id, id DESC);
CREATE INDEX ix_social_posts_due ON social_posts (scheduled_at) WHERE status = 'scheduled';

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

ALTER TABLE shop_profiles ENABLE ROW LEVEL SECURITY;
ALTER TABLE shop_profiles FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON shop_profiles
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);

ALTER TABLE social_posts ENABLE ROW LEVEL SECURITY;
ALTER TABLE social_posts FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON social_posts
    USING (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR shop_id = nullif(current_setting('app.shop_id', true), '')::uuid);
