-- Clés d'accès (passkeys WebAuthn) : clé publique PEM seulement, compteur
-- anti-clonage, nom donné par le membre, révocation logique. Clé liée au
-- domaine (RP id) : à recréer si le domaine change.
CREATE TABLE IF NOT EXISTS partitions_passkey_credentials (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL REFERENCES partitions_users(id),
  member_id INT UNSIGNED NOT NULL REFERENCES partitions_members(id),
  credential_id VARCHAR(512) NOT NULL UNIQUE,
  public_key_pem TEXT NOT NULL,
  alg INT NOT NULL,
  sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
  transports VARCHAR(255) NULL,
  name VARCHAR(120) NOT NULL,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  revoked_at DATETIME NULL,
  INDEX idx_passkey_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
