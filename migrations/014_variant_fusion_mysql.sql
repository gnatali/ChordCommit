-- Migration 014 : fusion Percussion / Variante (22/12/2026, choix 1A 2A 3A 4A 5B).
-- partitions_config_options devient le catalogue global « Variantes de jeu »
-- (member_id NULL) ; partitions_member_variants porte les variantes cochées
-- par membre. Une percussion assignée écrase la variante existante (5B),
-- les percussions non assignées sont abandonnées. Journal ancien conservé.
CREATE TABLE IF NOT EXISTS partitions_member_variants (
  member_id INT UNSIGNED NOT NULL REFERENCES partitions_members(id),
  config_option_id INT UNSIGNED NOT NULL REFERENCES partitions_config_options(id),
  PRIMARY KEY (member_id, config_option_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO partitions_journal (user_id, action, entity_type, entity_id, detail, created_at)
SELECT NULL, 'migration.variant_fusion', 'schema', '014',
  CONCAT('{"percussion_values":', (SELECT COUNT(*) FROM partitions_percussion_options WHERE deleted_at IS NULL),
  ',"song_percussions_assigned":', (SELECT COUNT(*) FROM partitions_song_percussions WHERE member_id IS NOT NULL),
  ',"song_percussions_unassigned":', (SELECT COUNT(*) FROM partitions_song_percussions WHERE member_id IS NULL),
  ',"set_percussions_assigned":', (SELECT COUNT(*) FROM partitions_set_item_percussions WHERE member_id IS NOT NULL),
  ',"set_percussions_unassigned":', (SELECT COUNT(*) FROM partitions_set_item_percussions WHERE member_id IS NULL),
  ',"member_variant_options":', (SELECT COUNT(*) FROM partitions_config_options WHERE member_id IS NOT NULL AND deleted_at IS NULL),
  ',"song_variants":', (SELECT COUNT(*) FROM partitions_song_member_configs),
  ',"set_variants":', (SELECT COUNT(*) FROM partitions_set_item_configs), '}'),
  NOW();
ALTER TABLE partitions_config_options MODIFY member_id INT UNSIGNED NULL;
INSERT INTO partitions_config_options (member_id, label, color, sort_order)
SELECT NULL, p.label,
  CASE p.label WHEN 'Cajon' THEN '#7a4a21' WHEN 'Shake' THEN '#31572c'
    WHEN 'Tambourin' THEN '#6d3b8a' WHEN 'Maracas' THEN '#8a3324'
    WHEN 'Œuf' THEN '#5c5c1e' WHEN 'Poivron' THEN '#1f5f5b'
    WHEN 'Cajon + pied' THEN '#5a3a6e' WHEN 'Shake + pied' THEN '#274c77'
    ELSE '#3a5f2a' END,
  p.sort_order
FROM partitions_percussion_options p
WHERE (p.deleted_at IS NULL
  OR EXISTS (SELECT 1 FROM partitions_song_percussions x WHERE x.percussion_option_id = p.id AND x.member_id IS NOT NULL)
  OR EXISTS (SELECT 1 FROM partitions_set_item_percussions x WHERE x.percussion_option_id = p.id AND x.member_id IS NOT NULL))
  AND NOT EXISTS (SELECT 1 FROM partitions_config_options c WHERE c.label = p.label AND c.deleted_at IS NULL);
INSERT IGNORE INTO partitions_member_variants (member_id, config_option_id)
SELECT o.member_id, (SELECT MIN(c.id) FROM partitions_config_options c WHERE c.label = o.label AND c.deleted_at IS NULL)
FROM partitions_config_options o
WHERE o.member_id IS NOT NULL AND o.deleted_at IS NULL;
UPDATE partitions_song_member_configs smc
JOIN partitions_config_options o ON o.id = smc.config_option_id
SET smc.config_option_id = (SELECT MIN(c.id) FROM partitions_config_options c WHERE c.label = o.label AND c.deleted_at IS NULL);
UPDATE partitions_set_item_configs sic
JOIN partitions_config_options o ON o.id = sic.config_option_id
SET sic.config_option_id = (SELECT MIN(c.id) FROM partitions_config_options c WHERE c.label = o.label AND c.deleted_at IS NULL);
DELETE o FROM partitions_config_options o
LEFT JOIN (SELECT label, MIN(id) AS keep_id FROM partitions_config_options WHERE deleted_at IS NULL GROUP BY label) k
  ON k.keep_id = o.id
WHERE o.deleted_at IS NOT NULL OR k.keep_id IS NULL;
UPDATE partitions_config_options SET member_id = NULL;
INSERT IGNORE INTO partitions_member_variants (member_id, config_option_id)
SELECT x.member_id, c.id FROM partitions_song_percussions x
JOIN partitions_percussion_options p ON p.id = x.percussion_option_id
JOIN partitions_config_options c ON c.label = p.label
WHERE x.member_id IS NOT NULL;
INSERT IGNORE INTO partitions_member_variants (member_id, config_option_id)
SELECT x.member_id, c.id FROM partitions_set_item_percussions x
JOIN partitions_percussion_options p ON p.id = x.percussion_option_id
JOIN partitions_config_options c ON c.label = p.label
WHERE x.member_id IS NOT NULL;
INSERT INTO partitions_song_member_configs (song_uuid, member_id, config_option_id)
SELECT x.song_uuid, x.member_id, c.id FROM partitions_song_percussions x
JOIN partitions_percussion_options p ON p.id = x.percussion_option_id
JOIN partitions_config_options c ON c.label = p.label
WHERE x.member_id IS NOT NULL ORDER BY x.id
ON DUPLICATE KEY UPDATE config_option_id = VALUES(config_option_id);
INSERT INTO partitions_set_item_configs (set_item_id, member_id, config_option_id)
SELECT x.set_item_id, x.member_id, c.id FROM partitions_set_item_percussions x
JOIN partitions_percussion_options p ON p.id = x.percussion_option_id
JOIN partitions_config_options c ON c.label = p.label
WHERE x.member_id IS NOT NULL ORDER BY x.id
ON DUPLICATE KEY UPDATE config_option_id = VALUES(config_option_id);
UPDATE partitions_deposits SET config_label = percussion_label
WHERE (config_label IS NULL OR TRIM(config_label) = '')
  AND percussion_label IS NOT NULL AND TRIM(percussion_label) <> '';
ALTER TABLE partitions_deposits DROP COLUMN percussion_label;
DROP TABLE partitions_set_item_percussions;
DROP TABLE partitions_song_percussions;
DROP TABLE partitions_percussion_options;
CREATE UNIQUE INDEX idx_config_options_label ON partitions_config_options(label);
