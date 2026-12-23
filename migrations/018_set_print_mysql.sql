-- Migration 018 : pauses et surlignage d'un set, pour les impressions.
-- kind : 'set' (partie avec morceaux) ou 'pause' (sans morceau, durée propre).
ALTER TABLE partitions_set_parts
  ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'set',
  ADD COLUMN duration_seconds INT NULL;
ALTER TABLE partitions_set_items ADD COLUMN highlight TINYINT(1) NOT NULL DEFAULT 0;
