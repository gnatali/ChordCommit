<?php
declare(strict_types=1);
// Test unitaire de l'export PDF : accords au-dessus des mots, alignés en
// colonnes. Lancé par run_tests.sh, ou seul : php tests/test_pdf.php
require dirname(__DIR__) . '/src/pdf.php';

$fail = 0;
function expect(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? "OK   " : "ÉCHEC ") . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

// Accord au début et au milieu : colonne de l'accord = colonne du mot.
$rows = pdf_chord_rows('[G]Livin on Tulsa [D]time');
expect('une paire de rangées', count($rows) === 1);
expect('G au-dessus de Livin (colonne 0)',
    mb_strpos($rows[0]['chords'], 'G') === 0
    && mb_strpos($rows[0]['lyrics'], 'Livin') === 0);
expect('D au-dessus de time (même colonne)',
    mb_strpos($rows[0]['chords'], 'D') === mb_strpos($rows[0]['lyrics'], 'time'));

// Accord plus long que le mot : le segment s'élargit, pas de recouvrement.
$rows = pdf_chord_rows('[F#m7b5]a [G]b');
expect('accord long : G après F#m7b5 sans recouvrement',
    mb_strpos($rows[0]['chords'], 'G') > mb_strpos($rows[0]['chords'], 'F#m7b5') + 6);
expect('accord long : b sous le G',
    mb_strpos($rows[0]['lyrics'], 'b') === mb_strpos($rows[0]['chords'], 'G'));

// Accords consécutifs sans paroles entre eux.
$rows = pdf_chord_rows('[Am][G]mot');
expect('accords consécutifs espacés, mot sous le dernier',
    mb_strpos($rows[0]['lyrics'], 'mot') === mb_strpos($rows[0]['chords'], 'G'));

// Accents : les colonnes comptent en caractères, pas en octets.
$rows = pdf_chord_rows('Dès que le [Am]vent soufflera');
expect('accent : Am au-dessus de vent',
    mb_strpos($rows[0]['chords'], 'Am') === mb_strpos($rows[0]['lyrics'], 'vent'));

// Ligne d'accords seule : pas de rangée de paroles vide.
$lines = pdf_physical_lines([['title' => 'T', 'lines' => ['[Am] [G]']]]);
$kinds = array_column($lines, 'kind');
expect('accords seuls : une rangée accord, pas de parole vide',
    count(array_keys($kinds, 'chord')) === 1
    && count(array_keys($kinds, 'lyric')) === 0);

// Un libellé de partie [Rappel] n'est pas un accord : ligne telle quelle.
$lines = pdf_physical_lines([['title' => 'T', 'lines' => ['[Rappel] Tulsa Time — 3:30']]]);
expect('libellé [Rappel] conservé en ligne',
    str_contains(implode("\n", array_column($lines, 'text')), '[Rappel] Tulsa Time'));

// Section en rouge : kind dédié, pas traitée comme parole.
$lines = pdf_physical_lines([['title' => 'T', 'lines' => ['Couplet 1', '[G]mot']]]);
expect('section reconnue', in_array('section', array_column($lines, 'kind'), true));

// Repli d'une longue ligne : accord et mot restent alignés après repli.
$long = '[G]' . str_repeat('parole ', 12) . '[D]fin';
$rows = pdf_chord_rows($long, 40);
$aligned = true;
foreach ($rows as $row) {
    if (str_contains($row['chords'], 'D')
        && mb_strpos($row['chords'], 'D') !== mb_strpos($row['lyrics'], 'fin')) {
        $aligned = false;
    }
}
expect('repli : D toujours au-dessus de fin', count($rows) > 1 && $aligned);

// PDF complet : en-tête, aucun crochet d'accord, accord dessiné au-dessus
// (ordonnée y supérieure) de la ligne de paroles.
$pdf = build_pdf([['title' => 'Tulsa Time', 'lines' => [
    'Couplet 1', '[G]Livin on Tulsa [D]time',
]]]);
expect('PDF valide en en-tête', str_starts_with($pdf, '%PDF'));
expect('aucun [G] en ligne dans le PDF', !str_contains($pdf, '[G]'));
preg_match('/1 0 0 1 42 (\d+) Tm \(G +D\) Tj/', $pdf, $mc);
preg_match('/1 0 0 1 42 (\d+) Tm \(Livin on Tulsa time\) Tj/', $pdf, $ml);
expect('rangée accords au-dessus des paroles',
    isset($mc[1], $ml[1]) && (int)$mc[1] > (int)$ml[1]);

exit($fail === 0 ? 0 : 1);
