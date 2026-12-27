-- Migration 028 : langue du site et des e-mails pour ce membre, « fr » ou
-- « en » (src/i18n.php). Les membres déjà inscrits restent en français.
ALTER TABLE partitions_members ADD COLUMN language TEXT NOT NULL DEFAULT 'fr';
