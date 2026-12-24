-- Migration 019 : brouillon d'analyse d'un dépôt, relu et corrigé sur le site.
-- Une ligne par dépôt à relire, effacée dès la décision. info : JSON des
-- notes et des informations sans champ sur le site (accordage, doigtés…).
CREATE TABLE IF NOT EXISTS partitions_deposit_drafts (
  deposit_id INTEGER PRIMARY KEY REFERENCES partitions_deposits(id),
  title TEXT NOT NULL,
  author TEXT,
  song_key TEXT,
  capo INTEGER,
  tempo INTEGER,
  duration_seconds INTEGER,
  lyrics TEXT NOT NULL,
  tablature TEXT,
  info TEXT NOT NULL,
  revision INTEGER NOT NULL DEFAULT 1,
  analysed_at TEXT NOT NULL,
  edited_at TEXT
);
