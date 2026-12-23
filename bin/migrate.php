<?php
declare(strict_types=1);
// Applique les migrations versionnées non encore jouées.
// Usage : php bin/migrate.php
require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS partitions_schema_migrations (
    version VARCHAR(50) PRIMARY KEY, applied_at DATETIME NOT NULL)');
$done = $pdo->query('SELECT version FROM partitions_schema_migrations')
            ->fetchAll(PDO::FETCH_COLUMN);
$dialect = is_sqlite() ? 'sqlite' : 'mysql';
$files = glob(APP_ROOT . '/migrations/*_' . $dialect . '.sql');
sort($files);
foreach ($files as $file) {
    $version = basename($file, '_' . $dialect . '.sql');
    if (in_array($version, $done, true)) {
        echo "$version : déjà appliquée\n";
        continue;
    }
    $sql = file_get_contents($file);
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
        // Retire les lignes de commentaire en tête d'instruction.
        $stmt = preg_replace('/^--.*$/m', '', $stmt);
        if (trim($stmt) !== '') {
            $pdo->exec($stmt);
        }
    }
    $pdo->prepare('INSERT INTO partitions_schema_migrations (version, applied_at) VALUES (?, ?)')
        ->execute([$version, now()]);
    echo "$version : appliquée\n";
}
echo "Migrations terminées.\n";
