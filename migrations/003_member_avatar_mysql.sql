-- Photo/avatar par membre de l'annuaire (avec ou sans compte).
-- Fichier stocké hors dossier public (storage/avatars), servi aux connectés.
ALTER TABLE partitions_members ADD COLUMN avatar_path VARCHAR(255) NULL;
ALTER TABLE partitions_members ADD COLUMN avatar_mime VARCHAR(64) NULL;
ALTER TABLE partitions_members ADD COLUMN avatar_updated_at DATETIME NULL;
