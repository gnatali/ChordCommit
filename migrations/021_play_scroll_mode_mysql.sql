-- Migration 021 : défilement automatique du mode Jouer, « speed » (vitesse
-- réglable) ou « duration » (selon la durée du morceau). Suit le membre.
ALTER TABLE partitions_members ADD COLUMN play_scroll_mode VARCHAR(10) NOT NULL DEFAULT 'speed';
