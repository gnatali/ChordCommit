-- Révocation d'invitation par l'administrateur (renvoi = nouveau lien, ancien invalidé).
ALTER TABLE partitions_invitations ADD COLUMN revoked_at DATETIME NULL;
