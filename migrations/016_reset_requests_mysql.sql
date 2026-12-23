-- Migration 016 : demandes « Mot de passe oublié », pour les limiter par
-- e-mail et par adresse IP. Lignes effacées au bout d'une heure.
CREATE TABLE IF NOT EXISTS partitions_reset_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(255) NOT NULL,
  ip VARCHAR(255) NOT NULL,
  requested_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
