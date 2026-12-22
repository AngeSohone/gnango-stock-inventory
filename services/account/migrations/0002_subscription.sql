-- The subscription of a shop: plan, status, end of the period, and where it is paid (identifiers an administrator checked).
ALTER TABLE shops
    ADD COLUMN plan varchar(10) NOT NULL DEFAULT 'starter' CHECK (plan IN ('starter', 'standard', 'business')),
    ADD COLUMN status varchar(10) NOT NULL DEFAULT 'trial' CHECK (status IN ('trial', 'active', 'expired', 'suspended')),
    ADD COLUMN ends_at timestamptz,
    ADD COLUMN subscription_version integer NOT NULL DEFAULT 0,
    ADD COLUMN stripe_account_id varchar(100),
    ADD COLUMN spi_merchant_id varchar(100),
    ADD COLUMN paypal_merchant_id varchar(100);
