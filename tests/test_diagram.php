<?php
declare(strict_types=1);
// Tests unitaires des diagrammes d'accords : barrés déduits du
// doigté (règle Guillaume 22/12/2026, cas A# x13331) et identité
// du dessin JS (tuiles resynchronisées, aperçu) avec le serveur.
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/instruments.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "OK   $name\n"; }
    else { $fail++; echo "ÉCHEC $name\n"; }
}

// [doigté, barrés attendus [case, première corde, dernière corde]]
$cases = [
    // A# : barré en 1 de La (corde 1) à mi aigu (corde 5),
    // Ré/Sol/Si en 3 par-dessus, leur barré aligné conservé.
    ['x13331', [[1, 1, 5], [3, 2, 4]]],
    ['133211', [[1, 0, 5]]],          // F, barré complet
    ['x24432', [[2, 1, 5]]],          // Bm, extrêmes seuls en 2
    ['xx0232', []],                   // D : zone de 3, pas de barré
    ['x10331', []],                   // corde à vide dans la zone
    ['x1x331', []],                   // corde étouffée dans la zone
    ['x11xxx', []],                   // zone de 2 cordes
    ['xxx222', [[2, 3, 5]]],          // 3 doigts alignés, comme avant
    ['320003', []],                   // G
    ['x32010', []],                   // C
    ['022000', []],                   // Em
];
foreach ($cases as [$fingering, $expected]) {
    check("barrés $fingering",
          chord_barres(fingering_tokens($fingering)) === $expected);
    // Le dessin contient un rect par barré, points de doigts gardés.
    $svg = chord_diagram_svg($fingering);
    check("diagramme $fingering : rects et points",
          substr_count($svg, '<rect ') === count($expected)
          && substr_count($svg, 'r="3.4" fill="#8a3b00"')
              === count(array_filter(fingering_tokens($fingering),
                  fn($c) => ctype_digit($c) && (int)$c > 0)));
}

// Ukulélé : 4 cordes, manche centré dans la même largeur, mêmes règles.
$ukulele = ['0003', '2010', '4442', '4222', '3211', '7545', 'x013'];
foreach ($ukulele as $fingering) {
    $svg = chord_diagram_svg($fingering, null, 'ukulele');
    check("ukulélé $fingering : 4 cordes", substr_count($svg, 'y2="64"') - substr_count($svg, 'y1="64"') === 4
        && fingering_tokens($fingering) === null);
}
check('ukulélé : barré de Bm', chord_barres(fingering_tokens('4222', 'ukulele')) === [[2, 1, 3]]);
check('ukulélé : doigté de guitare refusé', fingering_validate('320003', 1, 'ukulele') === null
    && fingering_validate('0232', 1, 'ukulele') === ['0232', 1] && fingering_validate('0232', 1) === null);

// Dictionnaire : chaque doigté donne exactement les notes de l'accord. Le
// ukulélé n'a que 4 cordes : la fondamentale manque aux accords de neuvième.
$types = ['' => [0, 4, 7], 'm' => [0, 3, 7], '7' => [0, 4, 7, 10], 'm7' => [0, 3, 7, 10], 'maj7' => [0, 4, 7, 11],
    '6' => [0, 4, 7, 9], 'm6' => [0, 3, 7, 9], 'sus2' => [0, 2, 7], 'sus4' => [0, 5, 7], '7sus4' => [0, 5, 7, 10],
    'add9' => [0, 2, 4, 7], '9' => [2, 4, 7, 10], 'm9' => [2, 3, 7, 10], 'maj9' => [2, 4, 7, 11], 'dim' => [0, 3, 6],
    'dim7' => [0, 3, 6, 9], 'm7b5' => [0, 3, 6, 10], 'aug' => [0, 4, 8], 'mMaj7' => [0, 3, 7, 11], '5' => [0, 7]];
