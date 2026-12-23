-- Migration 012 : historique des versions d'une partition (éditeur site,
-- dissociation étape 1, 21/12/2026). Chaque enregistrement depuis
-- l'éditeur stocke le contenu d'AVANT ; restauration propriétaire/admin.
CREATE TABLE IF NOT EXISTS partitions_song_versions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  editor_user_id INTEGER REFERENCES partitions_users(id),
  editor_member_id INTEGER REFERENCES partitions_members(id),
  editor_name TEXT,
  title TEXT NOT NULL,
  author TEXT,
  song_key TEXT,
  capo INTEGER,
  tempo INTEGER,
  duration_seconds INTEGER,
  video_url TEXT,
  lyrics TEXT,
  tablature TEXT,
  chords TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX idx_song_versions_song ON partitions_song_versions(song_uuid, id);
