-- Migration 026 : annotations posées sur un endroit précis de la partition,
-- privées ou partagées. line_key : empreinte du texte de la ligne sans ses
-- accords et de son rang parmi les lignes identiques, ou « general ».
-- char_pos : rang du caractère dans la ligne, sans accords ni espaces ; rang
-- de l'accord dans une ligne sans paroles.
-- partitions_member_notes, reprise ici, n'est plus utilisée mais reste en
-- place pour permettre un retour en arrière.
CREATE TABLE IF NOT EXISTS partitions_annotations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  member_id INT UNSIGNED NOT NULL,
  song_uuid VARCHAR(36) NOT NULL,
  line_key VARCHAR(40) NOT NULL,
  line_text VARCHAR(255) NOT NULL,
  char_pos INT UNSIGNED NOT NULL DEFAULT 0,
  body TEXT NOT NULL,
  shared TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  INDEX idx_annotations_song (song_uuid, member_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO partitions_annotations (member_id, song_uuid, line_key, line_text, char_pos, body, shared, updated_at)
  SELECT n.member_id, n.song_uuid, n.line_key, n.line_text, 0, n.note, 0, n.updated_at
  FROM partitions_member_notes n
  WHERE NOT EXISTS (SELECT 1 FROM partitions_annotations a WHERE a.member_id = n.member_id
                    AND a.song_uuid = n.song_uuid AND a.line_key = n.line_key AND a.updated_at = n.updated_at)
  ORDER BY n.id;
-- Ce que le mode Jouer montre : « all », « no-chords », « no-annotations »
-- ou « lyrics » (paroles seules). Suit le membre.
ALTER TABLE partitions_members ADD COLUMN play_display VARCHAR(16) NOT NULL DEFAULT 'all';
