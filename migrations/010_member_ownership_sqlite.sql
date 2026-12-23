-- Migration 010 : propriété par membre (impersonation d'un musicien sans compte)
-- Sets et dépôts appartiennent à un membre, compte de connexion ou non.
ALTER TABLE partitions_sets ADD COLUMN created_by_member_id INTEGER;
UPDATE partitions_sets SET created_by_member_id =
  (SELECT member_id FROM partitions_users WHERE id = partitions_sets.created_by)
 WHERE created_by IS NOT NULL;
ALTER TABLE partitions_deposits ADD COLUMN member_id INTEGER;
UPDATE partitions_deposits SET member_id =
  (SELECT member_id FROM partitions_users WHERE id = partitions_deposits.user_id);
-- SQLite ne sait pas relâcher NOT NULL : reconstruction de la table dépôts
-- (user_id devient nullable pour un dépôt fait en impersonation d'un
-- musicien sans compte ; member_id porte alors la propriété).
CREATE TABLE partitions_deposits_new (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES partitions_users(id),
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
  processed_at TEXT,
  retrieved_at TEXT,
  update_of_song_uuid TEXT,
  update_of_deposit_id INTEGER,
  declared_update INTEGER NOT NULL DEFAULT 0,
  dismissed_at TEXT,
  dismissed_by_member_id INTEGER,
  member_id INTEGER
);
INSERT INTO partitions_deposits_new
  (id, user_id, filename, file_type, size_bytes, storage_path, title, author,
   duration_seconds, comments, config_label, percussion_label, status, song_uuid,
   refusal_reason, deposited_at, processed_at, retrieved_at, update_of_song_uuid,
   update_of_deposit_id, declared_update, dismissed_at, dismissed_by_member_id, member_id)
SELECT id, user_id, filename, file_type, size_bytes, storage_path, title, author,
   duration_seconds, comments, config_label, percussion_label, status, song_uuid,
   refusal_reason, deposited_at, processed_at, retrieved_at, update_of_song_uuid,
   update_of_deposit_id, declared_update, dismissed_at, dismissed_by_member_id, member_id
  FROM partitions_deposits;
DROP TABLE partitions_deposits;
ALTER TABLE partitions_deposits_new RENAME TO partitions_deposits;
