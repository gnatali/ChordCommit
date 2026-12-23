-- Avatar sans photo : lettres et couleur du cercle personnalisables par membre.
-- NULL = valeur par défaut déduite du nom affiché.
ALTER TABLE partitions_members ADD COLUMN avatar_initials VARCHAR(8) NULL;
ALTER TABLE partitions_members ADD COLUMN avatar_color VARCHAR(7) NULL;