check('dictionnaire : tous les types contrôlés', array_keys($types) == array_keys(UKULELE_CHORDS));
$wrong = [];
foreach ($types as $type => $intervals) {
    foreach (['C', 'C#', 'D', 'Eb', 'E', 'F', 'F#', 'G', 'Ab', 'A', 'Bb', 'B'] as $root => $name) {
        $fingering = ukulele_chord_fingering($name . $type);
        $notes = [];
        foreach (fingering_tokens((string)$fingering, 'ukulele') ?? [] as $i => $fret) {
            if ($fret !== 'x') {
                $notes[] = (INSTRUMENTS['ukulele']['midi'][$i] + (int)$fret - $root) % 12;
            }
        }
        $notes = array_values(array_unique($notes));
        sort($notes);
        $played = array_filter(array_map('intval', str_split((string)$fingering)));
        $base = $played && max($played) > 5 ? min($played) : 1;
        if ($notes !== $intervals || fingering_validate((string)$fingering, $base, 'ukulele') === null) {
            $wrong[] = $name . $type . ' ' . $fingering;
        }
    }
}
check('dictionnaire : notes justes ' . implode(', ', $wrong), $wrong === []);
foreach (['C' => '0003', 'G' => '0232', 'Am' => '2000', 'F' => '2010', 'Db' => '1114', 'A#m' => '3111', 'Cb' => '4322', 'E#' => '2010',
          'D/F#' => '2220', 'Bmin7' => '2222', 'Esus' => '4400', 'G°7' => '0101', 'F#ø' => '2423',
          'Fmaj7(#11)/E' => null, 'C13' => null, 'Zz' => null, 'C G' => null] as $chord => $expected) {
    check("dictionnaire : $chord", ukulele_chord_fingering((string)$chord) === $expected);
}

// Identité JS/PHP : extraire chordBarres + diagramSVG du script
// servi et comparer le contenu SVG, cas par cas, base 1.
$src = file_get_contents(dirname(__DIR__) . '/src/chord_editor.php');
$start = strpos($src, '// Barrés déduits, même règle');
$end = strpos($src, 'function suggestName');
check('diagramme JS : fonctions extractibles',
      $start !== false && $end !== false && $end > $start);
if ($start !== false && $end !== false && $end > $start) {
    $js = substr($src, $start, $end - $start);
    $driver = $js . <<<'JS'
var cases=JSON.parse(process.argv[2]);
var out=cases.map(function(f){
  var strings=f.split("").map(function(c){
    return c==="x"?"x":parseInt(c,10);});
  return diagramSVG({base:f==="7545"?4:1,strings:f==="7545"?[4,2,1,2]:strings},54);
});
console.log(JSON.stringify(out));
JS;
    $tmp = tempnam(sys_get_temp_dir(), 'diagram') . '.js';
    file_put_contents($tmp, $driver);
    $fingerings = [...array_column($cases, 0), ...$ukulele];
    $cmd = 'node ' . escapeshellarg($tmp) . ' '
         . escapeshellarg(json_encode($fingerings)) . ' 2>&1';
    $jsSvgs = json_decode((string)shell_exec($cmd), true);
    unlink($tmp);
    check('diagramme JS : exécution node',
          is_array($jsSvgs) && count($jsSvgs) === count($fingerings));
    if (is_array($jsSvgs)) {
        $inner = fn(string $svg): string => preg_replace(
            ['/^<svg[^>]*>/', '/<\/svg>$/'], '', $svg);
        foreach ($fingerings as $i => $fingering) {
            check("diagramme JS identique au serveur $fingering",
                  isset($jsSvgs[$i])
                  && $inner($jsSvgs[$i])
                      === $inner(chord_diagram_svg($fingering, null, strlen($fingering) === 4 ? 'ukulele' : 'guitar')));
        }
    }
}

echo "Diagrammes : $pass réussis, $fail échoués\n";
exit($fail === 0 ? 0 : 1);
