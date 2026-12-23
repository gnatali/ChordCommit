-- Migration 017 : numéro de révision du contenu d'un set.
-- Augmente à chaque changement de parties ou de morceaux : un ordre envoyé
-- depuis une page devenue périmée est refusé au lieu d'écraser l'autre.
ALTER TABLE partitions_sets ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1;
