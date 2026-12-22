-- The credentials Gnango itself holds for payment and social-network APIs. Platform-level (no shop_id): no row-level security,
-- only administrators reach it through the API. Secrets are sealed with libsodium before they get here.
CREATE TABLE platform_integrations (
    provider    varchar(40) PRIMARY KEY,
    environment varchar(20) NOT NULL CHECK (environment IN ('sandbox', 'production')),
    enabled     boolean NOT NULL DEFAULT false,
    settings    jsonb NOT NULL DEFAULT '{}',
    secrets     jsonb NOT NULL DEFAULT '{}',
    version     integer NOT NULL,
    updated_by  uuid,
    updated_at  timestamptz
);
