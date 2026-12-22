-- Payout accounts entered by the owner wait for the owner to confirm them from an emailed link; the Stripe account Gnango
-- created for the shop is kept apart until Stripe says it is ready. Only a hash of the link's secret is stored.
ALTER TABLE shops
    ADD COLUMN pending_provider varchar(6) CHECK (pending_provider IN ('spi', 'stripe')),
    ADD COLUMN pending_account varchar(120),
    ADD COLUMN pending_hash char(64),
    ADD COLUMN pending_expires_at timestamptz,
    ADD COLUMN pending_submitted_at timestamptz,
    ADD COLUMN pending_submitted_by uuid,
    ADD COLUMN stripe_onboarding_id varchar(100);
