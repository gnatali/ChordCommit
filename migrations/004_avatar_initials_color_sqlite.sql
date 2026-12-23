-- Avatar sans photo : lettres et couleur du cercle personnalisables par membre.
-- NULL = valeur par défaut déduite du nom affiché.
ALTER TABLE partitions_members ADD COLUMN avatar_initials TEXT;
ALTER TABLE partitions_members ADD COLUMN avatar_color TEXT;
