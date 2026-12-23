-- Migration 001 : schéma initial (20 tables de la spec + login_attempts technique) — mysql

CREATE TABLE IF NOT EXISTS partitions_members (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  display_name VARCHAR(255) NOT NULL,
  instruments VARCHAR(255),
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  deleted_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id INT UNSIGNED NOT NULL UNIQUE REFERENCES partitions_members(id),
  email VARCHAR(255) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(255) NOT NULL DEFAULT 'member',
  disabled_at DATETIME,
  last_login_at DATETIME,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_invitations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id INT UNSIGNED NOT NULL REFERENCES partitions_members(id),
  email VARCHAR(255) NOT NULL,
  token_hash VARCHAR(255) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  accepted_at DATETIME,
  created_by INT UNSIGNED REFERENCES partitions_users(id),
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL REFERENCES partitions_users(id),
  token_hash VARCHAR(255) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  used_at DATETIME,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_songs (
  uuid CHAR(36) PRIMARY KEY,
  title VARCHAR(255) NOT NULL,
  author VARCHAR(255),
  song_key VARCHAR(255),
  capo INT,
  tempo INT,
  difficulty INT,
  rhythm VARCHAR(255),
  chords TEXT,
  lyrics TEXT,
  tablature TEXT,
  video_url VARCHAR(255),
  content_hash VARCHAR(255) NOT NULL,
  published_at DATETIME NOT NULL,
  deleted_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_song_files (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  song_uuid CHAR(36) NOT NULL REFERENCES partitions_songs(uuid),
  filename VARCHAR(255) NOT NULL,
  file_type VARCHAR(255) NOT NULL,
  size_bytes INT NOT NULL,
  storage_path VARCHAR(255) NOT NULL,
  content_hash VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_song_group (
  song_uuid CHAR(36) PRIMARY KEY REFERENCES partitions_songs(uuid),
  duration_seconds INT,
  comments TEXT,
  added_year INT,
  updated_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_song_years (
  song_uuid CHAR(36) NOT NULL REFERENCES partitions_songs(uuid),
  year INT NOT NULL,
  PRIMARY KEY (song_uuid, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_config_options (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id INT UNSIGNED NOT NULL REFERENCES partitions_members(id),
  label VARCHAR(255) NOT NULL,
  color VARCHAR(255),
  sort_order INT NOT NULL DEFAULT 0,
  deleted_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_song_member_configs (
  song_uuid CHAR(36) NOT NULL REFERENCES partitions_songs(uuid),
  member_id INT UNSIGNED NOT NULL REFERENCES partitions_members(id),
  config_option_id INT UNSIGNED NOT NULL REFERENCES partitions_config_options(id),
  PRIMARY KEY (song_uuid, member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_percussion_options (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  label VARCHAR(255) NOT NULL UNIQUE,
  sort_order INT NOT NULL DEFAULT 0,
  deleted_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_song_percussions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  song_uuid CHAR(36) NOT NULL REFERENCES partitions_songs(uuid),
  percussion_option_id INT UNSIGNED NOT NULL REFERENCES partitions_percussion_options(id),
  member_id INT UNSIGNED REFERENCES partitions_members(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_sets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  event_date DATE,
  place VARCHAR(255),
  visibility VARCHAR(255) NOT NULL DEFAULT 'shared',
  status VARCHAR(255) NOT NULL DEFAULT 'draft',
  parent_set_id INT UNSIGNED REFERENCES partitions_sets(id),
  created_by INT UNSIGNED REFERENCES partitions_users(id),
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  deleted_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_set_parts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  set_id INT UNSIGNED NOT NULL REFERENCES partitions_sets(id),
  label VARCHAR(255) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_set_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  set_id INT UNSIGNED NOT NULL REFERENCES partitions_sets(id),
  part_id INT UNSIGNED REFERENCES partitions_set_parts(id),
  position INT NOT NULL DEFAULT 0,
  song_uuid CHAR(36) NOT NULL REFERENCES partitions_songs(uuid),
  transpose_semitones INT NOT NULL DEFAULT 0,
  capo INT,
  note TEXT,
  choir_level INT NOT NULL DEFAULT 0,
  recording VARCHAR(255),
  duration_override_seconds INT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_set_item_configs (
  set_item_id INT UNSIGNED NOT NULL REFERENCES partitions_set_items(id),
  member_id INT UNSIGNED NOT NULL REFERENCES partitions_members(id),
  config_option_id INT UNSIGNED NOT NULL REFERENCES partitions_config_options(id),
  PRIMARY KEY (set_item_id, member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_set_item_percussions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  set_item_id INT UNSIGNED NOT NULL REFERENCES partitions_set_items(id),
  percussion_option_id INT UNSIGNED NOT NULL REFERENCES partitions_percussion_options(id),
  member_id INT UNSIGNED REFERENCES partitions_members(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_deposits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL REFERENCES partitions_users(id),
  filename VARCHAR(255) NOT NULL,
  file_type VARCHAR(255) NOT NULL,
  size_bytes INT NOT NULL,
  storage_path VARCHAR(255) NOT NULL,
  title VARCHAR(255) NOT NULL,
  author VARCHAR(255) NOT NULL,
  duration_seconds INT,
  comments TEXT,
  config_label VARCHAR(255),
  percussion_label VARCHAR(255),
  status VARCHAR(255) NOT NULL DEFAULT 'a_relire',
  song_uuid CHAR(36),
  refusal_reason TEXT,
  deposited_at DATETIME NOT NULL,
  processed_at DATETIME
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_journal (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED REFERENCES partitions_users(id),
  action VARCHAR(255) NOT NULL,
  entity_type VARCHAR(255) NOT NULL,
  entity_id VARCHAR(255),
  detail TEXT,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_sync_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  direction VARCHAR(255) NOT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME,
  item_count INT NOT NULL DEFAULT 0,
  errors TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS partitions_login_attempts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(255) NOT NULL,
  ip VARCHAR(255),
  attempted_at DATETIME NOT NULL,
  success TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_songs_title ON partitions_songs(title);

CREATE INDEX idx_set_items_set ON partitions_set_items(set_id, part_id, position);

CREATE INDEX idx_deposits_status ON partitions_deposits(status);

CREATE INDEX idx_journal_entity ON partitions_journal(entity_type, entity_id);

CREATE INDEX idx_login_email ON partitions_login_attempts(email, attempted_at);

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Cajon', 0) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Shake', 1) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Tambourin', 2) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Maracas', 3) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Œuf', 4) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Poivron', 5) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Cajon + pied', 6) ON DUPLICATE KEY UPDATE label=label;

INSERT INTO partitions_percussion_options (label, sort_order) VALUES ('Shake + pied', 7) ON DUPLICATE KEY UPDATE label=label;
