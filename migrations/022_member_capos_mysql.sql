-- Migration 022 : capo personnel en mode Jouer, choisi par chaque membre pour
-- un morceau (set_item_id = 0) ou pour ce morceau dans un set.
CREATE TABLE IF NOT EXISTS partitions_member_capos (
  member_id INT UNSIGNED NOT NULL,
  song_uuid VARCHAR(36) NOT NULL,
  set_item_id INT UNSIGNED NOT NULL DEFAULT 0,
  capo INT NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (member_id, song_uuid, set_item_id),
  INDEX idx_member_capos_song (song_uuid),
  INDEX idx_member_capos_item (set_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
