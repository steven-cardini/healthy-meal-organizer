-- Schema version 3 → 4: use_leftovers (FR-39).

ALTER TABLE blueprint_slot ADD COLUMN use_leftovers INTEGER CHECK (use_leftovers IS NULL OR (use_leftovers IN (0, 1) AND meal_id IS NOT NULL));
ALTER TABLE date_slot ADD COLUMN use_leftovers INTEGER CHECK (use_leftovers IS NULL OR (use_leftovers IN (0, 1) AND meal_id IS NOT NULL));

PRAGMA user_version = 4;
