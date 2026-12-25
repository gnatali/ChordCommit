-- Migration 023 : notes personnelles sur les partitions, visibles en mode
-- Jouer par leur seul auteur. line_key : empreinte du texte de la ligne sans
-- ses accords et de son rang parmi les lignes identiques, ou « general ».
CREATE TABLE IF NOT EXISTS partitions_member_notes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  member_id INTEGER NOT NULL,
  song_uuid TEXT NOT NULL,
  line_key TEXT NOT NULL,
  line_text TEXT NOT NULL,
  note TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (member_id, song_uuid, line_key)
);
CREATE INDEX IF NOT EXISTS idx_member_notes_song ON partitions_member_notes (song_uuid);
