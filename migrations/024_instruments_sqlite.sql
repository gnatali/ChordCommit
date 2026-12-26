-- Migration 024 : instrument d'une partition (guitare ou ukulélé).
-- L'existant devient « guitar ». Doigtés et capos personnels sont désormais
-- propres à un instrument ; partitions_member_instruments garde l'instrument
-- qu'un membre a choisi d'afficher pour un morceau.
-- SQLite ne modifie pas une clé en place : les trois tables sont recopiées.
ALTER TABLE partitions_songs ADD COLUMN instrument TEXT NOT NULL DEFAULT 'guitar';
ALTER TABLE partitions_song_versions ADD COLUMN instrument TEXT NOT NULL DEFAULT 'guitar';
CREATE TABLE partitions_song_chord_fingerings_new (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  instrument TEXT NOT NULL DEFAULT 'guitar',
  chord_name TEXT NOT NULL,
  fingering TEXT NOT NULL,
  base_fret INTEGER NOT NULL DEFAULT 1,
  updated_by_member_id INTEGER REFERENCES partitions_members(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (song_uuid, instrument, chord_name)
);
INSERT INTO partitions_song_chord_fingerings_new (id, song_uuid, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at)
  SELECT id, song_uuid, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at FROM partitions_song_chord_fingerings;
DROP TABLE partitions_song_chord_fingerings;
ALTER TABLE partitions_song_chord_fingerings_new RENAME TO partitions_song_chord_fingerings;
CREATE TABLE partitions_shared_chord_fingerings_new (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  instrument TEXT NOT NULL DEFAULT 'guitar',
  chord_name TEXT NOT NULL,
  fingering TEXT NOT NULL,
  base_fret INTEGER NOT NULL DEFAULT 1,
  updated_by_member_id INTEGER REFERENCES partitions_members(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  UNIQUE (instrument, chord_name)
);
INSERT INTO partitions_shared_chord_fingerings_new (id, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at)
  SELECT id, chord_name, fingering, base_fret, updated_by_member_id, created_at, updated_at FROM partitions_shared_chord_fingerings;
DROP TABLE partitions_shared_chord_fingerings;
ALTER TABLE partitions_shared_chord_fingerings_new RENAME TO partitions_shared_chord_fingerings;
CREATE TABLE partitions_member_capos_new (
  member_id INTEGER NOT NULL,
  song_uuid TEXT NOT NULL,
  instrument TEXT NOT NULL DEFAULT 'guitar',
  set_item_id INTEGER NOT NULL DEFAULT 0,
  capo INTEGER NOT NULL,
  updated_at TEXT NOT NULL,
  PRIMARY KEY (member_id, song_uuid, instrument, set_item_id)
);
INSERT INTO partitions_member_capos_new (member_id, song_uuid, set_item_id, capo, updated_at)
  SELECT member_id, song_uuid, set_item_id, capo, updated_at FROM partitions_member_capos;
DROP TABLE partitions_member_capos;
ALTER TABLE partitions_member_capos_new RENAME TO partitions_member_capos;
CREATE INDEX IF NOT EXISTS idx_member_capos_song ON partitions_member_capos (song_uuid);
CREATE INDEX IF NOT EXISTS idx_member_capos_item ON partitions_member_capos (set_item_id);
CREATE TABLE IF NOT EXISTS partitions_member_instruments (
  member_id INTEGER NOT NULL,
  song_uuid TEXT NOT NULL,
  instrument TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  PRIMARY KEY (member_id, song_uuid)
);
CREATE INDEX IF NOT EXISTS idx_member_instruments_song ON partitions_member_instruments (song_uuid);
