-- Migration 013 : éditeur visuel d'accord (22/12/2026).
-- Doigtés propres au morceau et bibliothèque partagée du groupe ;
-- priorité morceau > partagée > standard intégré. L'historique des
-- versions conserve aussi les doigtés du morceau (JSON).
CREATE TABLE IF NOT EXISTS partitions_song_chord_fingerings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  chord_name TEXT NOT NULL,
  fingering TEXT NOT NULL,
  base_fret INTEGER NOT NULL DEFAULT 1,
  updated_by_member_id INTEGER REFERENCES partitions_members(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (song_uuid, chord_name)
);
CREATE TABLE IF NOT EXISTS partitions_shared_chord_fingerings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  chord_name TEXT NOT NULL UNIQUE,
  fingering TEXT NOT NULL,
  base_fret INTEGER NOT NULL DEFAULT 1,
  updated_by_member_id INTEGER REFERENCES partitions_members(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
ALTER TABLE partitions_song_versions ADD COLUMN chord_fingerings TEXT;
