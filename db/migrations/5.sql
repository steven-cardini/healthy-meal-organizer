-- Schema version 4 → 5: use_leftovers renamed to reuse, as it also means re-using a prepared part (FR-39).

ALTER TABLE blueprint_slot RENAME COLUMN use_leftovers TO reuse;
ALTER TABLE date_slot RENAME COLUMN use_leftovers TO reuse;

PRAGMA user_version = 5;
