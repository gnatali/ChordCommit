-- Migration 011 : partitions privées par musicien (21/12/2026)
-- Existant public, propriétaire nullable ; dépôt privé par défaut.
ALTER TABLE partitions_songs ADD COLUMN owner_member_id INTEGER;
ALTER TABLE partitions_songs ADD COLUMN visibility TEXT NOT NULL DEFAULT 'public';
ALTER TABLE partitions_deposits ADD COLUMN visibility TEXT NOT NULL DEFAULT 'private';

-- Dépôts déjà intégrés : leur fiche publiée est publique.
UPDATE partitions_deposits SET visibility = 'public'
 WHERE status = 'integre' AND song_uuid IN
   (SELECT uuid FROM partitions_songs WHERE visibility = 'public');
