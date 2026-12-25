-- Migration 022 : capo personnel en mode Jouer, choisi par chaque membre pour
-- un morceau (set_item_id = 0) ou pour ce morceau dans un set.
CREATE TABLE IF NOT EXISTS partitions_member_capos (
  member_id INTEGER NOT NULL,
  song_uuid TEXT NOT NULL,
  set_item_id INTEGER NOT NULL DEFAULT 0,
  capo INTEGER NOT NULL,
  updated_at TEXT NOT NULL,
  PRIMARY KEY (member_id, song_uuid, set_item_id)
);
CREATE INDEX IF NOT EXISTS idx_member_capos_song ON partitions_member_capos (song_uuid);
CREATE INDEX IF NOT EXISTS idx_member_capos_item ON partitions_member_capos (set_item_id);
