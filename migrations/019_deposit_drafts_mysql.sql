-- Migration 019 : brouillon d'analyse d'un dépôt, relu et corrigé sur le site.
-- Une ligne par dépôt à relire, effacée dès la décision. info : JSON des
-- notes et des informations sans champ sur le site (accordage, doigtés…).
CREATE TABLE IF NOT EXISTS partitions_deposit_drafts (
  deposit_id INT UNSIGNED PRIMARY KEY REFERENCES partitions_deposits(id),
  title VARCHAR(255) NOT NULL,
  author VARCHAR(255) NULL,
  song_key VARCHAR(32) NULL,
  capo INT NULL,
  tempo INT NULL,
  duration_seconds INT NULL,
  lyrics MEDIUMTEXT NOT NULL,
  tablature MEDIUMTEXT NULL,
  info MEDIUMTEXT NOT NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  analysed_at DATETIME NOT NULL,
  edited_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
