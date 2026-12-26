<?php
declare(strict_types=1);
// Test unitaire de la lecture des photos : mots lus -> brouillon, et photos
// retrouvées dans le PDF du dépôt. Morceau inventé.
// Lancé par run_tests.sh, ou seul : php tests/test_photo_reading.php
foreach (['deposit_photos', 'photo_reading', 'sheet_analysis'] as $file) {
    require dirname(__DIR__) . "/src/$file.php";
}

$fail = 0;
function expect(string $name, mixed $got, mixed $wanted = true): void
{
    global $fail;
    $ok = $got === $wanted;
    echo ($ok ? 'OK   ' : 'ÉCHEC ') . $name . ($ok ? '' : ' : obtenu ' . var_export($got, true)) . "\n";
    if (!$ok) {
        $fail++;
    }
}
/** Ligne lue : mots séparés par des espaces, « mot@x » pour la position, « mot%certitude ». */
function ligne(int $y, string $texte, int $x = 150): array
{
    $mots = [];
    foreach (explode(' ', $texte) as $mot) {
        preg_match('/^(.+?)(?:%(\d+))?(?:@(\d+))?$/u', $mot, $m);
        $x = (int)($m[3] ?? 0) ?: $x;
        $fin = $x + 18 * mb_strlen($m[1]);
        $mots[] = ['t' => $m[1], 'c' => (int)(($m[2] ?? '') !== '' ? $m[2] : 95), 'x0' => $x, 'x1' => $fin];
        $x = $fin + 15;
    }
    return ['y' => $y, 'h' => 45, 'words' => $mots];
}
$page = fn(array ...$lignes): array => ['width' => 1800, 'height' => 2500, 'lines' => $lignes];
$lire = fn(array ...$pages): array => analyse_photos(photo_pages_check($pages), 'Le Phare du Quai', 'Les Inventés');

// Ukulélé : doigtés à 4 chiffres, collés à l'accord ou séparés.
$uke = $lire($page(ligne(150, 'Ukulélé'), ligne(300, 'Couplet :'), ligne(400, 'C(0003)@150 Am@500 (2000)@545'),
    ligne(470, 'Le@150 vent@220 se@330 lève@500 enfin@620')));
expect('ukulélé : instrument', $uke['instrument'], 'ukulele');
expect('ukulélé : doigtés', $uke['fingerings'], ['C' => '0003', 'Am' => '2000']);
expect('ukulélé : paroles sans doigté', str_contains($uke['lyrics'], '[C]Le vent se [Am]lève enfin'));

$lu = $lire(
    $page(
        ligne(60, 'xq%12 rrz%20'),
        ligne(150, 'Dax%50 Le Phare du Quai'),
        ligne(300, 'Refrain :'),
        ligne(400, 'Cc F##m7@400 | _%30'),
        ligne(460, 'Demain | see le port'),
        ligne(560, '—%45@90 Fi#@150 E6@400 sus Am7-Ep7@700 —'),
        ligne(620, 'Encore une lumière bleue sur le quai'),
        ligne(760, 'G D'),
    ),
    $page(ligne(200, 'Tournez la page doucement%41'), ligne(300, 'A bientôt mes amis, toujours les mémes')),
);
$rangs = explode("\n", $lu['lyrics']);
expect('titre retiré, notes à la main écartées', $rangs[0], '## Refrain');
expect('accords mal lus corrigés et posés', $rangs[1], '[C]Demain I see [F#m7]le port');
expect('« E6 sus » recollé, tirets au stylo retirés', substr_count($lu['lyrics'], '[E6sus]') === 1
    && str_contains($lu['lyrics'], '[F#]Encore') && str_contains($lu['lyrics'], '[Am7]') && str_contains($lu['lyrics'], '[Eb7]'));
expect('accords du bas de page non posés sur la page suivante', in_array('[G] [D]', $rangs, true)
    && in_array('Tournez la page doucement', $rangs, true));
expect('« A bientôt » reste du texte', in_array('A bientôt mes amis, toujours les mêmes', $rangs, true));
$notes = implode("\n", $lu['notes']);
expect('écriture illisible signalée', str_contains($notes, 'xq rrz') && !str_contains($lu['lyrics'], 'xq'));
expect('accord corrigé signalé', str_contains($notes, 'Accord lu « Cc », compris C'));
expect('mot peu sûr signalé avec sa page', str_contains($notes, 'Page 2, mots peu sûrs : « doucement »'));
expect('photo sans texte : brouillon vide', $lire($page())['lyrics'], '');

foreach (['Fitsusb6' => 'F#susb6', 'EG6sus' => 'E6sus', 'Ep7' => 'Eb7', 'G|B' => 'G/B', 'Cmaj7' => 'Cmaj7', 'Am' => 'Am',
          'F#m7' => 'F#m7', 'Dsus4' => 'Dsus4', 'Bb' => 'Bb'] as $lu => $attendu) {
    expect("accord « $lu »", photo_chord($lu), $attendu);
}
expect('E6sus et A7sus sont des accords', sheet_chord('E6sus') === 'E6sus' && editor_valid_chord('A7sus') && editor_valid_chord('Dsus4'));

// Forme reçue du navigateur
$bonne = $page(ligne(10, 'mot'));
expect('forme correcte acceptée', photo_pages_check([$bonne]) !== null);
$casse = function (callable $f) use ($bonne): bool {
    $f($bonne);
    return photo_pages_check([$bonne]) === null;
};
expect('formes incorrectes refusées', photo_pages_check('x') === null && photo_pages_check(array_fill(0, 13, $bonne)) === null
    && $casse(function (&$p) { $p['width'] = 0; }) && $casse(function (&$p) { $p['lines'] = 'x'; })
    && $casse(function (&$p) { $p['lines'][0]['words'][0]['t'] = ['x']; })
    && $casse(function (&$p) { $p['lines'][0]['words'][0]['x1'] = 1; })
    && $casse(function (&$p) { $p['lines'][0]['words'][0]['c'] = '9'; }));

// Photos retrouvées dans le PDF
$a = (string)file_get_contents(__DIR__ . '/fixtures/photo-a.jpg');
$b = (string)file_get_contents(__DIR__ . '/fixtures/photo-b.jpg');
$pdf = photos_pdf([photo_check($b), photo_check($a)]);
expect('photos du PDF : intactes et dans l’ordre', photos_from_pdf($pdf) === [$b, $a]);
expect('photos comptées dès le début du fichier', photos_count(substr($pdf, 0, 2000)), 2);
expect('douze photos comptées', photos_count(substr(photos_pdf(array_fill(0, 12, photo_check($a))), 0, 2000)), 12);
expect('PDF ordinaire : aucune photo', photos_from_pdf((string)file_get_contents(__DIR__ . '/fixtures/partition-navigateur.pdf')), []);

echo $fail === 0 ? "Lecture des photos : tout est vert\n" : "Lecture des photos : $fail échec(s)\n";
exit($fail === 0 ? 0 : 1);
