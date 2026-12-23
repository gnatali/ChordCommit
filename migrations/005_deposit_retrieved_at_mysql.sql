-- Récupération d'un dépôt par Muse via l'API : date de première récupération.
-- NULL = pas encore récupéré, annulation possible par le déposant.
ALTER TABLE partitions_deposits ADD COLUMN retrieved_at DATETIME NULL;
