-- Migration 001 : schéma initial (20 tables de la spec + login_attempts technique) — sqlite

PRAGMA foreign_keys=ON;

CREATE TABLE IF NOT EXISTS partitions_members (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  display_name TEXT NOT NULL,
  instruments TEXT,
  active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  deleted_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  member_id INTEGER NOT NULL UNIQUE REFERENCES partitions_members(id),
  email TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'member',
  disabled_at TEXT,
  last_login_at TEXT,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS partitions_invitations (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  member_id INTEGER NOT NULL REFERENCES partitions_members(id),
  email TEXT NOT NULL,
  token_hash TEXT NOT NULL UNIQUE,
  expires_at TEXT NOT NULL,
  accepted_at TEXT,
  created_by INTEGER REFERENCES partitions_users(id),
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS partitions_password_resets (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES partitions_users(id),
  token_hash TEXT NOT NULL UNIQUE,
  expires_at TEXT NOT NULL,
  used_at TEXT,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS partitions_songs (
  uuid TEXT PRIMARY KEY,
  title TEXT NOT NULL,
  author TEXT,
  song_key TEXT,
  capo INTEGER,
  tempo INTEGER,
  difficulty INTEGER,
  rhythm TEXT,
  chords TEXT,
  lyrics TEXT,
  tablature TEXT,
  video_url TEXT,
  content_hash TEXT NOT NULL,
  published_at TEXT NOT NULL,
  deleted_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_song_files (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  filename TEXT NOT NULL,
  file_type TEXT NOT NULL,
  size_bytes INTEGER NOT NULL,
  storage_path TEXT NOT NULL,
  content_hash TEXT NOT NULL,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS partitions_song_group (
  song_uuid TEXT PRIMARY KEY REFERENCES partitions_songs(uuid),
  duration_seconds INTEGER,
  comments TEXT,
  added_year INTEGER,
  updated_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_song_years (
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  year INTEGER NOT NULL,
  PRIMARY KEY (song_uuid, year)
);

CREATE TABLE IF NOT EXISTS partitions_config_options (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  member_id INTEGER NOT NULL REFERENCES partitions_members(id),
  label TEXT NOT NULL,
  color TEXT,
  sort_order INTEGER NOT NULL DEFAULT 0,
  deleted_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_song_member_configs (
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  member_id INTEGER NOT NULL REFERENCES partitions_members(id),
  config_option_id INTEGER NOT NULL REFERENCES partitions_config_options(id),
  PRIMARY KEY (song_uuid, member_id)
);

CREATE TABLE IF NOT EXISTS partitions_percussion_options (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  label TEXT NOT NULL UNIQUE,
  sort_order INTEGER NOT NULL DEFAULT 0,
  deleted_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_song_percussions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  percussion_option_id INTEGER NOT NULL REFERENCES partitions_percussion_options(id),
  member_id INTEGER REFERENCES partitions_members(id)
);

CREATE TABLE IF NOT EXISTS partitions_sets (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  event_date TEXT,
  place TEXT,
  visibility TEXT NOT NULL DEFAULT 'shared',
  status TEXT NOT NULL DEFAULT 'draft',
  parent_set_id INTEGER REFERENCES partitions_sets(id),
  created_by INTEGER REFERENCES partitions_users(id),
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  deleted_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_set_parts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  set_id INTEGER NOT NULL REFERENCES partitions_sets(id),
  label TEXT NOT NULL,
  sort_order INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS partitions_set_items (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  set_id INTEGER NOT NULL REFERENCES partitions_sets(id),
  part_id INTEGER REFERENCES partitions_set_parts(id),
  position INTEGER NOT NULL DEFAULT 0,
  song_uuid TEXT NOT NULL REFERENCES partitions_songs(uuid),
  transpose_semitones INTEGER NOT NULL DEFAULT 0,
  capo INTEGER,
  note TEXT,
  choir_level INTEGER NOT NULL DEFAULT 0,
  recording TEXT,
  duration_override_seconds INTEGER
);

CREATE TABLE IF NOT EXISTS partitions_set_item_configs (
  set_item_id INTEGER NOT NULL REFERENCES partitions_set_items(id),
  member_id INTEGER NOT NULL REFERENCES partitions_members(id),
  config_option_id INTEGER NOT NULL REFERENCES partitions_config_options(id),
  PRIMARY KEY (set_item_id, member_id)
);

CREATE TABLE IF NOT EXISTS partitions_set_item_percussions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  set_item_id INTEGER NOT NULL REFERENCES partitions_set_items(id),
  percussion_option_id INTEGER NOT NULL REFERENCES partitions_percussion_options(id),
  member_id INTEGER REFERENCES partitions_members(id)
);

CREATE TABLE IF NOT EXISTS partitions_deposits (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES partitions_users(id),
  filename TEXT NOT NULL,
  file_type TEXT NOT NULL,
  size_bytes INTEGER NOT NULL,
  storage_path TEXT NOT NULL,
  title TEXT NOT NULL,
  author TEXT NOT NULL,
  duration_seconds INTEGER,
  comments TEXT,
  config_label TEXT,
  percussion_label TEXT,
  status TEXT NOT NULL DEFAULT 'a_relire',
  song_uuid TEXT,
  refusal_reason TEXT,
  deposited_at TEXT NOT NULL,
  processed_at TEXT
);

CREATE TABLE IF NOT EXISTS partitions_journal (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES partitions_users(id),
  action TEXT NOT NULL,
  entity_type TEXT NOT NULL,
  entity_id TEXT,
  detail TEXT,
  created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS partitions_sync_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  direction TEXT NOT NULL,
  started_at TEXT NOT NULL,
  finished_at TEXT,
  item_count INTEGER NOT NULL DEFAULT 0,
  errors TEXT
);

CREATE TABLE IF NOT EXISTS partitions_login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL,
  ip TEXT,
  attempted_at TEXT NOT NULL,
  success INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX idx_songs_title ON partitions_songs(title);

CREATE INDEX idx_set_items_set ON partitions_set_items(set_id, part_id, position);

CREATE INDEX idx_deposits_status ON partitions_deposits(status);

CREATE INDEX idx_journal_entity ON partitions_journal(entity_type, entity_id);

CREATE INDEX idx_login_email ON partitions_login_attempts(email, attempted_at);

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Cajon', 0) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Shake', 1) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Tambourin', 2) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Maracas', 3) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Œuf', 4) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Poivron', 5) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Cajon + pied', 6) ON CONFLICT(label) DO NOTHING;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Shake + pied', 7) ON CONFLICT(label) DO NOTHING;
