-- Migration 025 : instrument proposé par l'analyse d'un dépôt, confirmé à la relecture.
ALTER TABLE partitions_deposit_drafts ADD COLUMN instrument TEXT NOT NULL DEFAULT 'guitar';
