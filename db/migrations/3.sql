-- Schema version 2 → 3: oily_fish (FR-38).

ALTER TABLE meal ADD COLUMN oily_fish INTEGER NOT NULL DEFAULT 0 CHECK (oily_fish = 0 OR (oily_fish = 1 AND protein_source = 'fish'));

PRAGMA user_version = 3;
