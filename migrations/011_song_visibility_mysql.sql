-- Migration 011 : partitions privées par musicien (21/12/2026)
ALTER TABLE partitions_songs ADD COLUMN owner_member_id INT UNSIGNED NULL;
ALTER TABLE partitions_songs ADD COLUMN visibility VARCHAR(16) NOT NULL DEFAULT 'public';
ALTER TABLE partitions_deposits ADD COLUMN visibility VARCHAR(16) NOT NULL DEFAULT 'private';

UPDATE partitions_deposits d JOIN partitions_songs s ON s.uuid = d.song_uuid
   SET d.visibility = 'public'
 WHERE d.status = 'integre' AND s.visibility = 'public';
