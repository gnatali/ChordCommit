<?php
declare(strict_types=1);
// Test unitaire du dépôt par photo : contrôle des JPEG et PDF assemblé.
// Lancé par run_tests.sh, ou seul : php tests/test_deposit_photos.php
require dirname(__DIR__) . '/src/deposit_photos.php';

$fail = 0;
function expect(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? "OK   " : "ÉCHEC ") . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}
function config(): array
{
    return ['max_upload_bytes' => 5000];
}

$a = (string)file_get_contents(__DIR__ . '/fixtures/photo-a.jpg');
$b = (string)file_get_contents(__DIR__ . '/fixtures/photo-b.jpg');
$pa = photo_check($a);
$pb = photo_check($b);
expect('photo JPEG acceptée', $pa !== null && $pa['width'] === 60 && $pa['height'] === 80 && !$pa['gray']);
expect('texte refusé', photo_check('pas une image') === null);
expect('PNG refusé', photo_check((string)base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')) === null);

$pdf = photos_pdf([$pb, $pa]);
expect('PDF : deux pages', str_contains($pdf, '/Type /Pages /Count 2') && substr_count($pdf, '/Type /Page ') === 2);
expect('PDF : photos intactes, dans l’ordre donné',
    strpos($pdf, $b) !== false && strpos($pdf, $a) !== false && strpos($pdf, $b) < strpos($pdf, $a));
expect('PDF : largeur A4, proportions gardées', str_contains($pdf, '/MediaBox [0 0 595.00 793.33]'));
// La table xref doit mener exactement à chaque objet, sinon certains lecteurs refusent le fichier.
$start = (int)substr($pdf, strrpos($pdf, 'startxref') + 10);
$juste = substr($pdf, $start, 4) === 'xref';
preg_match_all('/^(\d{10}) 00000 n $/m', substr($pdf, $start), $m);
foreach ($m[1] as $i => $offset) {
    $juste = $juste && str_starts_with(substr($pdf, (int)$offset, 12), ($i + 1) . ' 0 obj');
}
expect('PDF : table des objets exacte', $juste && count($m[1]) === 8);

expect('nom de fichier d’après le titre', photos_filename('L’été / "là"') === 'L’été là.pdf');
expect('nom de fichier par défaut', photos_filename('???') === 'partition.pdf');
expect('limite d’envoi : réglage du site', photo_limits()['total_bytes'] === 5000);
expect('aucune photo : refusé', photos_read(null)[1] !== null && photos_read(['tmp_name' => []])[1] !== null);
$lot = fn(int $n, int $taille): array => ['tmp_name' => array_fill(0, $n, '/x'),
    'size' => array_fill(0, $n, $taille), 'error' => array_fill(0, $n, UPLOAD_ERR_OK)];
expect('treize pages : refusé', str_contains((string)photos_read($lot(13, 1))[1], '12 pages au plus'));
expect('photos trop lourdes : refusé', str_contains((string)photos_read($lot(2, 3000))[1], 'trop lourdes'));
expect('fichier non reçu par HTTP : refusé', str_contains((string)photos_read($lot(1, 10))[1], 'Page 1'));

echo $fail === 0 ? "Dépôt par photo : tout est vert\n" : "Dépôt par photo : $fail échec(s)\n";
exit($fail === 0 ? 0 : 1);
