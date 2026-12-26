<?php
declare(strict_types=1);

// Structure du code : index.php ne fait que charger src/ et les routes.
// Protège les règles que les tests de pages ne verraient pas forcément :
// fichier oublié, sortie parasite avant les en-têtes, version d'asset
// oubliée, ordre de déploiement.
$root = dirname(__DIR__);
$fail = 0;
function verifier(string $nom, bool $ok, string $detail = ''): void
{
    global $fail;
    echo ($ok ? 'OK   ' : 'ÉCHEC ') . $nom . ($ok || $detail === '' ? '' : " ($detail)") . "\n";
    $fail += $ok ? 0 : 1;
}

$index = file_get_contents($root . '/public/index.php');
preg_match_all("#dirname\\(__DIR__\\) \\. '/(src/[^']+)'#", $index, $m);
$charges = $m[1];
$presents = [];
foreach ([...glob($root . '/src/*.php'), ...glob($root . '/src/routes/*.php')] as $f) {
    $presents[] = substr($f, strlen($root) + 1);
}
verifier('chaque fichier de src/ est chargé par index.php',
    array_diff($presents, $charges) === [], implode(', ', array_diff($presents, $charges)));
verifier('chaque fichier chargé existe',
    array_diff($charges, $presents) === [], implode(', ', array_diff($charges, $presents)));
verifier('aucun fichier chargé deux fois', count($charges) === count(array_unique($charges)));
verifier('index.php ne contient ni route ni fonction',
    !preg_match('/^\s*(function\s|if \((\$path ===|preg_match))/m', $index));

$fonctions = [];
$parasites = [];
$doublons = [];
$dansRoutes = [];
foreach ($presents as $f) {
    $code = file_get_contents("$root/$f");
    // Un octet hors des balises PHP partirait avant les en-têtes HTTP.
    if (!str_starts_with($code, "<?php\n")) {
        $parasites[] = $f;
    }
    foreach (token_get_all($code) as $t) {
        if (is_array($t) && in_array($t[0], [T_INLINE_HTML, T_CLOSE_TAG], true)) {
            $parasites[] = $f;
        }
    }
    preg_match_all('/^function (\w+)/m', $code, $noms);
    foreach ($noms[1] as $nom) {
        if (isset($fonctions[$nom])) {
            $doublons[] = $nom;
        }
        $fonctions[$nom] = $f;
        // Une fonction de route n'existerait pas pour les routes précédentes.
        if (str_starts_with($f, 'src/routes/')) {
            $dansRoutes[] = "$nom dans $f";
        }
    }
}
verifier('aucune sortie hors PHP dans src/', $parasites === [], implode(', ', $parasites));
verifier('aucune fonction en double', $doublons === [], implode(', ', $doublons));
verifier('aucune fonction dans src/routes/', $dansRoutes === [], implode(', ', $dansRoutes));

// Une URL versionnée est servie depuis le cache : un seul numéro partout.
$versions = [];
foreach ($presents as $f) {
    preg_match_all('/\?v=(\d+)/', file_get_contents("$root/$f"), $v);
    foreach ($v[1] as $n) {
        $versions[$n][] = $f;
    }
}
preg_match("/var VERSION = '(\\d+)'/", file_get_contents($root . '/public/sw.js'), $sw);
verifier('même version d\'assets partout, sw.js compris',
    array_map('strval', array_keys($versions)) === [$sw[1] ?? ''], json_encode($versions));

require_once $root . '/src/app_shell.php';
// Journal sur téléphone : chaque action enregistrée a son libellé en français.
$sansLibelle = [];
foreach ($presents as $f) {
    preg_match_all('/\\bjournal\\((.*?);/s', file_get_contents("$root/$f"), $appels);
    preg_match_all('/\'([a-z_]+\\.[a-z_.]+)\'/', implode("\n", $appels[1]), $actions);
    foreach ($actions[1] as $action) {
        if (!isset(APP_JOURNAL[$action])) {
            $sansLibelle[$action] = "$action dans $f";
        }
    }
}
verifier('journal : un libellé pour chaque action', $sansLibelle === [], implode(', ', $sansLibelle));

// index.php ne doit jamais arriver en production avant les fichiers qu'il charge.
$deploy = file_get_contents($root . '/.github/scripts/deploy.sh');
$src = strpos($deploy, "\nsync_dir src");
$public = strpos($deploy, "\nsync_dir public");
verifier('déploiement : src/ envoyé avant public/',
    $src !== false && $public !== false && $src < $public);

echo $fail === 0 ? "Structure : tout est vert\n" : "Structure : $fail échec(s)\n";
exit($fail === 0 ? 0 : 1);
