<?php
declare(strict_types=1);
// Doigtés gardés en mémoire pendant la requête : une seule lecture par
// morceau, et toute écriture est visible aussitôt.
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/instruments.php';
require_once dirname(__DIR__) . '/src/editor.php';
require dirname(__DIR__) . '/src/chord_editor.php';

// Hors SQLite, seulement dans la copie temporaire de run_tests.sh, dont la
// base a été vérifiée vide : jamais sur une vraie base MySQL.
if (!is_sqlite() && !getenv('CHORDCOMMIT_TEST_COPY')) {
    exit("Test réservé à la base de test.\n");
}
db()->exec(is_sqlite() ? 'PRAGMA foreign_keys = OFF' : 'SET FOREIGN_KEY_CHECKS = 0'); // morceaux fictifs
db()->beginTransaction(); // tout est annulé à la fin
$errors = [];
$expect = function (string $label, ?string $scope, ?string $fingering, string $uuid = 'cache-a') use (&$errors): void {
    $eff = effective_chord_fingering('Zcache', $uuid);
    if ($eff['scope'] !== $scope || $eff['fingering'] !== $fingering) {
        $errors[] = $label . ' : ' . json_encode($eff);
    }
};
$expect('aucun doigté', null, null);
save_shared_chord_fingering('Zcache', 'x02210', 1, null);
$expect('partagé visible aussitôt', 'shared', 'x02210');
save_song_chord_fingering('cache-a', 'Zcache', '022000', 1, null);
$expect('morceau prioritaire', 'song', '022000');
$expect('autre morceau : partagé', 'shared', 'x02210', 'cache-b');
save_song_chord_fingering('cache-a', 'Zcache', '320003', 1, null);
$expect('morceau mis à jour', 'song', '320003');
delete_song_chord_fingerings('cache-a', 'Zcache');
$expect('doigté supprimé', 'shared', 'x02210');
save_song_chord_fingering('cache-a', 'Zcache', '320003', 1, null);
delete_song_chord_fingerings('cache-a');
$expect('tous supprimés', 'shared', 'x02210');
if (effective_chord_fingering('Zcache', 'cache-a', 2)['scope'] !== 'shared') {
    $errors[] = 'transposition : le doigté du morceau ne doit pas servir';
}
// Un doigté par instrument, dans le morceau comme dans la bibliothèque.
save_song_chord_fingering('cache-a', 'Zcache', '0232', 1, null, 'ukulele');
save_shared_chord_fingering('Zcache', '0003', 1, null, 'ukulele');
$expect('guitare inchangée', 'shared', 'x02210');
if (effective_chord_fingering('Zcache', 'cache-a', 0, 'ukulele')['fingering'] !== '0232'
    || effective_chord_fingering('Zcache', 'cache-b', 0, 'ukulele')['fingering'] !== '0003') {
    $errors[] = 'ukulélé : doigtés du morceau et du groupe';
}
// Préchargement : lu une fois, l'écriture directe en base n'est pas relue.
preload_song_chord_fingerings(['cache-a', 'cache-b', 'cache-a']);
db()->exec("INSERT INTO partitions_song_chord_fingerings
    (song_uuid, chord_name, fingering, base_fret, created_at, updated_at)
    VALUES ('cache-b', 'Zcache', '000000', 1, '2026-01-01', '2026-01-01')");
$expect('préchargé, pas de relecture', 'shared', 'x02210', 'cache-b');
db()->rollBack();
echo $errors === [] ? "Cache des doigtés : tout est vert\n" : implode("\n", $errors) . "\n";
exit($errors === [] ? 0 : 1);
