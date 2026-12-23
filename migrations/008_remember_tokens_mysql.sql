-- Option « Rester connecté » : jetons persistants (sélecteur + empreinte
-- SHA-256 du validateur, jamais le jeton en clair), rotation à chaque usage.
CREATE TABLE IF NOT EXISTS partitions_remember_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL REFERENCES partitions_users(id),
  selector VARCHAR(64) NOT NULL UNIQUE,
  validator_hash VARCHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_remember_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
