-- Migration 020 : taille du texte des partitions en mode Jouer, en pourcentage
-- de la taille d'origine. Suit le membre sur tous ses appareils.
ALTER TABLE partitions_members ADD COLUMN play_text_size SMALLINT UNSIGNED NOT NULL DEFAULT 100;
