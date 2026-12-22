-- account: the shops, outbox and inbox. A shop is its own tenant: row-level security compares its id.
CREATE TABLE shops (
    id uuid PRIMARY KEY,
    name varchar(120) NOT NULL,
    currency char(3) NOT NULL,
    version integer NOT NULL DEFAULT 1,
    created_at timestamptz NOT NULL
);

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

-- An owner or vendor sees their own shop only; the platform (administrators, system transactions) bypasses it.
ALTER TABLE shops ENABLE ROW LEVEL SECURITY;
ALTER TABLE shops FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON shops
    USING (current_setting('app.bypass_rls', true) = 'on' OR id = nullif(current_setting('app.shop_id', true), '')::uuid)
    WITH CHECK (current_setting('app.bypass_rls', true) = 'on' OR id = nullif(current_setting('app.shop_id', true), '')::uuid);
