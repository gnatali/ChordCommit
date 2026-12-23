<?php
declare(strict_types=1);
// Tests unitaires des diagrammes d'accords : barrés déduits du
// doigté (règle Guillaume 22/12/2026, cas A# x13331) et identité
// du dessin JS (tuiles resynchronisées, aperçu) avec le serveur.
require dirname(__DIR__) . '/src/bootstrap.php';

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
  return diagramSVG({base:1,strings:strings},54);
});
console.log(JSON.stringify(out));
JS;
    $tmp = tempnam(sys_get_temp_dir(), 'diagram') . '.js';
    file_put_contents($tmp, $driver);
    $fingerings = array_column($cases, 0);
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
                      === $inner(chord_diagram_svg($fingering)));
        }
    }
}

echo "Diagrammes : $pass réussis, $fail échoués\n";
exit($fail === 0 ? 0 : 1);
