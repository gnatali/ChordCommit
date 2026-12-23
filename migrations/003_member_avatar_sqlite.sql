-- Photo/avatar par membre de l'annuaire (avec ou sans compte).
-- Fichier stocké hors dossier public (storage/avatars), servi aux connectés.
ALTER TABLE partitions_members ADD COLUMN avatar_path TEXT;
ALTER TABLE partitions_members ADD COLUMN avatar_mime TEXT;
ALTER TABLE partitions_members ADD COLUMN avatar_updated_at TEXT;
