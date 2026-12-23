<?php
declare(strict_types=1);
/**
 * Sauvegarde avant déploiement, exécutée SUR le serveur par deploy.sh
 * (script transmis en stdin : `php -- <sha> < remote-backup.php`).
 *
 * Crée ~/backups/chordcommit-<date>-<sha court>/ contenant :
 *   code.tar.gz  public/, src/, migrations/, bin/, config.example.php
 *                (jamais config.php ni storage/)
 *   db.sql.gz    dump des seules tables partitions_ de la base configurée
 * Rotation : les 10 sauvegardes les plus récentes sont conservées.
 * Tout échec sort en erreur et bloque le déploiement.
 */
$sha = substr((string)($argv[1] ?? 'manuel'), 0, 7);
$root = getcwd();
$cfg = require $root . '/config.php';

$stamp = date('Ymd-His');
$dir = $root . '/backups/chordcommit-' . $stamp . '-' . $sha;
if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
    fwrite(STDERR, "Sauvegarde impossible : création de $dir\n");
    exit(1);
}

// --- Code ---
$tar = 'tar -czf ' . escapeshellarg($dir . '/code.tar.gz')
     . ' public src migrations bin config.example.php 2>&1';
exec($tar, $out, $code);
if ($code !== 0) {
    fwrite(STDERR, "Sauvegarde code échouée :\n" . implode("\n", $out) . "\n");
    exit(1);
}

// --- Base : tables partitions_ seulement (base éventuellement partagée) ---
$pdo = new PDO($cfg['db_dsn'], $cfg['db_user'] ?? null, $cfg['db_password'] ?? null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
if ($driver === 'mysql') {
    $tables = $pdo->query("SHOW TABLES LIKE 'partitions\\_%'")->fetchAll(PDO::FETCH_COLUMN);
} else {
    $tables = $pdo->query(
        "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'partitions\\_%' ESCAPE '\\'"
    )->fetchAll(PDO::FETCH_COLUMN);
}
sort($tables);
if ($tables === []) {
    fwrite(STDERR, "Sauvegarde base échouée : aucune table partitions_ trouvée\n");
    exit(1);
}

$gz = gzopen($dir . '/db.sql.gz', 'wb9');
gzwrite($gz, "-- ChordCommit, sauvegarde avant déploiement $stamp ($sha)\n");
gzwrite($gz, "SET FOREIGN_KEY_CHECKS=0;\n");
foreach ($tables as $table) {
    if ($driver === 'mysql') {
        $create = $pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
    } else {
        $create = $pdo->query(
            'SELECT sql FROM sqlite_master WHERE type=\'table\' AND name=' . $pdo->quote($table)
        )->fetchColumn();
    }
    gzwrite($gz, "\nDROP TABLE IF EXISTS `$table`;\n$create;\n");
    $rows = $pdo->query('SELECT * FROM `' . $table . '`');
    while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
        $values = array_map(
            fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v),
            array_values($row)
        );
        gzwrite($gz, "INSERT INTO `$table` VALUES (" . implode(',', $values) . ");\n");
    }
}
gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n");
gzclose($gz);

// --- Rotation : 10 sauvegardes ---
$all = glob($root . '/backups/chordcommit-*', GLOB_ONLYDIR) ?: [];
sort($all);
foreach (array_slice($all, 0, max(0, count($all) - 10)) as $old) {
    exec('rm -rf ' . escapeshellarg($old));
}

echo 'Sauvegarde : backups/' . basename($dir)
   . ' (' . count($tables) . " tables partitions_)\n";
