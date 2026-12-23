-- Migration 018 : pauses et surlignage d'un set, pour les impressions.
-- kind : 'set' (partie avec morceaux) ou 'pause' (sans morceau, durée propre).
ALTER TABLE partitions_set_parts ADD COLUMN kind TEXT NOT NULL DEFAULT 'set';
ALTER TABLE partitions_set_parts ADD COLUMN duration_seconds INTEGER;
ALTER TABLE partitions_set_items ADD COLUMN highlight INTEGER NOT NULL DEFAULT 0;
