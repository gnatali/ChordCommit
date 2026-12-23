-- Migration 012 : historique des versions d'une partition (éditeur site,
-- dissociation étape 1, 21/12/2026). Chaque enregistrement depuis
-- l'éditeur stocke le contenu d'AVANT ; restauration propriétaire/admin.
CREATE TABLE IF NOT EXISTS partitions_song_versions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  song_uuid VARCHAR(36) NOT NULL,
  editor_user_id INT UNSIGNED NULL,
  editor_member_id INT UNSIGNED NULL,
  editor_name VARCHAR(190) NULL,
  title VARCHAR(255) NOT NULL,
  author VARCHAR(255) NULL,
  song_key VARCHAR(32) NULL,
  capo INT NULL,
  tempo INT NULL,
  duration_seconds INT NULL,
  video_url VARCHAR(512) NULL,
  lyrics MEDIUMTEXT NULL,
  tablature MEDIUMTEXT NULL,
  chords TEXT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_song_versions_song (song_uuid, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
