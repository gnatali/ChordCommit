<?php
declare(strict_types=1);
// Crée le premier administrateur : membre + compte.
// Usage : php bin/create-admin.php "Admin" admin@example.fr 'mot-de-passe'
require dirname(__DIR__) . '/src/bootstrap.php';

[, $name, $email, $password] = $argv + [null, null, null, null];
if (!$name || !$email || !$password || mb_strlen($password) < 10) {
    fwrite(STDERR, "Usage : php bin/create-admin.php \"Nom\" email 'mot-de-passe (10+)'\n");
    exit(1);
}
$email = mb_strtolower(trim($email));
$st = db()->prepare('SELECT id FROM partitions_users WHERE email = ?');
$st->execute([$email]);
if ($st->fetch()) {
    fwrite(STDERR, "Un compte existe déjà pour $email.\n");
    exit(1);
}
db()->prepare('INSERT INTO partitions_members (display_name, instruments, active, created_at) VALUES (?,?,1,?)')
    ->execute([$name, 'Guitare', now()]);
$memberId = (int)db()->lastInsertId();
db()->prepare('INSERT INTO partitions_users (member_id, email, password_hash, role, created_at)
               VALUES (?,?,?,?,?)')
    ->execute([$memberId, $email, password_hash($password, PASSWORD_ARGON2ID), 'admin', now()]);
echo "Administrateur créé : $name <$email> (membre $memberId).\n";
