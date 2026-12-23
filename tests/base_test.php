<?php
declare(strict_types=1);
// Connexion directe à la base de test (SQLite ou MySQL/MariaDB) décrite par
// le config.php de la copie temporaire. Usage : $p = require 'tests/base_test.php';
return (function (): PDO {
    $cfg = require dirname(__DIR__) . '/config.php';
    return new PDO($cfg['db_dsn'], $cfg['db_user'], $cfg['db_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
})();
