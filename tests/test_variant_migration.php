<?php
declare(strict_types=1);
// Migration 014 sur base héritée simulée (conflits 5B) : SQLite temporaire,
// ou la base MySQL/MariaDB vide de CHORDCOMMIT_TEST_DSN, vidée à la fin.
$root = dirname(__DIR__);
$dsn = getenv('CHORDCOMMIT_TEST_DSN') ?: '';
$dialect = $dsn === '' ? 'sqlite' : 'mysql';
$file = sys_get_temp_dir() . '/partitions-variant-migration-' . getmypid() . '.sqlite';
if ($dialect === 'sqlite') {
    @unlink($file);
    $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} else {
    $pdo = new PDO($dsn, getenv('CHORDCOMMIT_TEST_USER') ?: null, getenv('CHORDCOMMIT_TEST_PASSWORD') ?: null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Seule une base vide est acceptée : le nettoyage final ne peut donc
    // supprimer que des tables créées ici.
    if ($pdo->query('SHOW TABLES')->fetchAll()) {
        fwrite(STDERR, "Base de test refusée : elle n'est pas vide.\n");
        exit(1);
    }
    register_shutdown_function(function () use ($pdo): void {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $pdo->exec("DROP TABLE `$table`");
        }
    });
}
$apply = function (string $name) use ($pdo, $root, $dialect): void {
    $sql = file_get_contents("$root/migrations/{$name}_$dialect.sql");
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
        $stmt = preg_replace('/^--.*$/m', '', $stmt);
        if (trim($stmt) !== '') $pdo->exec($stmt);
    }
};
foreach (glob("$root/migrations/*_$dialect.sql") as $f) {
    $v = basename($f, "_$dialect.sql");
    if ($v < '014') $apply($v);
}
$now = '2026-12-22 16:00:00';
$pdo->exec("INSERT INTO partitions_members (id,display_name,active,created_at) VALUES
  (1,'Guillaume',1,'$now'),(2,'Gérard',1,'$now'),(3,'Laurent',1,'$now')");
$uuid = '11111111-1111-4111-8111-111111111111';
$pdo->exec("INSERT INTO partitions_songs (uuid,title,content_hash,published_at,visibility)
  VALUES ('$uuid','Test','x','$now','public')");
$pdo->exec("INSERT INTO partitions_config_options (id,member_id,label,color,sort_order) VALUES
  (1,2,'Slide','#111111',1),(2,3,'Slide','#222222',1),(3,2,'12 Cordes','#333333',2)");
$pdo->exec("INSERT INTO partitions_song_member_configs VALUES ('$uuid',2,1),('$uuid',3,2)");
$pdo->exec("INSERT INTO partitions_sets (id,name,visibility,status,created_at,updated_at)
  VALUES (1,'Set','shared','draft','$now','$now')");
$pdo->exec("INSERT INTO partitions_set_parts (id,set_id,label,sort_order) VALUES (1,1,'Set 1',0)");
$pdo->exec("INSERT INTO partitions_set_items (id,set_id,part_id,position,song_uuid) VALUES (1,1,1,0,'$uuid')");
$pdo->exec("INSERT INTO partitions_set_item_configs VALUES (1,2,3)");
// Cajon assigné écrase Slide (fiche), Shake non assigné abandonné,
// Tambourin assigné écrase 12 Cordes (set).
$pdo->exec("INSERT INTO partitions_song_percussions (song_uuid,percussion_option_id,member_id)
  VALUES ('$uuid',1,2),('$uuid',2,NULL)");
$pdo->exec("INSERT INTO partitions_set_item_percussions (set_item_id,percussion_option_id,member_id)
  VALUES (1,3,2),(1,4,NULL)");
$pdo->exec("INSERT INTO partitions_deposits (user_id,member_id,filename,file_type,size_bytes,storage_path,
  title,author,config_label,percussion_label,status,deposited_at,visibility) VALUES
  (NULL,2,'a.pdf','pdf',1,'deposits/a.pdf','A','X',NULL,'Cajon','a_relire','$now','private'),
  (NULL,2,'b.pdf','pdf',1,'deposits/b.pdf','B','X','Slide','Shake','a_relire','$now','private')");
$pdo->exec("INSERT INTO partitions_journal (user_id,action,entity_type,entity_id,detail,created_at)
  VALUES (NULL,'annotation.percussion','song','$uuid','{}','$now')");
$apply('014_variant_fusion');
$fail = 0;
$check = function (string $name, $got, $want) use (&$fail): void {
    if ($got === $want) { echo "OK   migration variante : $name\n"; }
    else { $fail++; echo "ÉCHEC migration variante : $name (obtenu " . var_export($got, true)
        . ", attendu " . var_export($want, true) . ")\n"; }
};
$q = fn(string $sql) => $pdo->query($sql)->fetchColumn();
$check('catalogue 8 percussions + Slide + 12 Cordes', (int)$q(
    'SELECT COUNT(*) FROM partitions_config_options WHERE deleted_at IS NULL'), 10);
$check('catalogue global sans membre', (int)$q(
    'SELECT COUNT(*) FROM partitions_config_options WHERE member_id IS NOT NULL'), 0);
$check('Slide dédoublonné', (int)$q(
    "SELECT COUNT(*) FROM partitions_config_options WHERE label='Slide'"), 1);
$check('fiche : Cajon écrase Slide', $q(
    "SELECT o.label FROM partitions_song_member_configs c JOIN partitions_config_options o
       ON o.id=c.config_option_id WHERE c.member_id=2"), 'Cajon');
$check('fiche : Laurent garde Slide', $q(
    "SELECT o.label FROM partitions_song_member_configs c JOIN partitions_config_options o
       ON o.id=c.config_option_id WHERE c.member_id=3"), 'Slide');
$check('set : Tambourin écrase 12 Cordes', $q(
    "SELECT o.label FROM partitions_set_item_configs c JOIN partitions_config_options o
       ON o.id=c.config_option_id WHERE c.member_id=2"), 'Tambourin');
$check('sélections Gérard Slide/12/Cajon/Tambourin', (int)$q(
    'SELECT COUNT(*) FROM partitions_member_variants WHERE member_id=2'), 4);
$check('sélection Laurent Slide', (int)$q(
    'SELECT COUNT(*) FROM partitions_member_variants WHERE member_id=3'), 1);
$check('dépôt percussion seule reprise en variante', $q(
    "SELECT config_label FROM partitions_deposits WHERE title='A'"), 'Cajon');
$check('dépôt variante existante conservée', $q(
    "SELECT config_label FROM partitions_deposits WHERE title='B'"), 'Slide');
$tables = $pdo->query($dialect === 'sqlite'
    ? "SELECT name FROM sqlite_master WHERE type='table'" : 'SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$check('tables percussion supprimées', count(preg_grep('/percussion/', $tables)), 0);
$cols = $dialect === 'sqlite'
    ? array_column($pdo->query('PRAGMA table_info(partitions_deposits)')->fetchAll(PDO::FETCH_ASSOC), 'name')
    : $pdo->query('SHOW COLUMNS FROM partitions_deposits')->fetchAll(PDO::FETCH_COLUMN);
$check('colonne percussion_label supprimée', in_array('percussion_label', $cols, true), false);
$check('journal ancien lisible', (int)$q(
    "SELECT COUNT(*) FROM partitions_journal WHERE action='annotation.percussion'"), 1);
$detail = (string)$q("SELECT detail FROM partitions_journal WHERE action='migration.variant_fusion'");
$check('journal migration compteurs', str_contains($detail, '"song_percussions_unassigned":1')
    && str_contains($detail, '"set_percussions_assigned":1'), true);

// Migration 024 : l'existant devient « guitare », avec ses doigtés et ses capos.
$pdo->exec("INSERT INTO partitions_song_chord_fingerings (song_uuid,chord_name,fingering,base_fret,created_at,updated_at)
  VALUES ('$uuid','G','320033',1,'$now','$now')");
$pdo->exec("INSERT INTO partitions_shared_chord_fingerings (chord_name,fingering,base_fret,created_at,updated_at)
  VALUES ('Am','577555',5,'$now','$now')");
foreach (range(15, 23) as $n) {
    $apply(basename(glob("$root/migrations/0{$n}_*_$dialect.sql")[0], "_$dialect.sql"));
}
$pdo->exec("INSERT INTO partitions_member_capos (member_id,song_uuid,set_item_id,capo,updated_at) VALUES (2,'$uuid',1,5,'$now')");
$apply('024_instruments');
$row = fn(string $sql): string => implode('|', $pdo->query($sql)->fetch(PDO::FETCH_NUM) ?: []);
$check('024 : partition', $row("SELECT instrument FROM partitions_songs WHERE uuid='$uuid'"), 'guitar');
$check('024 : doigté du morceau', $row('SELECT song_uuid,instrument,chord_name,fingering,base_fret FROM partitions_song_chord_fingerings'),
    "$uuid|guitar|G|320033|1");
$check('024 : doigté partagé', $row('SELECT instrument,chord_name,fingering,base_fret FROM partitions_shared_chord_fingerings'), 'guitar|Am|577555|5');
$check('024 : capo personnel', $row('SELECT member_id,song_uuid,instrument,set_item_id,capo FROM partitions_member_capos'), "2|$uuid|guitar|1|5");
$pdo->exec("INSERT INTO partitions_song_chord_fingerings (song_uuid,instrument,chord_name,fingering,base_fret,created_at,updated_at)
  VALUES ('$uuid','ukulele','G','0232',1,'$now','$now')");
$pdo->exec("INSERT INTO partitions_shared_chord_fingerings (instrument,chord_name,fingering,base_fret,created_at,updated_at)
  VALUES ('ukulele','Am','2000',1,'$now','$now')");
$pdo->exec("INSERT INTO partitions_member_capos (member_id,song_uuid,instrument,set_item_id,capo,updated_at) VALUES (2,'$uuid','ukulele',1,0,'$now')");
$check('024 : un doigté et un capo par instrument', $row('SELECT (SELECT COUNT(*) FROM partitions_song_chord_fingerings),
  (SELECT COUNT(*) FROM partitions_shared_chord_fingerings), (SELECT COUNT(*) FROM partitions_member_capos)'), '2|2|2');
@unlink($file);
echo $fail === 0 ? "Migration variante : tout est vert\n" : "Migration variante : $fail échec(s)\n";
exit($fail === 0 ? 0 : 1);
