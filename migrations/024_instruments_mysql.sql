-- Migration 024 : instrument d'une partition (guitare ou ukulélé).
-- L'existant devient « guitar ». Doigtés et capos personnels sont désormais
-- propres à un instrument ; partitions_member_instruments garde l'instrument
-- qu'un membre a choisi d'afficher pour un morceau.
ALTER TABLE partitions_songs ADD COLUMN instrument VARCHAR(16) NOT NULL DEFAULT 'guitar';
ALTER TABLE partitions_song_versions ADD COLUMN instrument VARCHAR(16) NOT NULL DEFAULT 'guitar';
ALTER TABLE partitions_song_chord_fingerings
  ADD COLUMN instrument VARCHAR(16) NOT NULL DEFAULT 'guitar' AFTER song_uuid,
  DROP INDEX uq_song_chord,
  ADD UNIQUE KEY uq_song_chord (song_uuid, instrument, chord_name);
ALTER TABLE partitions_shared_chord_fingerings
  ADD COLUMN instrument VARCHAR(16) NOT NULL DEFAULT 'guitar' AFTER id,
  DROP INDEX uq_shared_chord,
  ADD UNIQUE KEY uq_shared_chord (instrument, chord_name);
ALTER TABLE partitions_member_capos
  ADD COLUMN instrument VARCHAR(16) NOT NULL DEFAULT 'guitar' AFTER song_uuid,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (member_id, song_uuid, instrument, set_item_id);
CREATE TABLE IF NOT EXISTS partitions_member_instruments (
  member_id INT UNSIGNED NOT NULL,
  song_uuid VARCHAR(36) NOT NULL,
  instrument VARCHAR(16) NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (member_id, song_uuid),
  INDEX idx_member_instruments_song (song_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
