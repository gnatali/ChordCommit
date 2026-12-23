-- Migration 013 : éditeur visuel d'accord (22/12/2026).
-- Doigtés propres au morceau et bibliothèque partagée du groupe ;
-- priorité morceau > partagée > standard intégré. L'historique des
-- versions conserve aussi les doigtés du morceau (JSON).
CREATE TABLE IF NOT EXISTS partitions_song_chord_fingerings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  song_uuid VARCHAR(36) NOT NULL,
  chord_name VARCHAR(64) NOT NULL,
  fingering VARCHAR(32) NOT NULL,
  base_fret INT NOT NULL DEFAULT 1,
  updated_by_member_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_song_chord (song_uuid, chord_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS partitions_shared_chord_fingerings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  chord_name VARCHAR(64) NOT NULL,
  fingering VARCHAR(32) NOT NULL,
  base_fret INT NOT NULL DEFAULT 1,
  updated_by_member_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_shared_chord (chord_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE partitions_song_versions ADD COLUMN chord_fingerings TEXT NULL;
