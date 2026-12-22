-- A paid sale always takes its goods out, even when the book said there were fewer (a wrong count): the level
-- may then be negative, which tells the owner to recount. Manual removals are still refused by the domain.
ALTER TABLE stock_items DROP CONSTRAINT stock_items_on_hand_check;
