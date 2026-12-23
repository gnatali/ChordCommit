-- Retrait d'un dépôt finalisé (intégré/refusé/annulé) de la liste du déposant.
-- Masquage seul : dépôt, fichier et historique conservés, admin voit tout.
ALTER TABLE partitions_deposits ADD COLUMN dismissed_at DATETIME NULL;
ALTER TABLE partitions_deposits ADD COLUMN dismissed_by_member_id INT UNSIGNED NULL;
