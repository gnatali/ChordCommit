-- Clés d'accès (passkeys WebAuthn) : clé publique PEM seulement, compteur
-- anti-clonage, nom donné par le membre, révocation logique. Clé liée au
-- domaine (RP id) : à recréer si le domaine change.
CREATE TABLE IF NOT EXISTS partitions_passkey_credentials (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES partitions_users(id),
  member_id INTEGER NOT NULL REFERENCES partitions_members(id),
  credential_id TEXT NOT NULL UNIQUE,
  public_key_pem TEXT NOT NULL,
  alg INTEGER NOT NULL,
  sign_count INTEGER NOT NULL DEFAULT 0,
  transports TEXT,
  name TEXT NOT NULL,
  created_at TEXT NOT NULL,
  last_used_at TEXT,
  revoked_at TEXT
);
CREATE INDEX IF NOT EXISTS idx_passkey_user ON partitions_passkey_credentials(user_id);
