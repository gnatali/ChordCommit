-- Option « Rester connecté » : jetons persistants (sélecteur + empreinte
-- SHA-256 du validateur, jamais le jeton en clair), rotation à chaque usage.
CREATE TABLE IF NOT EXISTS partitions_remember_tokens (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES partitions_users(id),
  selector TEXT NOT NULL UNIQUE,
  validator_hash TEXT NOT NULL,
  expires_at TEXT NOT NULL,
  last_used_at TEXT,
  user_agent TEXT,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_remember_user ON partitions_remember_tokens(user_id);
