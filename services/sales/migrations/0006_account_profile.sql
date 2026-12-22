-- account owns the shop profile: the version of account.shop.updated.v1 applied last (a late event is ignored)
ALTER TABLE shop_profiles ADD COLUMN profile_version integer NOT NULL DEFAULT 0;
