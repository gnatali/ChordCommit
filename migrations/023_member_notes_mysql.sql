-- Migration 023 : notes personnelles sur les partitions, visibles en mode
-- Jouer par leur seul auteur. line_key : empreinte du texte de la ligne sans
-- ses accords et de son rang parmi les lignes identiques, ou « general ».
CREATE TABLE IF NOT EXISTS partitions_member_notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id INT UNSIGNED NOT NULL,
  song_uuid VARCHAR(36) NOT NULL,
  line_key VARCHAR(40) NOT NULL,
  line_text VARCHAR(255) NOT NULL,
  note TEXT NOT NULL,
  updated_at DATETIME NOT NULL,
  UNIQUE KEY uq_member_note (member_id, song_uuid, line_key),
  INDEX idx_member_notes_song (song_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
