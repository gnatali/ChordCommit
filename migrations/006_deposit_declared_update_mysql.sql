-- Mise à jour déclarée au dépôt : rattachement à une fiche publiée
-- (update_of_song_uuid) ou à un dépôt en attente (update_of_deposit_id).
ALTER TABLE partitions_deposits ADD COLUMN update_of_song_uuid CHAR(36) NULL;
ALTER TABLE partitions_deposits ADD COLUMN update_of_deposit_id INT UNSIGNED NULL;
ALTER TABLE partitions_deposits ADD COLUMN declared_update TINYINT(1) NOT NULL DEFAULT 0;
