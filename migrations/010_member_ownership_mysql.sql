-- Migration 010 : propriété par membre (impersonation d'un musicien sans compte)
-- Sets et dépôts appartiennent à un membre, compte de connexion ou non.
ALTER TABLE partitions_sets ADD COLUMN created_by_member_id INT UNSIGNED NULL;
UPDATE partitions_sets s JOIN partitions_users u ON u.id = s.created_by
   SET s.created_by_member_id = u.member_id WHERE s.created_by IS NOT NULL;
ALTER TABLE partitions_deposits ADD COLUMN member_id INT UNSIGNED NULL;
UPDATE partitions_deposits d JOIN partitions_users u ON u.id = d.user_id
   SET d.member_id = u.member_id;
ALTER TABLE partitions_deposits MODIFY user_id INT UNSIGNED NULL;
