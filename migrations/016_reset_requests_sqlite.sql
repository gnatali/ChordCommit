-- Migration 016 : demandes « Mot de passe oublié », pour les limiter par
-- e-mail et par adresse IP. Lignes effacées au bout d'une heure.
CREATE TABLE IF NOT EXISTS partitions_reset_requests (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  email TEXT NOT NULL,
  ip TEXT NOT NULL,
  requested_at TEXT NOT NULL
);
