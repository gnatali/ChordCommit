-- Migration 027 : présentation des annotations sur la partition, « labels »
-- (étiquettes reliées au mot, les paroles ne bougent pas) ou « inline »
-- (texte dans la ligne, qui écarte les paroles). Suit le membre.
ALTER TABLE partitions_members ADD COLUMN play_annotation_style VARCHAR(10) NOT NULL DEFAULT 'labels';
